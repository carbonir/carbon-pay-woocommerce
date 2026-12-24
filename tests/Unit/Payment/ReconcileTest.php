<?php

namespace Carbon\Pay\Tests\Unit\Payment;

use Brain\Monkey\Functions;
use Carbon\Pay\Api\CarbonApi;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Payment\AutoReconcile;
use Carbon\Pay\Payment\Reconciler;
use Carbon\Pay\Payment\ReturnHandler;
use Carbon\Pay\Payment\ReturnResolver;
use Carbon\Pay\Payment\TokenVerifier;
use Carbon\Pay\Tests\FakeHttpClient;
use Carbon\Pay\Tests\FakeLockDb;
use Carbon\Pay\Tests\TestCase;
use WC_Order;

/**
 * «بررسی با کربن» (manual and in the background): finds payments whose callback never arrived.
 */
final class ReconcileTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @var FakeHttpClient */
    private $http;

    /** @var Reconciler */
    private $reconciler;

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('wc_get_logger')->justReturn(new class {
            public function error()
            {
            }
        });
        $this->http = new FakeHttpClient();
        $verifier = new TokenVerifier(new CarbonApi($this->http, 'https://api.carbon.ir', 'MRC'));
        $this->reconciler = new Reconciler($verifier, new ReturnHandler(new ReturnResolver($verifier, 1200)));
    }

    private function order(array $props = []): WC_Order
    {
        $order = new WC_Order($props + [
            'status' => 'failed',
            'meta' => [
                OrderMeta::TOKEN => 'tok-2',
                OrderMeta::TOKENS => ['tok-1', 'tok-2'],
                OrderMeta::TOKEN_CREATED_AT => self::NOW - 3600,
            ],
        ]);
        Functions\when('wc_get_order')->justReturn($order);

        return $order;
    }

    private function verifies(bool $paid, string $token, int $amount = 213960000): void
    {
        $this->http->respond(200, ['data' => ['token' => $token, 'invoice_amount' => $amount, 'is_paid' => $paid]]);
    }

    public function testFindsAPaymentOnAnEarlierToken(): void
    {
        $order = $this->order();
        $this->verifies(false, 'tok-2');
        $this->verifies(true, 'tok-1');

        $this->assertSame(Reconciler::PAID, $this->reconciler->reconcile($order, self::NOW));

        $this->assertSame(['tok-2', 'tok-1'], array_column(array_column($this->http->requests, 'payload'), 'token'));
        $this->assertSame('1287', $this->http->requests[0]['payload']['invoice_reference']);
        $this->assertSame(213960000, $this->http->requests[0]['payload']['invoice_amount']);
        $this->assertSame('processing', $order->status);
        $this->assertSame('tok-1', $order->transaction_id);
        $this->assertSame('tok-1', $order->meta[OrderMeta::TOKEN]);
        $this->assertSame(self::NOW, $order->meta[OrderMeta::VERIFIED_AT]);
        $this->assertStringContainsString('بررسی با کربن', $order->notes[0]);
    }

    public function testNotPaidLeavesTheOrderAsItWas(): void
    {
        $order = $this->order();
        $this->verifies(false, 'tok-2');
        $this->http->respond(404, ['type' => 'payment_token_error', 'message' => 'unknown']);

        $this->assertSame(Reconciler::UNPAID, $this->reconciler->reconcile($order, self::NOW));
        $this->assertSame('failed', $order->status);
        $this->assertSame(self::NOW, $order->meta[OrderMeta::RECONCILED_AT]);
        $this->assertSame([], $order->notes);
    }

    public function testApiErrorIsReportedAndNotRecordedAsChecked(): void
    {
        $order = $this->order();
        $this->http->failNetwork();
        $this->verifies(false, 'tok-1');

        $this->assertSame(Reconciler::ERROR, $this->reconciler->reconcile($order, self::NOW));
        $this->assertArrayNotHasKey(OrderMeta::RECONCILED_AT, $order->meta);
        $this->assertSame('failed', $order->status);
    }

    public function testSkipsOrdersWithNothingToCheck(): void
    {
        $this->assertSame(Reconciler::SKIPPED, $this->reconciler->reconcile($this->order(['status' => 'processing']), self::NOW));
        $this->assertSame(Reconciler::SKIPPED, $this->reconciler->reconcile($this->order(['payment_method' => 'cod']), self::NOW));
        $this->assertSame(Reconciler::SKIPPED, $this->reconciler->reconcile($this->order(['meta' => []]), self::NOW));
        $this->assertSame([], $this->http->requests);
    }

    public function testPaymentOfAnotherAmountIsFlagged(): void
    {
        $order = $this->order();
        $order->meta[OrderMeta::TOKEN_AMOUNTS] = ['tok-2' => 5000];
        $this->verifies(true, 'tok-2', 5000);

        $this->assertSame(Reconciler::REVIEW, $this->reconciler->reconcile($order, self::NOW));
        $this->assertSame('on-hold', $order->status);
        $this->assertSame(Reconciler::REVIEW, $this->reconciler->reconcile($order, self::NOW), 'Asked once.');
        $this->assertCount(1, $this->http->requests);
    }

    public function testOrderBeingDecidedByAnotherRequestIsLeftAlone(): void
    {
        $GLOBALS['wpdb'] = new FakeLockDb('0');
        try {
            $this->assertSame(Reconciler::BUSY, $this->reconciler->reconcile($this->order(), self::NOW));
            $this->assertSame([], $this->http->requests);
        } finally {
            unset($GLOBALS['wpdb']);
        }
    }

    public function testEveryResultHasALabel(): void
    {
        foreach (['PAID', 'UNPAID', 'ERROR', 'SKIPPED', 'REVIEW', 'BUSY'] as $name) {
            $this->assertArrayHasKey(constant(Reconciler::class . '::' . $name), Reconciler::LABELS);
        }
    }

    public function testAutoReconcileCandidates(): void
    {
        $at = function (int $age, ?int $checkedAgo = null, string $status = 'pending'): bool {
            $meta = [OrderMeta::TOKEN => 'tok', OrderMeta::TOKEN_CREATED_AT => self::NOW - $age];
            if ($checkedAgo !== null) {
                $meta[OrderMeta::RECONCILED_AT] = self::NOW - $checkedAgo;
            }

            return AutoReconcile::isCandidate(new WC_Order(['status' => $status, 'meta' => $meta]), self::NOW);
        };

        $this->assertFalse($at(120), 'The payer may still be on the Carbon page.');
        $this->assertTrue($at(300));
        $this->assertTrue($at(900, 300), 'Every run, until Carbon would return the money.');
        $this->assertTrue($at(3500, 300));
        $this->assertTrue($at(4000, 600), 'Once more after the window.');
        $this->assertFalse($at(4000, 300), 'Checked after the window: done.');
        $this->assertTrue($at(2 * DAY_IN_SECONDS), 'Never checked, e.g. the site was down.');
        $this->assertFalse($at(900, null, 'processing'));
        $this->assertFalse($at(900, null, 'on-hold'));
        $this->assertFalse(AutoReconcile::isCandidate(new WC_Order(['status' => 'pending']), self::NOW), 'No token.');
    }

    public function testRunsWellInsideTheVerifyWindow(): void
    {
        $schedules = (new AutoReconcile())->addSchedule([]);

        $this->assertSame(300, $schedules[AutoReconcile::SCHEDULE]['interval']);
        $this->assertLessThan(AutoReconcile::VERIFY_WINDOW, AutoReconcile::MIN_TOKEN_AGE + 2 * AutoReconcile::INTERVAL);
    }

    public function testReplacesTheHourlySchedule(): void
    {
        Functions\when('wp_get_schedule')->justReturn('hourly');
        Functions\expect('wp_clear_scheduled_hook')->once()->with(AutoReconcile::HOOK);
        Functions\expect('wp_schedule_event')->once()->with(\Mockery::type('int'), AutoReconcile::SCHEDULE, AutoReconcile::HOOK);

        (new AutoReconcile())->schedule();
    }
}

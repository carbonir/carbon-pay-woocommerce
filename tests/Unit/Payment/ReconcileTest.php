<?php

namespace Carbon\Pay\Tests\Unit\Payment;

use Brain\Monkey\Functions;
use Carbon\Pay\Api\CarbonApi;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Payment\AutoReconcile;
use Carbon\Pay\Payment\Reconciler;
use Carbon\Pay\Payment\ReturnHandler;
use Carbon\Pay\Payment\ReturnResolver;
use Carbon\Pay\Tests\FakeHttpClient;
use Carbon\Pay\Tests\TestCase;
use WC_Order;

/**
 * «بررسی با کربن» (manual and hourly): finds payments whose callback never arrived.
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
        $api = new CarbonApi($this->http, 'https://api.carbon.ir', 'MRC');
        $this->reconciler = new Reconciler($api, new ReturnHandler(new ReturnResolver($api, 1200)));
    }

    private function order(array $props = []): WC_Order
    {
        return new WC_Order($props + [
            'status' => 'failed',
            'meta' => [
                OrderMeta::TOKEN => 'tok-2',
                OrderMeta::TOKENS => ['tok-1', 'tok-2'],
                OrderMeta::TOKEN_CREATED_AT => self::NOW - 3600,
            ],
        ]);
    }

    private function verifies(bool $paid): void
    {
        $this->http->respond(200, ['data' => ['token' => 't', 'invoice_amount' => 1, 'is_paid' => $paid]]);
    }

    public function testFindsAPaymentOnAnEarlierToken(): void
    {
        $order = $this->order();
        $this->verifies(false); // tok-2
        $this->verifies(true);  // tok-1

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
        $this->verifies(false);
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
        $this->verifies(false);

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

    public function testAutoReconcileCandidates(): void
    {
        $order = function (array $meta, string $status = 'pending') {
            return new WC_Order(['status' => $status, 'meta' => $meta + [OrderMeta::TOKEN => 'tok']]);
        };

        // Token old enough, never checked.
        $this->assertTrue(AutoReconcile::isCandidate($order([OrderMeta::TOKEN_CREATED_AT => self::NOW - 900]), self::NOW, 1200));
        // Payer may still be on Carbon's page.
        $this->assertFalse(AutoReconcile::isCandidate($order([OrderMeta::TOKEN_CREATED_AT => self::NOW - 120]), self::NOW, 1200));
        // Checked less than an hour ago.
        $this->assertFalse(AutoReconcile::isCandidate($order([OrderMeta::TOKEN_CREATED_AT => self::NOW - 900, OrderMeta::RECONCILED_AT => self::NOW - 600]), self::NOW, 1200));
        // Checked after the token expired: done.
        $this->assertFalse(AutoReconcile::isCandidate($order([OrderMeta::TOKEN_CREATED_AT => self::NOW - 10000, OrderMeta::RECONCILED_AT => self::NOW - 5000]), self::NOW, 1200));
        // Checked an hour ago, but before expiry: one more check.
        $this->assertTrue(AutoReconcile::isCandidate($order([OrderMeta::TOKEN_CREATED_AT => self::NOW - 4500, OrderMeta::RECONCILED_AT => self::NOW - 3600]), self::NOW, 1200));
        // Paid, or no token.
        $this->assertFalse(AutoReconcile::isCandidate($order([OrderMeta::TOKEN_CREATED_AT => self::NOW - 900], 'processing'), self::NOW, 1200));
        $this->assertFalse(AutoReconcile::isCandidate(new WC_Order(['status' => 'pending']), self::NOW, 1200));
    }
}

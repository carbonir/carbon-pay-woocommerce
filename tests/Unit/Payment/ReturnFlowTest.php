<?php

namespace Carbon\Pay\Tests\Unit\Payment;

use Brain\Monkey\Functions;
use Carbon\Pay\Api\CarbonApi;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Payment\ReturnHandler;
use Carbon\Pay\Payment\ReturnOutcome;
use Carbon\Pay\Payment\ReturnResolver;
use Carbon\Pay\Payment\ReturnResponse;
use Carbon\Pay\Payment\TokenVerifier;
use Carbon\Pay\Tests\FakeHttpClient;
use Carbon\Pay\Tests\FakeLockDb;
use Carbon\Pay\Tests\TestCase;
use WC_Order;

/**
 * Callback handling. The flow fixes from CARBON-CPG-DISCOVERY.md F2–F4 are pinned here.
 */
final class ReturnFlowTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @var FakeHttpClient */
    private $http;

    /** @var ReturnResolver */
    private $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeHttpClient();
        $this->resolver = new ReturnResolver(new TokenVerifier(new CarbonApi($this->http, 'https://api.carbon.ir', 'MRC')), 1200);

        Functions\when('WC')->justReturn(new class {
            public function payment_gateways()
            {
                return null;
            }
        });
    }

    private function order(array $props = []): WC_Order
    {
        return new WC_Order($props + [
            'meta' => [
                OrderMeta::TOKEN => 'tok-2',
                OrderMeta::TOKENS => ['tok-1', 'tok-2'],
                OrderMeta::TOKEN_CREATED_AT => self::NOW - 60,
                OrderMeta::REDIRECT_URL => 'https://cpg.carbon.ir/payments/tok-2',
            ],
        ]);
    }

    private function verifies(bool $paid, string $token = 'tok-2', int $amount = 213960000): void
    {
        $this->http->respond(200, ['data' => ['token' => $token, 'invoice_amount' => $amount, 'is_paid' => $paid]]);
    }

    private function handle(WC_Order $order, array $query, bool $isBrowser = true): ReturnResponse
    {
        Functions\when('wc_get_order')->justReturn($order);

        return (new ReturnHandler($this->resolver))->handle($query + ['wc_order' => '1287'], $isBrowser, self::NOW);
    }

    public function testUnknownOrder(): void
    {
        self::assertSame(ReturnOutcome::UNKNOWN_ORDER, $this->resolver->resolve(null, 'success', 'tok-2', self::NOW));
    }

    public function testAlreadyPaidOrderIsNotVerifiedAgain(): void
    {
        $outcome = $this->resolver->resolve($this->order(['status' => 'processing']), 'success', 'tok-2', self::NOW);

        self::assertSame(ReturnOutcome::ALREADY_DONE, $outcome);
        self::assertSame([], $this->http->requests);
    }

    public function testForeignTokenIsRejectedWithoutCallingCarbon(): void
    {
        self::assertSame(ReturnOutcome::INVALID_TOKEN, $this->resolver->resolve($this->order(), 'success', 'someone-else', self::NOW));
        self::assertSame(ReturnOutcome::INVALID_TOKEN, $this->resolver->resolve($this->order(), 'success', '', self::NOW));
        self::assertSame([], $this->http->requests);
    }

    public function testVerifyDecidesEvenWhenCarbonSaysFailed(): void
    {
        // Backend issue #8: a bank-paid order comes back as status=failed but verify says paid.
        $this->verifies(true);

        self::assertSame(ReturnOutcome::PAID, $this->resolver->resolve($this->order(), 'failed', 'tok-2', self::NOW));
        self::assertSame('https://api.carbon.ir/v1/cpg/payments/verify', $this->http->requests[0]['url']);
        self::assertSame(
            ['merchant_code' => 'MRC', 'token' => 'tok-2', 'invoice_reference' => '1287', 'invoice_amount' => 213960000],
            $this->http->requests[0]['payload']
        );
    }

    public function testAnEarlierTokenOfTheSameOrderIsAccepted(): void
    {
        $this->verifies(true, 'tok-1');

        self::assertSame(ReturnOutcome::PAID, $this->resolver->resolve($this->order(), 'success', 'tok-1', self::NOW));
    }

    public function testSuccessButNotYetVerifiedIsPending(): void
    {
        $this->verifies(false);

        self::assertSame(ReturnOutcome::PENDING, $this->resolver->resolve($this->order(), 'success', 'tok-2', self::NOW));
    }

    public function testFailedAndUnverifiedAndExpired(): void
    {
        $this->verifies(false);
        self::assertSame(ReturnOutcome::CANCELLED, $this->resolver->resolve($this->order(), 'failed', 'tok-2', self::NOW));

        $this->verifies(false);
        self::assertSame(ReturnOutcome::UNVERIFIED, $this->resolver->resolve($this->order(), '', 'tok-2', self::NOW));

        $this->verifies(false);
        self::assertSame(ReturnOutcome::EXPIRED, $this->resolver->resolve($this->order(), 'failed', 'tok-2', self::NOW + 1200));
    }

    public function testVerifyTransportErrorKeepsOrderPending(): void
    {
        $this->http->failNetwork();
        self::assertSame(ReturnOutcome::API_ERROR, $this->resolver->resolve($this->order(), 'success', 'tok-2', self::NOW));

        $this->http->respond(400, ['type' => 'payment_token_error', 'message' => 'x']);
        self::assertSame(ReturnOutcome::INVALID_TOKEN, $this->resolver->resolve($this->order(), 'success', 'tok-2', self::NOW));
    }

    public function testLegacyGsmpayTokenIsAccepted(): void
    {
        $this->verifies(true, 'gsm-tok');
        $order = new WC_Order(['payment_method' => 'WC_GSMPay', 'meta' => [OrderMeta::LEGACY_TOKEN => 'gsm-tok']]);

        self::assertSame(ReturnOutcome::PAID, $this->resolver->resolve($order, 'success', 'gsm-tok', self::NOW));
    }

    public function testBrowserReturnOfPaidOrderCompletesPayment(): void
    {
        $this->verifies(true);
        $order = $this->order();
        Functions\when('wc_get_order')->justReturn($order);

        $response = (new ReturnHandler($this->resolver))->handle(
            ['wc_order' => '1287', 'key' => 'wc_order_abc123', 'status' => 'failed', 'token' => 'tok-2'],
            true,
            self::NOW
        );

        self::assertSame('processing', $order->status);
        self::assertSame('tok-2', $order->transaction_id);
        self::assertSame(self::NOW, $order->get_meta(OrderMeta::VERIFIED_AT));
        self::assertSame(OrderMeta::STATUS_PAID, $order->get_meta(OrderMeta::STATUS));
        self::assertSame('', $order->get_meta(OrderMeta::REDIRECT_URL));
        self::assertSame('redirect', $response->type);
        self::assertSame($order->get_checkout_order_received_url(), $response->url);
        self::assertSame([], $response->notices, 'The result card replaces the notice.');
    }

    public function testCancelledPaymentLeavesOrderFailedAndPayableNeverCancelled(): void
    {
        $this->verifies(false);
        $order = $this->order();
        Functions\when('wc_get_order')->justReturn($order);

        $response = (new ReturnHandler($this->resolver))->handle(
            ['wc_order' => '1287', 'key' => 'wc_order_abc123', 'status' => 'failed', 'token' => 'tok-2'],
            true,
            self::NOW
        );

        self::assertSame('failed', $order->status);
        self::assertTrue($order->needs_payment(), 'A late webhook or pay-again must still be able to complete it.');
        self::assertSame(['پرداخت در کربن لغو شد یا ناموفق بود.'], $order->status_notes);
        self::assertSame('', $order->get_meta(OrderMeta::REDIRECT_URL), 'Pay again must create a fresh token.');
        self::assertStringStartsWith($order->get_checkout_order_received_url(), $response->url);
        self::assertStringContainsString('carbon_result=cancelled', $response->url);
        self::assertStringContainsString('carbon_status=failed', $response->url);
        self::assertSame([], $response->notices, 'The result card replaces the notice.');
    }

    public function testRepeatedFailureDoesNotAddAnotherStatusNote(): void
    {
        $this->verifies(false);
        $order = $this->order(['status' => 'failed']);
        Functions\when('wc_get_order')->justReturn($order);

        (new ReturnHandler($this->resolver))->handle(['wc_order' => '1287', 'status' => 'failed', 'token' => 'tok-2'], true, self::NOW);

        self::assertSame([], $order->status_notes);
    }

    public function testPendingKeepsOrderStatus(): void
    {
        $this->verifies(false);
        $order = $this->order();
        Functions\when('wc_get_order')->justReturn($order);

        $response = (new ReturnHandler($this->resolver))->handle(['wc_order' => '1287', 'key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2'], true, self::NOW);

        self::assertSame('pending', $order->status);
        self::assertStringContainsString('carbon_result=pending', $response->url);
        self::assertSame([], $response->notices, 'The result card replaces the notice.');
    }

    public function testLoggedInOwnerIsSentToViewOrder(): void
    {
        $this->verifies(false);
        $order = $this->order(['customer_id' => 42]);
        Functions\when('wc_get_order')->justReturn($order);
        Functions\when('get_current_user_id')->justReturn(42);

        $response = (new ReturnHandler($this->resolver))->handle(['wc_order' => '1287', 'status' => 'failed', 'token' => 'tok-2'], true, self::NOW);

        self::assertStringStartsWith('https://shop.test/my-account/view-order/1287/', $response->url);
    }

    public function testWebhookGetsJsonWithoutRedirectOrNotices(): void
    {
        $this->verifies(true);
        $order = $this->order();
        Functions\when('wc_get_order')->justReturn($order);

        $response = (new ReturnHandler($this->resolver))->handle(['wc_order' => '1287', 'status' => 'success', 'token' => 'tok-2'], false, self::NOW);

        self::assertSame('json', $response->type);
        self::assertSame(200, $response->status);
        self::assertSame(['outcome' => ReturnOutcome::PAID], $response->body);
        self::assertSame([], $response->notices);
        self::assertSame('processing', $order->status);
    }

    public function testWrongOrderKeyIsTreatedAsUnknownOrder(): void
    {
        $order = $this->order();
        Functions\when('wc_get_order')->justReturn($order);

        $response = (new ReturnHandler($this->resolver))->handle(['wc_order' => '1287', 'key' => 'nope', 'status' => 'success', 'token' => 'tok-2'], false, self::NOW);

        self::assertSame(404, $response->status);
        self::assertSame(['outcome' => ReturnOutcome::UNKNOWN_ORDER], $response->body);
        self::assertSame('pending', $order->status);
        self::assertSame([], $this->http->requests);
    }

    public function testMissingOrderInBrowserGoesBackToCheckout(): void
    {
        Functions\when('wc_get_order')->justReturn(false);

        $response = (new ReturnHandler($this->resolver))->handle(['wc_order' => '999999'], true, self::NOW);

        self::assertSame('https://shop.test/checkout/', $response->url);
        self::assertSame([['اطلاعات بازگشت از کربن معتبر نیست.', 'error']], $response->notices);
    }

    // --- B-01: permission to check a payment is not permission to see the order --------------------

    public function testBrowserWithoutKeyNeverGetsTheOrderUrl(): void
    {
        foreach ([[true, 'success', 'paid'], [false, 'success', 'pending'], [false, 'failed', 'cancelled']] as [$paid, $status, $case]) {
            $this->verifies($paid);
            $order = $this->order();

            $response = $this->handle($order, ['status' => $status, 'token' => 'tok-2']);

            self::assertSame('https://shop.test/shop/', $response->url, $case);
            self::assertStringNotContainsString($order->order_key, $response->url . json_encode($response->notices), $case);
            self::assertStringNotContainsString('1287', $response->url . json_encode($response->notices), $case);
            self::assertCount(1, $response->notices, $case);
            self::assertSame($paid ? 'processing' : ($status === 'failed' ? 'failed' : 'pending'), $order->status, 'The payment itself is still processed.');
        }
    }

    public function testBrowserWithoutKeyOrKnownTokenLearnsNothing(): void
    {
        foreach (['pending', 'processing'] as $status) {
            foreach ([['token' => 'guess'], [], ['key' => ''], ['key' => ['x'], 'token' => 'tok-2'], ['key' => 'nope', 'token' => 'tok-2']] as $query) {
                $response = $this->handle($this->order(['status' => $status]), $query);

                self::assertSame('https://shop.test/checkout/', $response->url);
                self::assertSame([['اطلاعات بازگشت از کربن معتبر نیست.', 'error']], $response->notices, 'Same answer as for an order that does not exist.');
            }
        }
        self::assertSame([], $this->http->requests);
    }

    public function testWebhookWithoutKeyOrKnownTokenGets404(): void
    {
        $response = $this->handle($this->order(['status' => 'processing']), ['token' => 'guess'], false);

        self::assertSame(404, $response->status);
        self::assertSame(['outcome' => ReturnOutcome::UNKNOWN_ORDER], $response->body);
    }

    public function testLoggedInOwnerWithoutKeyStillSeesTheOrder(): void
    {
        $this->verifies(false);
        Functions\when('get_current_user_id')->justReturn(42);

        $response = $this->handle($this->order(['customer_id' => 42]), ['status' => 'failed', 'token' => 'tok-2']);

        self::assertStringStartsWith('https://shop.test/my-account/view-order/1287/', $response->url);
    }

    // --- Q-01: a temporary failure must be retried -------------------------------------------------

    public function testWebhookIsAskedToRetryWhileThereIsNoFinalAnswer(): void
    {
        $this->http->failNetwork();
        $order = $this->order();
        $response = $this->handle($order, ['key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2'], false);

        self::assertSame(503, $response->status);
        self::assertSame(['outcome' => ReturnOutcome::API_ERROR], $response->body);
        self::assertSame('pending', $order->status);
        self::assertSame(['at' => self::NOW, 'result' => OrderMeta::CHECK_ERROR], OrderMeta::lastCheck($order));

        $this->verifies(false);
        self::assertSame(503, $this->handle($this->order(), ['key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2'], false)->status);
    }

    // --- Q-02 / Q-03: amount and token must match --------------------------------------------------

    public function testVerifiesWithTheAmountTheTokenWasCreatedWith(): void
    {
        $this->verifies(true, 'tok-2', 100000000);
        $order = $this->order();
        $order->meta[OrderMeta::TOKEN_AMOUNTS] = ['tok-2' => 100000000];

        $this->handle($order, ['key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2']);

        self::assertSame(100000000, $this->http->requests[0]['payload']['invoice_amount']);
        self::assertSame('on-hold', $order->status, 'Paid, but not what the order costs now: a person decides.');
        self::assertSame(OrderMeta::STATUS_REVIEW, $order->get_meta(OrderMeta::STATUS));
        self::assertSame('tok-2', $order->transaction_id);
        self::assertStringContainsString('100,000,000 ریال', $order->status_notes[0]);

        // Coming back again changes nothing and asks Carbon nothing.
        $response = $this->handle($order, ['key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2']);
        self::assertStringContainsString('carbon_result=review', $response->url);
        self::assertCount(1, $this->http->requests);
        self::assertCount(1, $order->status_notes);
    }

    public function testThousandTomanPaymentStartedBy10IsFlaggedNotCompleted(): void
    {
        // 1.0.0 sent 5,000 «هزار تومان» as 5,000,000 Rial instead of 50,000,000.
        $this->verifies(true, 'tok-2', 5000000);
        $order = $this->order(['currency' => 'IRHT', 'total' => 5000.0]);

        $this->handle($order, ['key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2']);

        self::assertSame(5000000, $this->http->requests[0]['payload']['invoice_amount']);
        self::assertSame('on-hold', $order->status);
    }

    public function testAnAnswerAboutAnotherPaymentDoesNotCompleteTheOrder(): void
    {
        $this->verifies(true, 'tok-1');
        self::assertSame(ReturnOutcome::API_ERROR, $this->resolver->resolve($this->order(), 'success', 'tok-2', self::NOW));

        $this->verifies(true, 'tok-2', 1);
        self::assertSame(ReturnOutcome::API_ERROR, $this->resolver->resolve($this->order(), 'success', 'tok-2', self::NOW));

        $this->http->respond(200, ['data' => ['is_paid' => true]]);
        self::assertSame(ReturnOutcome::API_ERROR, $this->resolver->resolve($this->order(), 'success', 'tok-2', self::NOW));
    }

    // --- Q-04: browser and webhook at the same time ------------------------------------------------

    public function testSecondSimultaneousCallbackWaitsAndThenLeavesTheDecisionToTheFirst(): void
    {
        $GLOBALS['wpdb'] = new FakeLockDb('0');
        try {
            $order = $this->order();
            $response = $this->handle($order, ['key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2']);
            self::assertStringContainsString('carbon_result=pending', $response->url);
            self::assertSame([], $this->http->requests);
            self::assertSame([], $order->notes);
            self::assertCount(1, $GLOBALS['wpdb']->queries, 'A lock that was not taken is not released.');

            $GLOBALS['wpdb'] = new FakeLockDb('1');
            $this->verifies(true);
            $this->handle($order, ['key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2']);
            self::assertStringContainsString('GET_LOCK', $GLOBALS['wpdb']->queries[0]);
            self::assertStringContainsString('RELEASE_LOCK', $GLOBALS['wpdb']->queries[1]);

            $this->handle($order, ['key' => 'wc_order_abc123', 'status' => 'success', 'token' => 'tok-2']);
            self::assertCount(1, $this->http->requests);
            self::assertCount(1, $order->notes, 'One payment, one note.');
        } finally {
            unset($GLOBALS['wpdb']);
        }
    }
}

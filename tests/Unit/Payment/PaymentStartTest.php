<?php

namespace Carbon\Pay\Tests\Unit\Payment;

use Carbon\Pay\Api\ApiException;
use Carbon\Pay\Api\CarbonApi;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Payment\PaymentRequestBuilder;
use Carbon\Pay\Payment\PaymentStarter;
use Carbon\Pay\Tests\FakeHttpClient;
use Carbon\Pay\Tests\TestCase;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;

final class PaymentStartTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private function order(): WC_Order
    {
        return new WC_Order([
            'total' => 21396000.0,
            'shipping_total' => 250000.0,
            'items' => [
                new WC_Order_Item_Product([
                    'id' => 318, 'name' => 'گوشی سامسونگ Galaxy A55', 'product_id' => 77,
                    'quantity' => 1, 'subtotal' => 18500000.0, 'total' => 18500000.0, 'total_tax' => 1665000.0,
                ]),
                new WC_Order_Item_Product([
                    'id' => 512, 'name' => 'کاور سیلیکونی A55', 'product_id' => 78,
                    'quantity' => 2, 'subtotal' => 1000000.0, 'total' => 900000.0, 'total_tax' => 81000.0,
                ]),
            ],
            'fees' => [
                new WC_Order_Item_Fee(['id' => 9, 'name' => 'بسته‌بندی', 'total' => 50000.0]),
                new WC_Order_Item_Fee(['id' => 10, 'name' => 'تخفیف', 'total' => -50000.0]),
            ],
        ]);
    }

    public function testBuildsCreatePaymentPayloadInRial(): void
    {
        $payload = (new PaymentRequestBuilder())->build($this->order(), 'https://shop.test/wc-api/wc_carbon_pay/?wc_order=1287', '09121234567', '0012345679');

        self::assertSame('1287', $payload['invoice_reference']);
        self::assertSame(213960000, $payload['invoice_amount']);
        self::assertSame('علی', $payload['payer_first_name']);
        self::assertSame('09121234567', $payload['payer_mobile']);
        self::assertSame('0012345679', $payload['payer_national_code']);
        self::assertSame('پرداخت سفارش #1287', $payload['description']);
        self::assertArrayNotHasKey('merchant_code', $payload, 'CarbonApi adds merchant_code.');

        self::assertSame([
            'reference' => '77', 'name' => 'گوشی سامسونگ Galaxy A55', 'quantity' => 1,
            // The negative fee (-50,000 Toman), which Carbon cannot take as a line of its own.
            'unit_price' => 185000000, 'unit_discount' => 500000, 'unit_tax_amount' => 16650000, 'is_product' => true,
        ], $payload['items'][0]);

        // 2 × 500,000 with 100,000 total discount → 50,000 per unit.
        self::assertSame(5000000, $payload['items'][1]['unit_price']);
        self::assertSame(500000, $payload['items'][1]['unit_discount']);
        self::assertSame(405000, $payload['items'][1]['unit_tax_amount']);

        self::assertSame('FEE-9', $payload['items'][2]['reference']);
        self::assertFalse($payload['items'][2]['is_product']);

        self::assertSame('SEND-COST', $payload['items'][3]['reference']);
        self::assertSame(2500000, $payload['items'][3]['unit_price']);
        self::assertCount(4, $payload['items']);

        self::assertSame($payload['invoice_amount'], self::sum($payload['items']));
    }

    /** Carbon's documented contract: price, discount and tax are per unit. */
    private static function sum(array $items): int
    {
        return array_sum(array_map(static function (array $item) {
            return $item['quantity'] * ($item['unit_price'] - $item['unit_discount'] + $item['unit_tax_amount']);
        }, $items));
    }

    private static function items(WC_Order $order): array
    {
        return (new PaymentRequestBuilder())->build($order, 'cb', 'm', 'n')['items'];
    }

    /**
     * B-04, the example of the review: 3 × 7,000,000 − 1,000,000 + 500,000 shipping = 20,500,000 Rial.
     */
    public function testDiscountThatDoesNotDivideEvenlyStillAddsUp(): void
    {
        $items = self::items(new WC_Order([
            'currency' => 'IRR', 'total' => 20500000.0, 'shipping_total' => 500000.0,
            'items' => [new WC_Order_Item_Product(['id' => 1, 'name' => 'کالا', 'product_id' => 5, 'quantity' => 3, 'subtotal' => 21000000.0, 'total' => 20000000.0])],
        ]));

        self::assertSame(20500000, self::sum($items));
        self::assertSame([[1, 333334], [2, 333333], [1, 0]], array_map(static function (array $item) {
            return [$item['quantity'], $item['unit_discount']];
        }, $items));
        self::assertSame(['5', '5', 'SEND-COST'], array_column($items, 'reference'));
    }

    public function testNegativeFeeBecomesADiscountOfTheLargestLine(): void
    {
        $items = self::items(new WC_Order([
            'currency' => 'IRT', 'total' => 90000.0,
            'items' => [
                new WC_Order_Item_Product(['id' => 1, 'name' => 'الف', 'product_id' => 1, 'quantity' => 1, 'subtotal' => 20000.0, 'total' => 20000.0]),
                new WC_Order_Item_Product(['id' => 2, 'name' => 'ب', 'product_id' => 2, 'quantity' => 1, 'subtotal' => 80000.0, 'total' => 80000.0]),
            ],
            'fees' => [new WC_Order_Item_Fee(['id' => 3, 'name' => 'تخفیف ویژه', 'total' => -10000.0])],
        ]));

        self::assertSame([0, 100000], array_column($items, 'unit_discount'));
        self::assertSame(900000, self::sum($items));
    }

    public function testAmountNoLineExplainsGetsItsOwnRow(): void
    {
        $items = self::items(new WC_Order(['currency' => 'IRR', 'total' => 1000.0, 'items' => [
            new WC_Order_Item_Product(['id' => 1, 'name' => 'الف', 'product_id' => 1, 'quantity' => 1, 'subtotal' => 990.0, 'total' => 990.0]),
        ]]));

        self::assertSame('ADJUSTMENT', $items[1]['reference']);
        self::assertSame(10, $items[1]['unit_price']);
        self::assertFalse($items[1]['is_product']);
    }

    /**
     * Any mix of quantities, coupons, taxes and fees: exact sum, and nothing CreateOnlineValidator refuses.
     */
    public function testItemsAlwaysAddUpToTheInvoiceAmount(): void
    {
        mt_srand(20261225);
        foreach (['IRR', 'IRT', 'IRHR', 'IRHT'] as $currency) {
            for ($run = 0; $run < 500; $run++) {
                $lines = [];
                $total = 0.0;
                for ($i = mt_rand(1, 5); $i > 0; $i--) {
                    $subtotal = mt_rand(1, 9000000) / mt_rand(1, 7);
                    $paid = $subtotal * mt_rand(0, 100) / 100;
                    $tax = $paid * 0.1;
                    $total += $paid + $tax;
                    $lines[] = new WC_Order_Item_Product(['id' => $i, 'name' => 'x', 'product_id' => $i, 'quantity' => mt_rand(1, 13), 'subtotal' => $subtotal, 'total' => $paid, 'total_tax' => $tax]);
                }
                $fee = $total * mt_rand(-90, 50) / 100;
                $order = new WC_Order(['currency' => $currency, 'total' => round($total + $fee), 'items' => $lines, 'fees' => [new WC_Order_Item_Fee(['id' => 1, 'name' => 'f', 'total' => $fee])]]);

                $payload = (new PaymentRequestBuilder())->build($order, 'cb', 'm', 'n');
                self::assertSame($payload['invoice_amount'], self::sum($payload['items']));
                foreach ($payload['items'] as $item) {
                    self::assertGreaterThanOrEqual(1, $item['quantity']);
                    self::assertGreaterThanOrEqual(0, min($item['unit_price'], $item['unit_discount'], $item['unit_tax_amount']));
                }
            }
        }
    }

    public function testChangedTotalGetsANewTokenInsteadOfTheOldAmount(): void
    {
        $http = (new FakeHttpClient())
            ->respond(200, ['data' => ['token' => 'tok-1', 'redirect_url' => 'u1']])
            ->respond(200, ['data' => ['token' => 'tok-2', 'redirect_url' => 'u2']]);
        $starter = new PaymentStarter(new CarbonApi($http, 'https://api.carbon.ir', 'MRC'), new PaymentRequestBuilder(), 1200);
        $order = $this->order();

        $starter->start($order, 'cb', 'm', 'n', self::NOW);
        self::assertSame(213960000, OrderMeta::sentAmount($order, 'tok-1'));

        $order->total = 21500000.0;
        self::assertSame('u2', $starter->start($order, 'cb', 'm', 'n', self::NOW + 5));
        self::assertSame(['tok-1' => 213960000, 'tok-2' => 215000000], $order->get_meta(OrderMeta::TOKEN_AMOUNTS));
    }

    public function testStartCreatesTokenAndRemembersIt(): void
    {
        $http = (new FakeHttpClient())->respond(200, ['data' => ['token' => 'tok-1', 'redirect_url' => 'https://cpg.carbon.ir/payments/tok-1']]);
        $starter = new PaymentStarter(new CarbonApi($http, 'https://api.carbon.ir', 'MRC'), new PaymentRequestBuilder(), 1200);
        $order = $this->order();

        $url = $starter->start($order, 'https://shop.test/cb', '09121234567', '0012345679', self::NOW);

        self::assertSame('https://cpg.carbon.ir/payments/tok-1', $url);
        self::assertSame('tok-1', $order->get_meta(OrderMeta::TOKEN));
        self::assertSame(['tok-1'], $order->get_meta(OrderMeta::TOKENS));
        self::assertSame(self::NOW, $order->get_meta(OrderMeta::TOKEN_CREATED_AT));
        self::assertSame('خریدار به صفحه پرداخت کربن هدایت شد. شناسه پرداخت: tok-1', $order->notes[0]);
        self::assertGreaterThan(0, $order->saves);
    }

    public function testReloadReusesAFreshTokenInsteadOfOpeningASecondCarbonOrder(): void
    {
        $http = (new FakeHttpClient())
            ->respond(200, ['data' => ['token' => 'tok-1', 'redirect_url' => 'https://cpg.carbon.ir/payments/tok-1']])
            ->respond(200, ['data' => ['token' => 'tok-2', 'redirect_url' => 'https://cpg.carbon.ir/payments/tok-2']]);
        $starter = new PaymentStarter(new CarbonApi($http, 'https://api.carbon.ir', 'MRC'), new PaymentRequestBuilder(), 1200);
        $order = $this->order();

        $starter->start($order, 'cb', '09121234567', '0012345679', self::NOW);
        self::assertSame('https://cpg.carbon.ir/payments/tok-1', $starter->start($order, 'cb', '09121234567', '0012345679', self::NOW + 600));
        self::assertCount(1, $http->requests);

        // Past TTL − 2 min: a new token, and the old one is still accepted on callback.
        self::assertSame('https://cpg.carbon.ir/payments/tok-2', $starter->start($order, 'cb', '09121234567', '0012345679', self::NOW + 1100));
        self::assertSame(['tok-1', 'tok-2'], OrderMeta::tokens($order));
    }

    public function testForgettingTheRedirectForcesANewToken(): void
    {
        $http = (new FakeHttpClient())
            ->respond(200, ['data' => ['token' => 'tok-1', 'redirect_url' => 'u1']])
            ->respond(200, ['data' => ['token' => 'tok-2', 'redirect_url' => 'u2']]);
        $starter = new PaymentStarter(new CarbonApi($http, 'https://api.carbon.ir', 'MRC'), new PaymentRequestBuilder(), 1200);
        $order = $this->order();

        $starter->start($order, 'cb', 'm', 'n', self::NOW);
        OrderMeta::forgetRedirect($order);

        self::assertSame('u2', $starter->start($order, 'cb', 'm', 'n', self::NOW + 5));
    }

    public function testApiErrorLeavesOrderUntouched(): void
    {
        $http = (new FakeHttpClient())->respond(422, ['type' => 'validation_error', 'errors' => ['national_code' => ['x']]]);
        $starter = new PaymentStarter(new CarbonApi($http, 'https://api.carbon.ir', 'MRC'), new PaymentRequestBuilder(), 1200);
        $order = $this->order();

        try {
            $starter->start($order, 'cb', 'm', 'n', self::NOW);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(ApiException::KIND_VALIDATION, $e->kind());
        }

        self::assertSame('', $order->get_meta(OrderMeta::TOKEN));
        self::assertSame([], $order->notes);
    }

    public function testLegacyTokenIsReadUntilMigrated(): void
    {
        $order = new WC_Order(['meta' => [OrderMeta::LEGACY_TOKEN => 'gsm-tok']]);

        self::assertSame('gsm-tok', OrderMeta::token($order));
        self::assertSame(['gsm-tok'], OrderMeta::tokens($order));

        $order->update_meta_data(OrderMeta::TOKEN, 'carbon-tok');
        self::assertSame('carbon-tok', OrderMeta::token($order));
    }
}

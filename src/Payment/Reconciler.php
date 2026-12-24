<?php

namespace Carbon\Pay\Payment;

use Carbon\Pay\Api\ApiException;
use Carbon\Pay\Api\CarbonApi;
use Carbon\Pay\GatewayId;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Plugin;
use Carbon\Pay\Support\Money;
use WC_Order;

/**
 * «بررسی با کربن»: asks Carbon about every token an unpaid order has, to catch payments whose
 * callback and webhook never arrived. Verify is the only source of truth, as in ReturnResolver.
 * A "not paid" answer changes nothing: the order keeps its status and can still be paid.
 */
final class Reconciler
{
    public const PAID = 'paid';
    public const UNPAID = 'unpaid';
    public const ERROR = 'error';
    public const SKIPPED = 'skipped';

    public const LABELS = [
        self::PAID => 'پرداخت در کربن تایید شد و سفارش پرداخت‌شده ثبت شد.',
        self::UNPAID => 'کربن پرداختی برای این سفارش ثبت نکرده است.',
        self::ERROR => 'پاسخ کربن دریافت نشد؛ کمی بعد دوباره بررسی کنید.',
        self::SKIPPED => 'این سفارش پرداخت کربنِ باز ندارد.',
    ];

    /** @var CarbonApi */
    private $api;

    /** @var ReturnHandler */
    private $handler;

    public function __construct(CarbonApi $api, ReturnHandler $handler)
    {
        $this->api = $api;
        $this->handler = $handler;
    }

    public function reconcile(WC_Order $order, int $now): string
    {
        $tokens = OrderMeta::tokens($order);
        if (!GatewayId::owns($order) || $order->is_paid() || !$order->needs_payment() || $tokens === []) {
            return self::SKIPPED;
        }

        $failed = false;
        // Newest first: the latest attempt is the most likely to have been paid.
        foreach (array_reverse($tokens) as $token) {
            try {
                $result = $this->api->verify(
                    $token,
                    (string) $order->get_order_number(),
                    Money::toRial((string) $order->get_currency(), $order->get_total())
                );
            } catch (ApiException $e) {
                if (!in_array($e->kind(), [ApiException::KIND_TOKEN, ApiException::KIND_AMOUNT_MISMATCH], true)) {
                    $failed = true;
                    Plugin::logApiError('reconcile', $e, $order);
                }
                continue;
            }

            if ($result['is_paid']) {
                $order->add_order_note('این پرداخت در «بررسی با کربن» پیدا شد؛ بازگشت از کربن به فروشگاه نرسیده بود.');
                $this->handler->apply($order, ReturnOutcome::PAID, $token, $now);

                return self::PAID;
            }
        }

        if ($failed) {
            return self::ERROR;
        }
        // Only a definite "not paid" counts as checked; after an error the next run asks again.
        $order->update_meta_data(OrderMeta::RECONCILED_AT, $now);
        $order->save();

        return self::UNPAID;
    }
}

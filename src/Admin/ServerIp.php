<?php

namespace Carbon\Pay\Admin;

use Carbon\Pay\Api\ApiException;
use Carbon\Pay\Api\HttpClient;
use Carbon\Pay\Plugin;

/**
 * «نمایش IP سرور» in the gateway settings: asks ip.carbon.ir which outbound IP this WordPress
 * server uses, so the merchant can register it with Carbon. The request runs only on button click.
 */
final class ServerIp
{
    public const ACTION = 'carbon_pay_check_server_ip';

    public const ENDPOINT = 'https://ip.carbon.ir/json';

    public function register(): void
    {
        add_action('wp_ajax_' . self::ACTION, [$this, 'handle']);
    }

    public function handle(): void
    {
        check_ajax_referer(self::ACTION);
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(null, 403);
        }

        wp_send_json_success(self::lookup(Plugin::instance()->httpClient()));
    }

    /**
     * @return array{status: string, title: string, text: string, ip?: string}
     */
    public static function lookup(HttpClient $http): array
    {
        try {
            $response = $http->get(self::ENDPOINT);
        } catch (ApiException $e) {
            Plugin::logApiError('server IP lookup', $e);

            return self::result(
                'error',
                'دریافت IP سرور انجام نشد',
                sprintf('سرور به %s دسترسی ندارد (%s). فایروال، DNS یا پروکسی خروجی سرور را بررسی کنید.', self::ENDPOINT, $e->getMessage())
            );
        }

        if (!$response->isSuccessful()) {
            return self::result(
                'warning',
                'پاسخ ip.carbon.ir قابل بررسی نبود',
                sprintf('ip.carbon.ir پاسخ غیرمنتظره داد (HTTP %d). کمی بعد دوباره امتحان کنید.', $response->statusCode())
            );
        }

        $data = $response->json();
        $ip = is_array($data) && isset($data['ip']) && is_string($data['ip']) ? trim($data['ip']) : '';
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return self::result(
                'warning',
                'پاسخ ip.carbon.ir قابل بررسی نبود',
                'پاسخ ip.carbon.ir شامل IP معتبر نبود. کمی بعد دوباره امتحان کنید.'
            );
        }

        return self::result(
            'success',
            'IP سرور وردپرس',
            'این IP خروجی سرور شماست؛ برای پذیرش پرداخت‌ها آن را در پنل کاربری کربن ثبت کنید.',
            $ip
        );
    }

    /**
     * @return array{status: string, title: string, text: string, ip?: string}
     */
    private static function result(string $status, string $title, string $text, ?string $ip = null): array
    {
        $result = ['status' => $status, 'title' => $title, 'text' => $text];
        if ($ip !== null) {
            $result['ip'] = $ip;
        }

        return $result;
    }
}

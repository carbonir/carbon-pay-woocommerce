<?php

namespace Carbon\Pay\Tests\Unit\Report;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Carbon\Pay\Admin\ConnectionCheck;
use Carbon\Pay\Api\CarbonApi;
use Carbon\Pay\Report\ApiHealth;
use Carbon\Pay\Report\Period;
use Carbon\Pay\Tests\FakeHttpClient;
use Carbon\Pay\Tests\TestCase;
use DateTimeImmutable;
use DateTimeZone;

final class ApiHealthTest extends TestCase
{
    public function testRecordCountsCallsErrorsKindsAndLatency(): void
    {
        $log = ApiHealth::record([], '2026-11-01', null, 120);
        $log = ApiHealth::record($log, '2026-11-01', 'network', 5000);
        $log = ApiHealth::record($log, '2026-11-01', 'network', 80);
        $log = ApiHealth::record($log, '2026-10-31', 'ip', 40);

        $this->assertSame(['2026-10-31', '2026-11-01'], array_keys($log));
        $this->assertSame(['calls' => 3, 'errors' => 2, 'ms' => 5200, 'kinds' => ['network' => 2]], $log['2026-11-01']);
    }

    public function testRecordKeepsOnlyRecentDays(): void
    {
        $log = [];
        for ($i = 0; $i < ApiHealth::KEEP_DAYS + 5; $i++) {
            $log[sprintf('2025-%03d', $i)] = ['calls' => 1, 'errors' => 0, 'ms' => 1, 'kinds' => []];
        }
        $log = ApiHealth::record($log, '2026-11-01', null, 1);

        $this->assertCount(ApiHealth::KEEP_DAYS, $log);
        $this->assertArrayHasKey('2026-11-01', $log);
        $this->assertArrayNotHasKey('2025-000', $log);
    }

    public function testSummaryOverPeriod(): void
    {
        $tz = new DateTimeZone('Asia/Tehran');
        $period = Period::lastDays(3, (new DateTimeImmutable('2026-11-01 12:00', $tz))->getTimestamp(), $tz);
        $log = [
            '2026-10-20' => ['calls' => 50, 'errors' => 50, 'ms' => 1, 'kinds' => ['server' => 50]],
            '2026-10-30' => ['calls' => 4, 'errors' => 1, 'ms' => 400, 'kinds' => ['ip' => 1]],
            '2026-11-01' => ['calls' => 6, 'errors' => 2, 'ms' => 600, 'kinds' => ['network' => 2]],
        ];

        $summary = ApiHealth::summary($log, $period);

        $this->assertSame([4, 0, 6], $summary['calls']);
        $this->assertSame([1, 0, 2], $summary['errors']);
        $this->assertSame(10, $summary['total_calls']);
        $this->assertEqualsWithDelta(0.3, $summary['error_rate'], 0.0001);
        $this->assertSame(100, $summary['average_ms']);
        $this->assertSame(['network' => 2, 'ip' => 1], $summary['kinds']);

        $none = ApiHealth::summary([], $period);
        $this->assertNull($none['error_rate']);
        $this->assertNull($none['average_ms']);
    }

    public function testConnectionProbeIsNotCounted(): void
    {
        Functions\when('wp_date')->justReturn('2026-11-01');
        $health = new ApiHealth();

        $health->onRequest('/v1/cpg/payments/verify', 'token', 30, ConnectionCheck::PROBE_TOKEN);
        $this->assertArrayNotHasKey(ApiHealth::OPTION, $this->options);

        $health->onRequest('/v1/cpg/payments/verify', 'token', 30, 'real-token');
        $this->assertSame(1, $this->options[ApiHealth::OPTION]['2026-11-01']['errors']);
    }

    public function testCarbonApiReportsEveryCall(): void
    {
        $http = (new FakeHttpClient())
            ->respond(200, ['data' => ['token' => 't', 'redirect_url' => 'https://cpg/t']])
            ->respond(403, ['type' => 'ip_address_error', 'message' => 'IP']);
        $api = new CarbonApi($http, 'https://api.carbon.ir', 'MRC');

        Actions\expectDone('carbon_pay_api_request')->once()->with('/v1/cpg/payments', null, \Mockery::type('int'), '');
        Actions\expectDone('carbon_pay_api_request')->once()->with('/v1/cpg/payments/verify', 'ip', \Mockery::type('int'), 'tok');

        $api->createPayment(['invoice_reference' => '1']);
        try {
            $api->verify('tok', '1', 10);
            $this->fail('expected ApiException');
        } catch (\Carbon\Pay\Api\ApiException $e) {
            $this->assertSame('ip', $e->kind());
        }
    }

    public function testKindLabels(): void
    {
        $this->assertSame('IP سرور ثبت نشده', ApiHealth::kindLabel('ip'));
        $this->assertSame('something_new', ApiHealth::kindLabel('something_new'));
    }
}

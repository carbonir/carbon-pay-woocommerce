<?php

namespace Carbon\Pay\Tests\Unit\Report;

use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Report\CarbonReport;
use Carbon\Pay\Report\Period;
use Carbon\Pay\Report\ReportRow;
use Carbon\Pay\Tests\TestCase;
use DateTimeImmutable;
use DateTimeZone;
use WC_Order;

final class CarbonReportTest extends TestCase
{
    /** @var DateTimeZone */
    private $tz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tz = new DateTimeZone('Asia/Tehran');
    }

    /** 2026-11-01 15:00 Tehran. */
    private function now(): int
    {
        return (new DateTimeImmutable('2026-11-01 15:00:00', $this->tz))->getTimestamp();
    }

    private function local(string $local): int
    {
        return (new DateTimeImmutable($local, $this->tz))->getTimestamp();
    }

    private function row(array $props): ReportRow
    {
        static $id = 100;

        return new ReportRow($props + ['id' => ++$id, 'carbon' => true, 'state' => ReportRow::PAID, 'total' => 1000, 'attempts' => 1]);
    }

    public function testPeriodCoversWholeLocalDaysEndingToday(): void
    {
        $period = Period::lastDays(7, $this->now(), $this->tz);

        $this->assertSame($this->local('2026-10-26 00:00:00'), $period->from());
        $this->assertSame($this->local('2026-11-01 23:59:59'), $period->to());
        $this->assertSame(['2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29', '2026-10-30', '2026-10-31', '2026-11-01'], $period->dayKeys());
        $this->assertSame($this->local('2026-10-19 00:00:00'), $period->previous()->from());
        $this->assertSame($this->local('2026-10-25 23:59:59'), $period->previous()->to());
        $this->assertTrue($period->contains($this->local('2026-10-26 00:00:00')));
        $this->assertFalse($period->contains($this->local('2026-10-25 23:59:59')));
    }

    public function testRangeInputIsLimitedToOfferedRanges(): void
    {
        $this->assertSame(7, Period::sanitizeRange('7'));
        $this->assertSame(365, Period::sanitizeRange(365));
        $this->assertSame(Period::DEFAULT_RANGE, Period::sanitizeRange('10'));
        $this->assertSame(Period::DEFAULT_RANGE, Period::sanitizeRange('abc'));
    }

    public function testRowFromOrder(): void
    {
        $order = new WC_Order([
            'status' => 'processing',
            'total' => 2500.0,
            'meta' => [
                OrderMeta::TOKEN => 'tok-2',
                OrderMeta::TOKENS => ['tok-1', 'tok-2'],
                OrderMeta::TOKEN_CREATED_AT => 1000,
                OrderMeta::VERIFIED_AT => 1150,
            ],
        ]);
        $row = ReportRow::fromOrder($order);

        $this->assertTrue($row->carbon);
        $this->assertSame(ReportRow::PAID, $row->state);
        $this->assertSame(2, $row->attempts);
        $this->assertSame(150, $row->timeToPay());
        $this->assertSame(strtotime('2026-10-22T14:18:00+03:30'), $row->createdAt);
        $this->assertSame('tok-2', $row->token);

        $other = ReportRow::fromOrder(new WC_Order(['payment_method' => 'cod', 'status' => 'completed', 'meta' => [OrderMeta::TOKEN => 'x']]));
        $this->assertFalse($other->carbon);
        $this->assertSame(0, $other->attempts);
        $this->assertSame('', $other->token);
    }

    public function testStates(): void
    {
        $this->assertSame(ReportRow::REFUNDED, ReportRow::fromOrder(new WC_Order(['status' => 'refunded']))->state);
        $this->assertSame(ReportRow::REFUNDED, ReportRow::fromOrder(new WC_Order(['status' => 'processing', 'meta' => [OrderMeta::STATUS => OrderMeta::STATUS_REFUND]]))->state);
        $this->assertSame(ReportRow::FAILED, ReportRow::fromOrder(new WC_Order(['status' => 'failed']))->state);
        $this->assertSame(ReportRow::CANCELLED, ReportRow::fromOrder(new WC_Order(['status' => 'cancelled']))->state);
        $this->assertSame(ReportRow::PENDING, ReportRow::fromOrder(new WC_Order(['status' => 'on-hold']))->state);
    }

    public function testBuild(): void
    {
        $period = Period::lastDays(7, $this->now(), $this->tz);
        $rows = [
            // Current period, Carbon.
            $this->row(['createdAt' => $this->local('2026-10-30 10:15'), 'total' => 3000, 'tokenCreatedAt' => 100, 'verifiedAt' => 130]),
            $this->row(['createdAt' => $this->local('2026-10-30 21:40'), 'total' => 1000, 'attempts' => 2, 'tokenCreatedAt' => 100, 'verifiedAt' => 400]),
            $this->row(['createdAt' => $this->local('2026-11-01 10:05'), 'total' => 2000, 'attempts' => 4, 'tokenCreatedAt' => 100, 'verifiedAt' => 1600]),
            $this->row(['createdAt' => $this->local('2026-10-31 09:00'), 'state' => ReportRow::FAILED, 'total' => 9000]),
            $this->row(['createdAt' => $this->local('2026-10-31 09:30'), 'state' => ReportRow::PENDING, 'attempts' => 0]),
            $this->row(['createdAt' => $this->local('2026-10-31 11:00'), 'state' => ReportRow::REFUNDED, 'total' => 500]),
            // Current period, other gateway.
            $this->row(['createdAt' => $this->local('2026-10-30 12:00'), 'carbon' => false, 'total' => 6000]),
            // Previous period.
            $this->row(['createdAt' => $this->local('2026-10-20 12:00'), 'total' => 4000]),
            // Before both periods: ignored.
            $this->row(['createdAt' => $this->local('2026-10-01 12:00'), 'total' => 99999]),
        ];

        $report = CarbonReport::build($rows, $period);

        $this->assertSame(['days' => 7, 'from' => '2026-10-26', 'to' => '2026-11-01'], $report['range']);

        $kpis = $report['kpis'];
        $this->assertEqualsWithDelta(6000.0, $kpis['revenue']['value'], 0.001);
        $this->assertEqualsWithDelta(4000.0, $kpis['revenue']['previous'], 0.001);
        $this->assertEqualsWithDelta(0.5, $kpis['revenue']['change'], 0.001);
        $this->assertSame(3, $kpis['paid_count']['value']);
        $this->assertEqualsWithDelta(2000.0, $kpis['average']['value'], 0.001);
        // Sent: 3 paid + failed + refunded (attempts 1); the pending order never reached Carbon.
        $this->assertEqualsWithDelta(3 / 5, $kpis['conversion']['value'], 0.001);
        $this->assertEqualsWithDelta(0.5, $kpis['share']['value'], 0.001);
        $this->assertSame(300, $kpis['median_time_to_pay']['value']);
        $this->assertSame(1, $kpis['failed_count']['value']);
        $this->assertEqualsWithDelta(500.0, $kpis['refunded']['value'], 0.001);

        $series = $report['series'];
        $this->assertSame($period->dayKeys(), $series['days']);
        $this->assertEquals([0, 0, 0, 0, 4000, 0, 2000], $series['carbon']);
        $this->assertEquals([0, 0, 0, 0, 6000, 0, 0], $series['other']);
        $this->assertSame([0, 0, 0, 0, 2, 0, 1], $series['paid']);
        $this->assertSame([0, 0, 0, 0, 0, 1, 0], $series['failed']);

        $this->assertSame(['paid' => 3, 'pending' => 1, 'failed' => 1, 'cancelled' => 0, 'refunded' => 1], $report['outcomes']);
        $this->assertSame(['chosen' => 6, 'sent' => 5, 'paid' => 3], $report['funnel']);
        $this->assertSame(
            ['کمتر از ۱ دقیقه' => 1, '۱ تا ۳ دقیقه' => 0, '۳ تا ۵ دقیقه' => 0, '۵ تا ۱۰ دقیقه' => 1, '۱۰ تا ۲۰ دقیقه' => 0, 'بیش از ۲۰ دقیقه' => 1],
            $report['time_to_pay']
        );
        $this->assertSame(2, $report['hours'][10]);
        $this->assertSame(1, $report['hours'][21]);
        $this->assertSame(['1' => 1, '2' => 1, '3+' => 1], $report['attempts']);

        $this->assertCount(1, $report['attention']);
        $this->assertSame(ReportRow::FAILED, $report['attention'][0]->state);
        $this->assertCount(6, $report['recent']);
        $this->assertSame($this->local('2026-11-01 10:05'), $report['recent'][0]->createdAt);
    }

    public function testEmptyPeriod(): void
    {
        $report = CarbonReport::build([], Period::lastDays(30, $this->now(), $this->tz));

        $this->assertSame(0.0, $report['kpis']['revenue']['value']);
        $this->assertNull($report['kpis']['revenue']['change']);
        $this->assertNull($report['kpis']['conversion']['value']);
        $this->assertNull($report['kpis']['share']['value']);
        $this->assertNull($report['kpis']['average']['value']);
        $this->assertNull($report['kpis']['median_time_to_pay']['value']);
        $this->assertCount(30, $report['series']['carbon']);
        $this->assertSame([], $report['attention']);
    }

    public function testMedianAndChange(): void
    {
        $this->assertNull(CarbonReport::median([]));
        $this->assertSame(5, CarbonReport::median([9, 5, 1]));
        $this->assertSame(4, CarbonReport::median([1, 3, 5, 9]));
        $this->assertNull(CarbonReport::change(10.0, 0.0));
        $this->assertNull(CarbonReport::change(null, 3.0));
        $this->assertEqualsWithDelta(-0.25, CarbonReport::change(75.0, 100.0), 0.0001);
    }

    public function testTimeToPayIgnoresMissingOrInvertedTimestamps(): void
    {
        $this->assertNull((new ReportRow(['state' => ReportRow::PAID, 'tokenCreatedAt' => 0, 'verifiedAt' => 50]))->timeToPay());
        $this->assertNull((new ReportRow(['state' => ReportRow::PAID, 'tokenCreatedAt' => 90, 'verifiedAt' => 50]))->timeToPay());
        $this->assertNull((new ReportRow(['state' => ReportRow::FAILED, 'tokenCreatedAt' => 10, 'verifiedAt' => 50]))->timeToPay());
    }

    public function testPaymentOfAnotherAmountIsNotShownAsUnpaid(): void
    {
        $row = new \Carbon\Pay\Report\ReportRow(['carbon' => true, 'attempts' => 1, 'status' => 'on-hold', 'checkResult' => 'review']);
        self::assertTrue($row->needsReview());
        self::assertTrue($row->needsAttention());

        $row->status = 'pending';
        self::assertFalse($row->needsReview(), 'Someone reopened the order.');
    }
}

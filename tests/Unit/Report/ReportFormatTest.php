<?php

namespace Carbon\Pay\Tests\Unit\Report;

use Carbon\Pay\Admin\DashboardWidget;
use Carbon\Pay\Admin\ReportsPage;
use Carbon\Pay\Report\ReportFormat;
use Carbon\Pay\Report\ReportRow;
use Carbon\Pay\Tests\TestCase;

final class ReportFormatTest extends TestCase
{
    public function testPercentAndDuration(): void
    {
        $this->assertSame('۴۳٪', ReportFormat::percent(0.4321));
        $this->assertSame('۴۳٫۲٪', ReportFormat::percent(0.4321, 1));
        $this->assertSame('—', ReportFormat::percent(null));
        $this->assertSame('۴۵ ثانیه', ReportFormat::duration(45));
        $this->assertSame('۲ دقیقه', ReportFormat::duration(120));
        $this->assertSame('۲ دقیقه و ۱۵ ثانیه', ReportFormat::duration(135));
        $this->assertSame('—', ReportFormat::duration(null));
    }

    public function testChangeToneFollowsWhetherHigherIsBetter(): void
    {
        $this->assertSame(['text' => '▲ ۲۵٪', 'tone' => 'up'], ReportFormat::change('revenue', 0.25));
        $this->assertSame(['text' => '▼ ۱۰٪', 'tone' => 'down'], ReportFormat::change('revenue', -0.1));
        $this->assertSame('down', ReportFormat::change('failed_count', 0.5)['tone']);
        $this->assertSame('up', ReportFormat::change('median_time_to_pay', -0.5)['tone']);
        $this->assertSame('flat', ReportFormat::change('revenue', 0.001)['tone']);
        $this->assertSame('none', ReportFormat::change('revenue', null)['tone']);
    }

    public function testTiles(): void
    {
        $kpi = static function ($value, $change = null) {
            return ['value' => $value, 'previous' => null, 'change' => $change];
        };
        $tiles = ReportFormat::tiles([
            'revenue' => $kpi(21396000.0, 0.1),
            'paid_count' => $kpi(12),
            'conversion' => $kpi(0.8),
            'average' => $kpi(null),
            'share' => $kpi(0.25),
            'median_time_to_pay' => $kpi(95),
        ], 'تومان');

        $this->assertSame(['revenue', 'paid_count', 'conversion', 'average', 'share', 'median_time_to_pay'], array_column($tiles, 'key'));
        $this->assertSame('۲۱٬۳۹۶٬۰۰۰', $tiles[0]['value']);
        $this->assertSame('تومان', $tiles[0]['unit']);
        $this->assertSame('up', $tiles[0]['change']['tone']);
        $this->assertSame('۱۲', $tiles[1]['value']);
        $this->assertSame('۸۰٪', $tiles[2]['value']);
        $this->assertSame('—', $tiles[3]['value']);
        $this->assertSame('', $tiles[3]['unit']);
        $this->assertSame('۱ دقیقه و ۳۵ ثانیه', $tiles[5]['value']);
    }

    public function testCsvLinesNeutraliseFormulas(): void
    {
        $this->assertSame("'=HYPERLINK(1)", ReportFormat::csvCell('=HYPERLINK(1)'));
        $this->assertSame("'-1", ReportFormat::csvCell('-1'));
        $this->assertSame('1287', ReportFormat::csvCell('1287'));

        $lines = ReportsPage::csvLines([
            new ReportRow(['id' => 7, 'number' => '=cmd', 'state' => ReportRow::PAID, 'status' => 'processing', 'total' => 2500.5, 'createdAt' => 10, 'tokenCreatedAt' => 20, 'verifiedAt' => 80, 'attempts' => 2, 'token' => 'tok']),
        ], 'IRT', static function (int $ts) {
            return $ts > 0 ? 'T' . $ts : '';
        });

        $this->assertSame('order', $lines[0][0]);
        $this->assertSame(["'=cmd", 'T10', 'paid', 'processing', '2500.5', 'IRT', 'tok', '2', 'T80', '60'], $lines[1]);
    }

    public function testDateTime(): void
    {
        $tz = new \DateTimeZone('Asia/Tehran');
        $ts = (new \DateTimeImmutable('2026-11-01 14:05', $tz))->getTimestamp();

        $expected = class_exists(\IntlDateFormatter::class) ? '۱۴۰۵/۰۸/۱۰ ۱۴:۰۵' : '۲۰۲۶/۱۱/۰۱ ۱۴:۰۵';
        $this->assertSame($expected, ReportFormat::dateTime($ts, $tz));
        $this->assertSame('', ReportFormat::dateTime(0, $tz));
    }

    public function testSparkline(): void
    {
        $this->assertSame('', DashboardWidget::sparkline([5], 100, 20));
        $this->assertSame('2,18 50,2 98,18', DashboardWidget::sparkline([0, 10, 0], 100, 20));
        $this->assertSame('2,18 98,18', DashboardWidget::sparkline([0, 0], 100, 20));
    }
}

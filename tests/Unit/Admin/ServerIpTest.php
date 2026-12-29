<?php

namespace Carbon\Pay\Tests\Unit\Admin;

use Carbon\Pay\Admin\ServerIp;
use Carbon\Pay\Tests\FakeHttpClient;
use Carbon\Pay\Tests\TestCase;

final class ServerIpTest extends TestCase
{
    /** @var FakeHttpClient */
    private $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeHttpClient();
    }

    public function testLookupReturnsTheServerIpFromIpCarbonIr(): void
    {
        $this->http->respond(200, ['ip' => '89.219.65.80']);

        $result = ServerIp::lookup($this->http);

        self::assertSame('success', $result['status']);
        self::assertSame('89.219.65.80', $result['ip']);
        self::assertSame('IP سرور وردپرس', $result['title']);
        self::assertSame([['method' => 'GET', 'url' => 'https://ip.carbon.ir/json']], $this->http->requests);
    }

    public function testInvalidBodyIsAWarningWithoutAnIp(): void
    {
        $this->http->respondRaw(200, '<html>not json</html>');

        $result = ServerIp::lookup($this->http);

        self::assertSame('warning', $result['status']);
        self::assertSame('پاسخ ip.carbon.ir قابل بررسی نبود', $result['title']);
        self::assertArrayNotHasKey('ip', $result);
    }

    public function testInvalidIpIsRejected(): void
    {
        $this->http->respond(200, ['ip' => 'not-an-ip']);

        $result = ServerIp::lookup($this->http);

        self::assertSame('warning', $result['status']);
        self::assertArrayNotHasKey('ip', $result);
    }

    public function testUnexpectedHttpStatusIsAWarning(): void
    {
        $this->http->respond(503, []);

        $result = ServerIp::lookup($this->http);

        self::assertSame('warning', $result['status']);
        self::assertStringContainsString('HTTP 503', $result['text']);
    }

    public function testNetworkFailureNamesIpCarbonIr(): void
    {
        $this->http->failNetwork('cURL error 6: Could not resolve host');

        $result = ServerIp::lookup($this->http);

        self::assertSame('error', $result['status']);
        self::assertSame('دریافت IP سرور انجام نشد', $result['title']);
        self::assertStringContainsString('https://ip.carbon.ir/json', $result['text']);
        self::assertStringContainsString('Could not resolve host', $result['text']);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Notifications\Application\WebPushDelivery;
use Codeception\Test\Unit;

use function PHPUnit\Framework\assertNull;
use function PHPUnit\Framework\assertSame;

final class WebPushDeliveryGuardTest extends Unit
{
    private string|false $previousHosts;
    private string|false $previousPreview;

    protected function setUp(): void
    {
        $this->previousHosts = getenv('WEB_PUSH_ALLOWED_HOSTS');
        $this->previousPreview = getenv('WEB_PUSH_PREVIEW');
        putenv('WEB_PUSH_ALLOWED_HOSTS=push.example.com,updates.example.org');
    }

    protected function tearDown(): void
    {
        putenv($this->previousHosts === false ? 'WEB_PUSH_ALLOWED_HOSTS' : 'WEB_PUSH_ALLOWED_HOSTS=' . $this->previousHosts);
        putenv($this->previousPreview === false ? 'WEB_PUSH_PREVIEW' : 'WEB_PUSH_PREVIEW=' . $this->previousPreview);
    }

    public function testOnlyExactConfiguredHttpsHostsAreAllowed(): void
    {
        assertSame('push.example.com', WebPushDelivery::allowedHost('https://push.example.com/send/abc'));
        assertSame('updates.example.org', WebPushDelivery::allowedHost('https://UPDATES.example.org/send/abc'));

        assertNull(WebPushDelivery::allowedHost('https://evil.example.com/send/abc'));
        assertNull(WebPushDelivery::allowedHost('https://sub.push.example.com/send/abc'));
        assertNull(WebPushDelivery::allowedHost('http://push.example.com/send/abc'));
        assertNull(WebPushDelivery::allowedHost('https://push.example.com:8443/send/abc'));
        assertNull(WebPushDelivery::allowedHost('https://user:pass@push.example.com/send/abc'));
        assertNull(WebPushDelivery::allowedHost('https://127.0.0.1/send/abc'));
        assertNull(WebPushDelivery::allowedHost('https://push.example.com/send/abc#fragment'));
        assertNull(WebPushDelivery::allowedHost("https://push.example.com/send/abc\nhost:evil"));
    }

    public function testPreviewModeIsStrictlyVersioned(): void
    {
        putenv('WEB_PUSH_PREVIEW=full');
        assertSame('full', WebPushDelivery::previewMode());
        putenv('WEB_PUSH_PREVIEW=title');
        assertSame('title', WebPushDelivery::previewMode());
        putenv('WEB_PUSH_PREVIEW=leaky');
        assertSame('generic', WebPushDelivery::previewMode());
        putenv('WEB_PUSH_PREVIEW');
        assertSame('generic', WebPushDelivery::previewMode());
    }

    public function testOnlyFullPreviewsExposeTheLocalizedBodyAndInternalLink(): void
    {
        $payload = new \ReflectionMethod(WebPushDelivery::class, 'payload');
        $notice = [
            'id' => 'notice', 'category' => 'billing', 'title' => 'Платёж получен',
            'body' => 'Сумма 5.00 RUB', 'resourcePath' => '/billing', 'groupKey' => '',
        ];
        $base = ['v' => 1, 'id' => 'notice', 'token' => 'token', 'silent' => false, 'vibrate' => false];
        foreach (['generic', 'unknown', 'title', 'full'] as $mode) {
            putenv('WEB_PUSH_PREVIEW=' . $mode);
            $expected = $base;
            if ($mode === 'title' || $mode === 'full') {
                $expected['title'] = $notice['title'];
            }
            if ($mode === 'full') {
                $expected += ['body' => $notice['body'], 'category' => 'billing', 'url' => '/billing'];
            }
            assertSame($expected, json_decode($payload->invoke(null, $notice, 'token', true, false), true, flags: JSON_THROW_ON_ERROR));
        }
    }
}

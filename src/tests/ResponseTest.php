<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use Pomf\Uguu\Classes\Response;

final class ResponseTest extends TestCase
{
    private function capture(callable $fn): string
    {
        ob_start();
        $fn();
        return (string) ob_get_clean();
    }

    public function testJsonSuccessIncludesExpiresAt(): void
    {
        $response = new Response('json');
        $body = $this->capture(fn () => $response->send([
            ['url' => 'https://uguu.test/files/abcdefghij.txt', 'size' => 5, 'expires_at' => 1234567890],
        ]));
        $data = json_decode($body, true);
        self::assertTrue($data['success']);
        self::assertSame(1234567890, $data['files'][0]['expires_at']);
    }

    public function testHtmlSuccessEscapesUrls(): void
    {
        $response = new Response('html');
        $body = $this->capture(fn () => $response->send([
            ['url' => 'https://uguu.test/files/"onmouseover="alert(1)'],
        ]));
        self::assertStringNotContainsString('onmouseover="', $body);
        self::assertStringContainsString('&quot;', $body);
    }

    public function testCsvEscapesQuotes(): void
    {
        $response = new Response('csv');
        $body = $this->capture(fn () => $response->send([
            ['name' => 'a"b', 'url' => 'u', 'hash' => 'h', 'size' => 1, 'expires_at' => 2],
        ]));
        self::assertStringContainsString('"a""b"', $body);
        self::assertStringContainsString('"expires_at"', $body);
    }

    public function testGyazoMapsToText(): void
    {
        $response = new Response('gyazo');
        self::assertSame('text', $response->type);
        $body = $this->capture(fn () => $response->send([['url' => 'https://uguu.test/files/a']]));
        self::assertSame("https://uguu.test/files/a\n", $body);
    }
}

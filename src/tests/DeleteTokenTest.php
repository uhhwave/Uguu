<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use Pomf\Uguu\Classes\DeleteToken;

final class DeleteTokenTest extends TestCase
{
    public function testIssueLookupAndRevoke(): void
    {
        $this->insertFile('abc.txt', time(), 'content');
        $tokens = new DeleteToken($this->db);
        $token = $tokens->issue('abc.txt');
        self::assertSame('abc.txt', $tokens->filenameFor($token));
        self::assertSame([0], $tokens->activeIndexes([$token], $this->filesRoot));
        $tokens->revoke($token);
        self::assertNull($tokens->filenameFor($token));
        self::assertSame([], $tokens->activeIndexes([$token], $this->filesRoot));
    }

    public function testRevokeAllForRemovesEveryTokenOfAFile(): void
    {
        $tokens = new DeleteToken($this->db);
        $first = $tokens->issue('abc.txt');
        $second = $tokens->issue('abc.txt');
        $tokens->revokeAllFor('abc.txt');
        self::assertNull($tokens->filenameFor($first));
        self::assertNull($tokens->filenameFor($second));
    }

    public function testInvalidTokensAndFilenamesAreRejected(): void
    {
        $tokens = new DeleteToken($this->db);
        self::assertNull($tokens->filenameFor('short'));
        self::assertNull($tokens->filenameFor(str_repeat('a', 64)));
        $this->expectException(\InvalidArgumentException::class);
        $tokens->issue('../secret.txt');
    }

    public function testActiveIndexesReturnsOnlyLiveFiles(): void
    {
        $this->insertFile('live.txt', time());
        $tokens = new DeleteToken($this->db);
        $a = $tokens->issue('live.txt');
        $b = $tokens->issue('gone.txt');
        self::assertSame([0], $tokens->activeIndexes([$a, $b], $this->filesRoot));
    }
}

<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use Pomf\Uguu\Classes\ChunkUpload;
use Pomf\Uguu\Classes\HttpException;

final class ChunkUploadTest extends TestCase
{
    private function part(string $id, int $index, int $total, string $payload, ?callable $mover = null): array
    {
        $file = $this->tmpDir . '/tmp/part-' . bin2hex(random_bytes(4));
        file_put_contents($file, $payload);
        $chunk = new ChunkUpload($this->config, '198.51.100.7');
        return $chunk->handle(
            ['uguu_chunk' => json_encode([
                'id' => $id, 'index' => $index, 'total' => $total,
                'name' => 'big.bin', 'type' => 'application/octet-stream', 'size' => 9,
            ])],
            ['error' => UPLOAD_ERR_OK, 'size' => strlen($payload), 'tmp_name' => $file],
            $mover ?? static fn (string $src, string $dst): bool => rename($src, $dst)
        );
    }

    public function testAssemblesResumesAndReplaysFinalResult(): void
    {
        $id = bin2hex(random_bytes(12));
        $first = $this->part($id, 0, 3, 'abc');
        self::assertSame(['received' => 1, 'total' => 3], $first['chunk']);
        // Idempotent retry of chunk 0.
        self::assertSame(['received' => 1, 'total' => 3], $this->part($id, 0, 3, 'abc')['chunk']);
        // Out-of-order chunk 2 works too; 2 of 3 parts are now present.
        self::assertSame(['received' => 2, 'total' => 3], $this->part($id, 2, 3, 'ghi')['chunk']);
        $final = $this->part($id, 1, 3, 'def');
        self::assertArrayHasKey('file', $final);
        self::assertSame('abcdefghi', file_get_contents($final['file']['tmp_name']));
        self::assertSame(9, $final['file']['size']);
        self::assertSame('big.bin', $final['file']['name']);

        $chunk = new ChunkUpload($this->config, '198.51.100.7');
        $chunk->rememberResult($final['file']['dir'], ['success' => true, 'files' => [['url' => 'x']]]);
        self::assertSame(
            ['result' => ['success' => true, 'files' => [['url' => 'x']]]],
            $this->part($id, 1, 3, 'def')
        );
    }

    public function testDifferentOwnerIsRejected(): void
    {
        $id = bin2hex(random_bytes(12));
        $this->part($id, 0, 2, 'abc');
        $this->expectException(HttpException::class);
        try {
            (new ChunkUpload($this->config, '203.0.113.1'))->handle(
                ['uguu_chunk' => json_encode([
                    'id' => $id, 'index' => 1, 'total' => 2, 'name' => 'big.bin',
                    'type' => 'application/octet-stream', 'size' => 9,
                ])],
                ['error' => UPLOAD_ERR_OK, 'size' => 6, 'tmp_name' => __FILE__],
                static fn (string $src, string $dst): bool => copy($src, $dst)
            );
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
            throw $e;
        }
    }

    public function testMetadataChangeIsRejected(): void
    {
        $id = bin2hex(random_bytes(12));
        $this->part($id, 0, 2, 'abc');
        $file = $this->tmpDir . '/tmp/part2';
        file_put_contents($file, 'defghi');
        $this->expectException(HttpException::class);
        try {
            (new ChunkUpload($this->config, '198.51.100.7'))->handle(
                ['uguu_chunk' => json_encode([
                    'id' => $id, 'index' => 1, 'total' => 2, 'name' => 'big.bin',
                    'type' => 'application/octet-stream', 'size' => 999,
                ])],
                ['error' => UPLOAD_ERR_OK, 'size' => 6, 'tmp_name' => $file],
                static fn (string $src, string $dst): bool => rename($src, $dst)
            );
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
            throw $e;
        }
    }

    public function testConcurrentChunkSessionsAreCappedPerClient(): void
    {
        $part = $this->tmpDir . '/tmp/part-cap';
        file_put_contents($part, 'abc');
        $mover = static fn (string $src, string $dst): bool => copy($src, $dst);
        for ($i = 0; $i < 5; $i++) {
            $id = str_repeat('a', 16) . str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            $result = (new ChunkUpload($this->config, '198.51.100.7'))->handle(
                ['uguu_chunk' => json_encode([
                    'id' => $id, 'index' => 0, 'total' => 2, 'name' => 'cap.bin',
                    'type' => 'application/octet-stream', 'size' => 9,
                ])],
                ['error' => UPLOAD_ERR_OK, 'size' => 3, 'tmp_name' => $part],
                $mover
            );
            self::assertSame(['received' => 1, 'total' => 2], $result['chunk']);
        }
        $this->expectException(HttpException::class);
        try {
            (new ChunkUpload($this->config, '198.51.100.7'))->handle(
                ['uguu_chunk' => json_encode([
                    'id' => str_repeat('a', 16) . '00000005', 'index' => 0, 'total' => 2,
                    'name' => 'cap.bin', 'type' => 'application/octet-stream', 'size' => 9,
                ])],
                ['error' => UPLOAD_ERR_OK, 'size' => 3, 'tmp_name' => $part],
                $mover
            );
        } catch (HttpException $e) {
            self::assertSame(429, $e->status);
            throw $e;
        }
    }

    public function testGcRemovesStaleDirectoriesOnly(): void
    {
        $root = $this->filesRoot . '.chunks';
        mkdir($root . '/stale', 0750, true);
        mkdir($root . '/fresh', 0750, true);
        file_put_contents($root . '/stale/0.part', 'x');
        file_put_contents($root . '/fresh/0.part', 'x');
        touch($root . '/stale', time() - 90000);
        touch($root . '/fresh', time());

        $removed = (new ChunkUpload($this->config, '198.51.100.7'))->gc();
        self::assertGreaterThanOrEqual(1, $removed);
        self::assertDirectoryDoesNotExist($root . '/stale');
        self::assertDirectoryExists($root . '/fresh');
    }
}

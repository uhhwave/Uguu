<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Connector;
use Pomf\Uguu\Classes\DeleteToken;
use Pomf\Uguu\Classes\HttpException;
use Pomf\Uguu\Classes\Response;
use Pomf\Uguu\Classes\Upload;

final class UploadTest extends TestCase
{
    private function upload(array $files, ?array $config = null): array
    {
        $config ??= $this->config;
        $connector = new Connector($config, new Response('json'), $this->db);
        $upload = new Upload('json', $connector);
        $info = $upload->reFiles($files);
        foreach ($info as $item) {
            $upload->FILE_INFO = $item;
            $upload->validate();
        }
        $upload->fingerPrint(count($info), (int) array_sum(array_column($info, 'SIZE')));
        $upload->checkRateLimit();
        $out = [];
        foreach ($info as $item) {
            $upload->FILE_INFO = $item;
            $out[] = $upload->uploadFile();
        }
        return $out;
    }

    public function testHappyPathStoresFileAndReturnsServerExpiry(): void
    {
        $files = $this->makeUpload('hello uguu', 'note.txt');
        $result = $this->upload($files);
        self::assertCount(1, $result);
        $entry = $result[0];
        self::assertMatchesRegularExpression('/^[A-Za-z]{10}\.txt$/', $entry['filename']);
        self::assertSame(10, $entry['size']);
        self::assertSame(hash('xxh3', 'hello uguu'), $entry['hash']);
        self::assertFalse($entry['dupe']);
        self::assertSame(time() + 14 * 86400, $entry['expires_at'], '', 5);
        self::assertFileExists($this->filesRoot . $entry['filename']);
        self::assertSame('hello uguu', file_get_contents($this->filesRoot . $entry['filename']));

        $row = $this->db->DB->query('SELECT * FROM files LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame($entry['filename'], $row['filename']);
        self::assertNull($row['ip']);
        self::assertSame($entry['expires_at'], (int) $row['expires_at']);

        $token = (new DeleteToken($this->db))->issue($entry['filename']);
        self::assertSame($entry['filename'], (new DeleteToken($this->db))->filenameFor($token));
        $stored = $this->db->DB->query('SELECT token FROM uguu_deletes')->fetchColumn();
        self::assertSame(hash('sha256', $token), $stored);
        self::assertNotSame($token, $stored);
    }

    public function testCustomTtlIsStoredAndReturned(): void
    {
        $config = $this->config;
        $config['_upload_expire_ttl'] = 3600;
        $result = $this->upload($this->makeUpload('short lived', 'short.txt'), $config);
        $entry = $result[0];
        self::assertSame(time() + 3600, $entry['expires_at'], '', 5);
        $stmt = $this->db->DB->prepare('SELECT expires_at FROM files WHERE filename = :f');
        $stmt->execute([':f' => $entry['filename']]);
        self::assertSame($entry['expires_at'], (int) $stmt->fetchColumn());
    }

    public function testBlacklistedExtensionIsRejectedWithoutConsumingQuota(): void
    {
        $files = $this->makeUpload('<?php echo 1;', 'evil.php');
        try {
            $this->upload($files);
            self::fail('Expected 415');
        } catch (HttpException $e) {
            self::assertSame(415, $e->status);
        }
        self::assertSame(0, (int) $this->db->DB->query('SELECT COUNT(*) FROM ratelimit')->fetchColumn());
        self::assertSame(0, (int) $this->db->DB->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    public function testRateLimitAppliesToUploadFlow(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->upload($this->makeUpload('file ' . $i, 'f' . $i . '.txt'));
        }
        $this->expectException(HttpException::class);
        try {
            $this->upload($this->makeUpload('sixth', 'six.txt'));
        } catch (HttpException $e) {
            self::assertSame(429, $e->status);
            throw $e;
        }
    }

    public function testGenerateNameRetriesOnCollisionWithoutMutatingConfig(): void
    {
        $connector = new Connector($this->config, new Response('json'), $this->db);
        $upload = new Upload('json', $connector);
        $this->insertFile('abcdefghij.txt', time());
        $name = $upload->generateName('txt');
        self::assertNotSame('abcdefghij.txt', $name);
        self::assertSame(15, $connector->CONFIG['FILES_RETRIES']);
    }

    public function testDangerousMimeIsRejectedEvenWithoutExtensionFilter(): void
    {
        $config = $this->config;
        $config['FILTER_MODE'] = false;
        $config['FILTER_EXTENSIONS'] = ['php'];
        $connector = new Connector($config, new Response('json'), $this->db);
        $upload = new Upload('json', $connector);
        $info = $upload->reFiles($this->makeUpload('<?php echo 1;', 'harmless.txt'));
        $upload->FILE_INFO = $info[0];
        self::assertSame('text/x-php', $info[0]['MIME']);
        $this->expectException(HttpException::class);
        try {
            $upload->validate();
        } catch (HttpException $e) {
            self::assertSame(415, $e->status);
            throw $e;
        }
    }

    public function testDottedExtensionIsRejected(): void
    {
        $connector = new Connector($this->config, new Response('json'), $this->db);
        $upload = new Upload('json', $connector);
        self::assertFalse($upload->fileExtension('foo..'));
        self::assertFalse($upload->fileExtension('foo.'));
        self::assertSame('txt', $upload->fileExtension('foo.txt'));
    }

    public function testInvalidStoragePathThrows500(): void
    {
        $config = $this->config;
        $config['FILES_ROOT'] = $this->tmpDir . '/missing-root/';
        $connector = new Connector($config, new Response('json'), $this->db);
        $upload = new Upload('json', $connector);
        $info = $upload->reFiles($this->makeUpload('data', 'a.txt'));
        $upload->fingerPrint(1, 4);
        $upload->FILE_INFO = $info[0];
        $this->expectException(HttpException::class);
        try {
            $upload->uploadFile();
        } catch (HttpException $e) {
            self::assertSame(500, $e->status);
            throw $e;
        }
    }
}

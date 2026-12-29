<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

use PDO;

/**
 * Bearer delete tokens. Only the SHA-256 of a 256-bit random token is stored.
 */
final class DeleteToken
{
    public function __construct(private readonly Database $db)
    {
    }

    public static function validFilename(string $filename): bool
    {
        return $filename !== '' && strlen($filename) <= 255 && $filename[0] !== '.' &&
            basename($filename) === $filename &&
            !str_contains($filename, '/') && !str_contains($filename, '\\') &&
            !str_contains($filename, '..') &&
            preg_match('/[\x00-\x1F\x7F]/', $filename) !== 1;
    }

    public static function validToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
    }

    public function issue(string $filename): string
    {
        if (!self::validFilename($filename)) {
            throw new \InvalidArgumentException('Invalid filename.');
        }
        $token = bin2hex(random_bytes(32));
        $stmt = $this->db->DB->prepare(
            'INSERT INTO uguu_deletes (token, filename, created) VALUES (:t, :f, :c)'
        );
        $stmt->execute([
            ':t' => self::digest($token),
            ':f' => $filename,
            ':c' => time(),
        ]);
        return $token;
    }

    public function filenameFor(string $token): ?string
    {
        if (!self::validToken($token)) {
            return null;
        }
        $stmt = $this->db->DB->prepare('SELECT filename FROM uguu_deletes WHERE token = :t LIMIT 1');
        $stmt->execute([':t' => self::digest($token)]);
        $value = $stmt->fetchColumn();
        return is_string($value) && self::validFilename($value) ? $value : null;
    }

    /**
     * @param list<string> $tokens
     * @return list<int> indexes of tokens whose file still exists
     */
    public function activeIndexes(array $tokens, string $filesRoot): array
    {
        $active = [];
        $stmt = $this->db->DB->prepare(
            'SELECT d.filename FROM uguu_deletes d ' .
            'INNER JOIN files f ON f.filename = d.filename WHERE d.token = :t LIMIT 1'
        );
        foreach ($tokens as $index => $token) {
            if (!is_string($token) || !self::validToken($token)) {
                continue;
            }
            $stmt->execute([':t' => self::digest($token)]);
            $filename = $stmt->fetchColumn();
            if (!is_string($filename) || !self::validFilename($filename)) {
                continue;
            }
            $path = $filesRoot . $filename;
            clearstatcache(true, $path);
            if (is_file($path)) {
                $active[] = $index;
            }
        }
        return $active;
    }

    public function revoke(string $token): void
    {
        $stmt = $this->db->DB->prepare('DELETE FROM uguu_deletes WHERE token = :t');
        $stmt->execute([':t' => self::digest($token)]);
    }

    public function revokeAllFor(string $filename): void
    {
        $stmt = $this->db->DB->prepare('DELETE FROM uguu_deletes WHERE filename = :f');
        $stmt->execute([':f' => $filename]);
    }

    public static function digest(string $token): string
    {
        return hash('sha256', $token);
    }
}

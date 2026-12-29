<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

class Response
{
    public string $type;

    public function __construct(string $responseType)
    {
        SecurityHeaders::apply('api');
        switch ($responseType) {
            case 'csv':
                header('Content-Type: text/csv; charset=UTF-8');
                $this->type = 'csv';
                break;
            case 'html':
                header('Content-Type: text/html; charset=UTF-8');
                $this->type = 'html';
                break;
            case 'gyazo':
                header('Content-Type: text/plain; charset=UTF-8');
                $this->type = 'text';
                break;
            case 'benchmark':
                $this->type = 'benchmark';
                break;
            case 'text':
            case 'json':
            default:
                header('Content-Type: ' . ($responseType === 'text' ? 'text/plain' : 'application/json') . '; charset=UTF-8');
                $this->type = $responseType === 'text' ? 'text' : 'json';
                break;
        }
    }

    public function error(int $code, string $desc): never
    {
        http_response_code($code);
        echo match ($this->type) {
            'csv' => self::csvError($desc),
            'html' => self::htmlError($code, $desc),
            'text' => self::textError($code, $desc),
            default => self::jsonError($code, $desc),
        };
        exit(1);
    }

    private static function csvValue(string $value): string
    {
        return '"' . str_replace('"', '""', $value) . '"';
    }

    private static function csvError(string $description): string
    {
        return '"error"' . "\r\n" . self::csvValue($description) . "\r\n";
    }

    private static function htmlError(int $code, string $description): string
    {
        return '<p>ERROR: (' . $code . ') ' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    private static function jsonError(int $code, string $description): string
    {
        return (string) json_encode([
            'success' => false,
            'errorcode' => $code,
            'description' => $description,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private static function textError(int $code, string $description): string
    {
        return 'ERROR: (' . $code . ') ' . $description;
    }

    public function send(array $files): void
    {
        http_response_code(200);
        if ($this->type === 'benchmark') {
            return;
        }
        echo match ($this->type) {
            'csv' => self::csvSuccess($files),
            'html' => self::htmlSuccess($files),
            'text' => self::textSuccess($files),
            default => self::jsonSuccess($files),
        };
    }

    private static function csvSuccess(array $files): string
    {
        $result = '"name","url","hash","size","expires_at"' . "\r\n";
        foreach ($files as $file) {
            $result .= implode(',', [
                self::csvValue((string) ($file['name'] ?? '')),
                self::csvValue((string) ($file['url'] ?? '')),
                self::csvValue((string) ($file['hash'] ?? '')),
                self::csvValue((string) ($file['size'] ?? '')),
                self::csvValue((string) ($file['expires_at'] ?? '')),
            ]) . "\r\n";
        }
        return $result;
    }

    private static function htmlSuccess(array $files): string
    {
        $result = '';
        foreach ($files as $file) {
            $url = htmlspecialchars((string) ($file['url'] ?? ''), ENT_QUOTES, 'UTF-8');
            $result .= '<a href="' . $url . '">' . $url . '</a><br>';
        }
        return $result;
    }

    private static function jsonSuccess(array $files): string
    {
        return (string) json_encode([
            'success' => true,
            'files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private static function textSuccess(array $files): string
    {
        $result = '';
        foreach ($files as $file) {
            $result .= (string) ($file['url'] ?? '') . "\n";
        }
        return $result;
    }
}

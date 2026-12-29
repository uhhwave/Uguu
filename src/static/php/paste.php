<?php

declare(strict_types=1);

/*
 * Plain-text paste viewer.
 *
 * Reads an uploaded text file from Uguu's storage and renders it with a
 * display-only syntax highlighter. Never executes or renders file contents as
 * HTML; all user-controlled values are escaped and CSP is strict.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\SecurityHeaders;

const UGUU_PASTE_MAX_BYTES = 1048576;

function pasteEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pasteHeaders(int $status): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    SecurityHeaders::apply('strict');
}

function pasteError(int $status, string $message, ?string $rawUrl = null, string $filename = ''): never
{
    pasteHeaders($status);
    $rawLink = '';
    if ($rawUrl !== null) {
        $rawLink = '<p><a class="paste-viewer-download" href="' . pasteEscape($rawUrl) .
            '" download="' . pasteEscape($filename) . '">raw / download</a></p>';
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">' .
        '<meta name="viewport" content="width=device-width, initial-scale=1">' .
        '<meta name="robots" content="noindex,nofollow,noarchive">' .
        '<meta name="color-scheme" content="light dark"><meta name="theme-color" content="#e7e5dd">' .
        '<title>paste unavailable ~ uguu</title>' .
        '<link rel="stylesheet" href="/fonts.css">' .
        '<link rel="stylesheet" href="/uguu.min.css">' .
        '<script src="/theme.min.js" defer></script></head>' .
        '<body><main class="paste-viewer"><header class="paste-viewer-heading">' .
        '<a class="paste-viewer-brand" href="/">uguu~</a>' .
        '<button id="paste-theme-toggle" class="theme-toggle paste-viewer-theme-toggle" type="button" ' .
        'aria-label="Toggle color theme" aria-pressed="false">dark mode</button></header>' .
        '<section class="paste-viewer-card paste-viewer-error"><h1>paste unavailable</h1><p>' .
        pasteEscape($message) . '</p>' . $rawLink . '<a href="/">make a new paste</a></section></main></body></html>';
    exit;
}

$rawFilename = $_GET['f'] ?? null;
if (!is_string($rawFilename) || $rawFilename === '') {
    pasteError(400, 'this paste link is missing its file name');
}

$filename = rawurldecode($rawFilename);
if (
    strlen($filename) > 255 || $filename === '' || $filename[0] === '.' ||
    basename($filename) !== $filename || str_contains($filename, '..') ||
    str_contains($filename, '/') || str_contains($filename, '\\') ||
    preg_match('/[\x00-\x1F\x7F]/', $filename) === 1
) {
    pasteError(404, 'this paste has expired or does not exist');
}

try {
    $config = Config::load();
    $db = (new Database($config))->DB;
} catch (Throwable $e) {
    pasteError(503, 'The paste service is temporarily unavailable');
}

$stmt = $db->prepare('SELECT filename, date, expires_at FROM files WHERE filename = :filename LIMIT 1');
$stmt->execute([':filename' => $filename]);
$fileRow = $stmt->fetch(\PDO::FETCH_ASSOC);
$originalName = null;
try {
    $metaStmt = $db->prepare('SELECT original_name FROM uguu_admin_uploads WHERE filename = :filename LIMIT 1');
    $metaStmt->execute([':filename' => $filename]);
    $value = $metaStmt->fetchColumn();
    $originalName = is_string($value) ? $value : null;
} catch (Throwable) {
    // Metadata table is optional on legacy installs.
}

if (!is_array($fileRow) || ($fileRow['filename'] ?? null) !== $filename) {
    pasteError(404, 'this paste has expired or does not exist');
}

$expiresAt = Config::effectiveExpiry($fileRow, $config);
if ($expiresAt === 0 || time() >= $expiresAt) {
    pasteError(404, 'this paste has expired or does not exist');
}
$expiryLabel = gmdate('M j, Y H:i', $expiresAt) . ' UTC';
$title = is_string($originalName) ? pathinfo($originalName, PATHINFO_FILENAME) : '';
$title = trim(preg_replace('/\s+/', ' ', preg_replace('/[\x00-\x1F\x7F]/', ' ', $title) ?? '') ?? '');
$title = mb_substr($title, 0, 100, 'UTF-8');
if ($title === '') {
    $title = 'untitled paste';
}
$downloadName = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F\x7F]+/', '-', $title) ?? '';
$downloadName = trim($downloadName, ". \t\n\r\0\x0B");
if ($downloadName === '') {
    $downloadName = 'paste';
}
if (preg_match('/\.txt$/i', $downloadName) !== 1) {
    $downloadName .= '.txt';
}
$sourceExtension = is_string($originalName)
    ? strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION))
    : '';
$sourceExtension = preg_match('/\A[a-z0-9]{1,12}\z/', $sourceExtension) === 1 ? $sourceExtension : '';

$path = $config['FILES_ROOT'] . $filename;
if (!is_file($path)) {
    pasteError(404, 'this paste has expired or does not exist');
}
$size = @filesize($path);
if (!is_int($size) || $size > UGUU_PASTE_MAX_BYTES) {
    pasteError(413, 'this file is too large to display as a paste', '/files/' . rawurlencode($filename), $filename);
}
$content = @file_get_contents($path);
if (!is_string($content)) {
    pasteError(500, 'The paste could not be read; please try again later');
}
if (
    strlen($content) > UGUU_PASTE_MAX_BYTES ||
    str_contains($content, "\0") ||
    preg_match('//u', $content) !== 1 ||
    preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', $content) === 1
) {
    pasteError(
        415,
        'this file is not plain UTF-8 text and cannot be shown as a paste',
        '/files/' . rawurlencode($filename),
        $filename
    );
}

pasteHeaders(200);
$languageLabels = [
    'auto' => 'auto detect', 'plain' => 'plain text', 'javascript' => 'JavaScript',
    'typescript' => 'TypeScript', 'python' => 'Python', 'php' => 'PHP', 'bash' => 'Bash',
    'json' => 'JSON', 'css' => 'CSS', 'html' => 'HTML', 'xml' => 'XML', 'c' => 'C',
    'cpp' => 'C++', 'csharp' => 'C#', 'java' => 'Java', 'go' => 'Go', 'rust' => 'Rust',
    'ruby' => 'Ruby', 'sql' => 'SQL', 'yaml' => 'YAML', 'markdown' => 'Markdown',
    'kotlin' => 'Kotlin', 'swift' => 'Swift',
];
$languageOptions = '';
foreach ($languageLabels as $value => $label) {
    $languageOptions .= '<option value="' . pasteEscape($value) . '"' .
        ($value === 'auto' ? ' selected' : '') . '>' . pasteEscape($label) . '</option>';
}

$catboys = is_array($config['CATBOYS'] ?? null) ? $config['CATBOYS'] : [];
$darkCatboys = is_array($config['DARK_CATBOYS'] ?? null) ? $config['DARK_CATBOYS'] : [];
$mascotMarkup = '';
$pairs = [];
foreach ($catboys as $light) {
    if (!is_string($light) || preg_match('/\A[a-zA-Z0-9_-]+\.png\z/', $light) !== 1) {
        continue;
    }
    $dark = is_array($darkCatboys) ? ($darkCatboys[$light] ?? null) : null;
    $hasDark = is_string($dark) && preg_match('/\A[a-zA-Z0-9_-]+\.png\z/', $dark) === 1;
    $pairs[] = [$light, $hasDark ? (string) $dark : $light, !$hasDark];
}
if ($pairs !== []) {
    $mascotList = array_map(static fn (array $pair): array => [
        'light' => '/img/catboys/' . rawurlencode($pair[0]),
        'dark' => '/img/catboys/' . rawurlencode($pair[1]),
        'invertDark' => (bool) $pair[2],
    ], $pairs);
    $first = $mascotList[0];
    $mascotMarkup = '<img id="paste-mascot" class="mascot" src="' . $first['light'] .
        '" data-mascots="' . pasteEscape(json_encode($mascotList, JSON_UNESCAPED_SLASHES) ?: '[]') . '"' .
        ' data-light-src="' . $first['light'] . '" data-dark-src="' . $first['dark'] . '"' .
        ' data-invert-dark="false" alt="" aria-hidden="true" decoding="async">';
}

$escapedTitle = pasteEscape($title);
$rawUrl = '/files/' . rawurlencode($filename);
echo '<!doctype html><html lang="en"><head><meta charset="utf-8">' .
    '<meta name="viewport" content="width=device-width, initial-scale=1">' .
    '<meta name="robots" content="noindex,nofollow,noarchive">' .
    '<meta name="color-scheme" content="light dark"><meta name="theme-color" content="#e7e5dd">' .
    '<title>' . $escapedTitle . ' ~ paste ~ uguu</title>' .
    '<link rel="stylesheet" href="/fonts.css">' .
    '<link rel="stylesheet" href="/uguu.min.css">' .
    '<script src="/theme.min.js" defer></script>' .
    '<script src="/paste-viewer.min.js" defer></script></head>' .
    '<body><main class="paste-viewer"><header class="paste-viewer-heading">' .
    '<a class="paste-viewer-brand" href="/">uguu~</a>' .
    '<div class="paste-viewer-header-actions"><span class="paste-viewer-expiry">expires ' .
    pasteEscape($expiryLabel) . '</span><button id="paste-theme-toggle" class="theme-toggle paste-viewer-theme-toggle" ' .
    'type="button" aria-label="Toggle color theme" aria-pressed="false">dark mode</button></div></header>' .
    '<section class="paste-viewer-card"><div class="paste-viewer-toolbar"><h1>' . $escapedTitle . '</h1>' .
    '<div class="paste-viewer-actions"><label class="paste-viewer-language" for="paste-language-select">' .
    '<span>syntax</span><select id="paste-language-select" title="Saved on this device; choose auto detect to reset">' .
    $languageOptions . '</select></label>' .
    '<button id="paste-copy" class="paste-viewer-copy" type="button">copy</button>' .
    '<a class="paste-viewer-download" href="' . pasteEscape($rawUrl) . '" download="' .
    pasteEscape($downloadName) . '">raw / download</a></div></div>' .
    '<pre class="paste-viewer-code" tabindex="0"><code id="paste-viewer-code" data-language="auto"' .
    ' data-extension="' . pasteEscape($sourceExtension) . '">' . pasteEscape($content) .
    '</code></pre><footer class="paste-viewer-footer">' .
    '<div class="paste-viewer-footer-copy"><span>text only ~ syntax colors are display-only ~ expires automatically</span>' .
    '<a href="/">make a new paste</a></div>' . $mascotMarkup .
    '</footer></section></main></body></html>';

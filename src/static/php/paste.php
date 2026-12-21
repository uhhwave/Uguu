<?php

require_once __DIR__ . '/../vendor/autoload.php';

const UGUU_PASTE_MAX_BYTES = 1048576;

function uguuPasteEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function uguuPasteThemeScript(string $nonce): string
{
    $script = <<<'JS'
(() => {
    const root = document.documentElement;
    const media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    root.classList.add('js');
    let selectedTheme = null;
    try {
        const savedTheme = window.localStorage.getItem('uguu-theme');
        if (savedTheme === 'light' || savedTheme === 'dark') {
            selectedTheme = savedTheme;
        }
    } catch (error) {
    }

    const applyTheme = (theme) => {
        root.dataset.theme = theme;
        const themeColor = document.querySelector('meta[name="theme-color"]');
        if (themeColor) {
            themeColor.content = theme === 'dark' ? '#1b1d22' : '#e7e5dd';
        }
        const toggle = document.getElementById('paste-theme-toggle');
        if (toggle) {
            toggle.textContent = theme === 'dark' ? 'light mode' : 'dark mode';
            toggle.setAttribute('aria-pressed', String(theme === 'dark'));
        }
        const mascot = document.getElementById('paste-mascot');
        if (mascot) {
            const darkSource = mascot.dataset.darkSrc;
            mascot.src = theme === 'dark' && darkSource ? darkSource : mascot.dataset.lightSrc;
            mascot.classList.toggle(
                'mascot-inverted',
                theme === 'dark' && mascot.dataset.invertDark === 'true'
            );
        }
    };

    const followSystemTheme = () => {
        if (selectedTheme === null) {
            applyTheme(media && media.matches ? 'dark' : 'light');
        }
    };
    if (media && typeof media.addEventListener === 'function') {
        media.addEventListener('change', followSystemTheme);
    } else if (media && typeof media.addListener === 'function') {
        media.addListener(followSystemTheme);
    }
    applyTheme(selectedTheme || (media && media.matches ? 'dark' : 'light'));

    const setupThemeToggle = () => {
        const toggle = document.getElementById('paste-theme-toggle');
        if (!toggle) {
            return;
        }
        applyTheme(root.dataset.theme || 'light');
        toggle.addEventListener('click', () => {
            selectedTheme = root.dataset.theme === 'dark' ? 'light' : 'dark';
            applyTheme(selectedTheme);
            try {
                window.localStorage.setItem('uguu-theme', selectedTheme);
            } catch (error) {
            }
        });
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupThemeToggle, {once: true});
    } else {
        setupThemeToggle();
    }
})();
JS;

    return '<script nonce="' . uguuPasteEscape($nonce) . '">' . $script . '</script>';
}

function uguuPasteHeaders(int $status): string
{
    $nonce = base64_encode(random_bytes(18));
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header(
        "Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-{$nonce}'; style-src 'self'; " .
        "img-src 'self' data:; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"
    );
    return $nonce;
}

function uguuPasteError(int $status, string $message, ?string $rawUrl = null, string $filename = ''): void
{
    $nonce = uguuPasteHeaders($status);
    $rawLink = '';
    if ($rawUrl !== null) {
        $rawLink = '<p><a class="paste-viewer-download" href="' . uguuPasteEscape($rawUrl) .
            '" download="' . uguuPasteEscape($filename) . '">raw / download</a></p>';
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">' .
        '<meta name="viewport" content="width=device-width, initial-scale=1">' .
        '<meta name="robots" content="noindex,nofollow,noarchive">' .
        '<meta name="color-scheme" content="light dark"><meta name="theme-color" content="#e7e5dd">' .
        '<title>paste unavailable ~ uguu</title>' .
        '<link rel="stylesheet" href="/fonts.css?v=__BUILD_ID__">' .
        '<link rel="stylesheet" href="/uguu.min.css?v=__BUILD_ID__">' .
        uguuPasteThemeScript($nonce) . '</head>' .
        '<body><main class="paste-viewer"><header class="paste-viewer-heading">' .
        '<a class="paste-viewer-brand" href="/">uguu~</a>' .
        '<button id="paste-theme-toggle" class="theme-toggle paste-viewer-theme-toggle" type="button" ' .
        'aria-label="Toggle color theme" aria-pressed="false">dark mode</button></header>' .
        '<section class="paste-viewer-card paste-viewer-error"><h1>paste unavailable</h1><p>' .
        uguuPasteEscape($message) . '</p>' . $rawLink . '<a href="/">make a new paste</a></section></main></body></html>';
    exit;
}

$rawFilename = $_GET['f'] ?? null;
if (!is_string($rawFilename) || $rawFilename === '') {
    uguuPasteError(400, 'this paste link is missing its file name');
}

$filename = rawurldecode($rawFilename);
if (
    strlen($filename) > 255 || $filename === '' || $filename[0] === '.' ||
    basename($filename) !== $filename || str_contains($filename, '..') ||
    str_contains($filename, '/') || str_contains($filename, '\\') ||
    preg_match('/[\x00-\x1F\x7F]/', $filename) === 1
) {
    uguuPasteError(404, 'this paste has expired or does not exist');
}

$rawConfig = @file_get_contents(__DIR__ . '/../config.json');
$config = json_decode((string) $rawConfig, true);
if (!is_array($config)) {
    uguuPasteError(503, 'The paste service is temporarily unavailable');
}
date_default_timezone_set('UTC');

$dbPath = (string) ($config['DB_PATH'] ?? '/var/www/db/uguu.sq3');
if ($dbPath === '' || !is_file($dbPath)) {
    uguuPasteError(503, 'The paste service is temporarily unavailable');
}

try {
    $db = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $db->exec('PRAGMA query_only = ON');
    $stmt = $db->prepare('SELECT filename, date FROM files WHERE filename = :filename LIMIT 1');
    $stmt->execute([':filename' => $filename]);
    $fileRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $originalName = null;
    $metaTable = $db->query(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'uguu_admin_uploads'"
    );
    if ($metaTable->fetchColumn() !== false) {
        $columns = $db->query('PRAGMA table_info(uguu_admin_uploads)')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($columns as $column) {
            if (($column['name'] ?? null) === 'original_name') {
                $metaStmt = $db->prepare(
                    'SELECT original_name FROM uguu_admin_uploads WHERE filename = :filename LIMIT 1'
                );
                $metaStmt->execute([':filename' => $filename]);
                $originalName = $metaStmt->fetchColumn();
                break;
            }
        }
    }
} catch (Throwable $e) {
    error_clear_last();
    uguuPasteError(503, 'The paste service is temporarily unavailable');
}

if (!is_array($fileRow) || !isset($fileRow['filename']) || $fileRow['filename'] !== $filename) {
    uguuPasteError(404, 'this paste has expired or does not exist');
}

$dateValue = $fileRow['date'] ?? null;
if (is_numeric($dateValue)) {
    $uploadedAt = (int) $dateValue;
    if ($uploadedAt > 100000000000) {
        $uploadedAt = (int) floor($uploadedAt / 1000);
    }
} else {
    $uploadedAt = strtotime((string) $dateValue);
}
$expiryAmount = max(1, (int) ($config['expireTime'] ?? 14));
$expiryUnit = strtoupper((string) ($config['expireTimeUnit'] ?? 'DAYS'));
$expiryMultipliers = [
    'SECONDS' => 1,
    'MINUTES' => 60,
    'HOURS' => 3600,
    'DAYS' => 86400,
    'WEEKS' => 604800,
    'MONTHS' => 2592000,
    'YEARS' => 31536000,
];
$expiresAt = $uploadedAt === false
    ? 0
    : $uploadedAt + $expiryAmount * ($expiryMultipliers[$expiryUnit] ?? 86400);
if ($expiresAt === 0 || time() >= $expiresAt) {
    uguuPasteError(404, 'this paste has expired or does not exist');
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
$language = 'auto';
$sourceExtension = is_string($originalName)
    ? strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION))
    : '';
$sourceExtension = preg_match('/\A[a-z0-9]{1,12}\z/', $sourceExtension) === 1 ? $sourceExtension : '';

$filesRoot = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/';
$path = $filesRoot . $filename;
if (!is_file($path)) {
    uguuPasteError(404, 'this paste has expired or does not exist');
}

$size = @filesize($path);
if (!is_int($size) || $size > UGUU_PASTE_MAX_BYTES) {
    uguuPasteError(
        413,
        'this file is too large to display as a paste',
        '/files/' . rawurlencode($filename),
        $filename
    );
}

$content = @file_get_contents($path);
if (!is_string($content)) {
    error_clear_last();
    uguuPasteError(500, 'The paste could not be read;; please try again later');
}
if (
    // Keep binary and control data out of the text-only viewer.
    strlen($content) > UGUU_PASTE_MAX_BYTES ||
    str_contains($content, "\0") ||
    preg_match('//u', $content) !== 1 ||
    preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', $content) === 1
) {
    uguuPasteError(
        415,
        'this file is not plain UTF-8 text and cannot be shown as a paste',
        '/files/' . rawurlencode($filename),
        $filename
    );
}

$themeNonce = uguuPasteHeaders(200);
$escapedTitle = uguuPasteEscape($title);
$escapedDownloadName = uguuPasteEscape($downloadName);
$escapedLanguage = uguuPasteEscape($language);
$rawUrl = '/files/' . rawurlencode($filename);
$languageLabels = [
    'auto' => 'auto detect',
    'plain' => 'plain text',
    'javascript' => 'JavaScript',
    'typescript' => 'TypeScript',
    'python' => 'Python',
    'php' => 'PHP',
    'bash' => 'Bash',
    'json' => 'JSON',
    'css' => 'CSS',
    'html' => 'HTML',
    'xml' => 'XML',
    'c' => 'C',
    'cpp' => 'C++',
    'csharp' => 'C#',
    'java' => 'Java',
    'go' => 'Go',
    'rust' => 'Rust',
    'ruby' => 'Ruby',
    'sql' => 'SQL',
    'yaml' => 'YAML',
    'markdown' => 'Markdown',
    'kotlin' => 'Kotlin',
    'swift' => 'Swift',
];
$languageOptions = '';
foreach ($languageLabels as $languageValue => $languageLabel) {
    $selected = $languageValue === 'auto' ? ' selected' : '';
    $languageOptions .= '<option value="' . uguuPasteEscape($languageValue) . '"' .
        $selected . '>' . uguuPasteEscape($languageLabel) . '</option>';
}
$catboys = $config['CATBOYS'] ?? [];
$darkCatboys = $config['DARK_CATBOYS'] ?? [];
$mascotMarkup = '';
if (is_array($catboys)) {
    $availableCatboys = [];
    foreach ($catboys as $lightMascot) {
        if (
            !is_string($lightMascot) ||
            preg_match('/\A[a-zA-Z0-9_-]+\.png\z/', $lightMascot) !== 1
        ) {
            continue;
        }
        $darkMascot = is_array($darkCatboys) ? ($darkCatboys[$lightMascot] ?? null) : null;
        if (
            is_string($darkMascot) &&
            preg_match('/\A[a-zA-Z0-9_-]+\.png\z/', $darkMascot) === 1
        ) {
            $availableCatboys[] = [$lightMascot, $darkMascot];
        }
    }
    if ($availableCatboys !== []) {
        [$lightMascot, $darkMascot] = $availableCatboys[random_int(0, count($availableCatboys) - 1)];
        $mascotUrl = '/img/catboys/' . rawurlencode($lightMascot);
        $mascotMarkup = '<img id="paste-mascot" class="mascot" src="' . $mascotUrl .
            '" data-light-src="' . $mascotUrl . '"' .
            ' data-dark-src="/img/catboys/' . rawurlencode($darkMascot) . '"' .
            ' data-invert-dark="false"' .
            ' alt="" aria-hidden="true" decoding="async">';
    }
}
// Escape the title and snippet before placing user-controlled data in HTML.
echo '<!doctype html><html lang="en"><head><meta charset="utf-8">' .
    '<meta name="viewport" content="width=device-width, initial-scale=1">' .
    '<meta name="robots" content="noindex,nofollow,noarchive">' .
    '<meta name="color-scheme" content="light dark"><meta name="theme-color" content="#e7e5dd">' .
    '<title>' . $escapedTitle . ' ~ paste ~ uguu</title>' .
    '<link rel="stylesheet" href="/fonts.css?v=__BUILD_ID__">' .
    '<link rel="stylesheet" href="/uguu.min.css?v=__BUILD_ID__">' .
    uguuPasteThemeScript($themeNonce) .
    '<script src="/uguu.min.js?v=__BUILD_ID__" defer></script></head>' .
    '<body><main class="paste-viewer"><header class="paste-viewer-heading">' .
    '<a class="paste-viewer-brand" href="/">uguu~</a>' .
    '<div class="paste-viewer-header-actions"><span class="paste-viewer-expiry">expires ' .
    uguuPasteEscape($expiryLabel) . '</span><button id="paste-theme-toggle" class="theme-toggle paste-viewer-theme-toggle" ' .
    'type="button" aria-label="Toggle color theme" aria-pressed="false">dark mode</button></div></header>' .
    '<section class="paste-viewer-card"><div class="paste-viewer-toolbar"><h1>' . $escapedTitle . '</h1>' .
    '<div class="paste-viewer-actions"><label class="paste-viewer-language" for="paste-language-select">' .
    '<span>syntax</span><select id="paste-language-select" title="Saved on this device; choose auto detect to reset">' .
    $languageOptions . '</select></label>' .
    '<button id="paste-copy" class="paste-viewer-copy" type="button">copy</button>' .
    '<a class="paste-viewer-download" href="' . uguuPasteEscape($rawUrl) . '" download="' .
    $escapedDownloadName . '">raw / download</a></div></div>' .
    '<pre class="paste-viewer-code"><code id="paste-viewer-code" data-language="' . $escapedLanguage .
    '" data-extension="' . uguuPasteEscape($sourceExtension) . '">' .
    uguuPasteEscape($content) . '</code></pre><footer class="paste-viewer-footer">' .
    '<div class="paste-viewer-footer-copy"><span>text only ~ syntax colors are display-only ~ expires automatically</span>' .
    '<a href="/">make a new paste</a></div>' . $mascotMarkup .
    '</footer></section></main></body></html>';

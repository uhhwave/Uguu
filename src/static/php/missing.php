<?php

declare(strict_types=1);

function missingFileName(): ?string
{
    $requestUri = (string) ($_SERVER['UGUU_FILE_REQUEST_URI'] ?? $_SERVER['REQUEST_URI'] ?? '');
    $path = parse_url($requestUri, PHP_URL_PATH);
    if (!is_string($path) || !str_starts_with($path, '/files/')) {
        return null;
    }

    $filename = rawurldecode(substr($path, strlen('/files/')));
    if (
        // i hate this cause you can have a filename with a dot in it but not starting with a dot
        // you can have a filename with a slash in it but not starting with a slash
        // you can have a filename with a backslash in it but not starting with a backslash
        // why the fuck would people have slashes in their filenames weirdos
        $filename === '' || $filename[0] === '.' || basename($filename) !== $filename ||
        str_contains($filename, '/') || str_contains($filename, '\\') ||
        str_contains($filename, '..') || preg_match('/[\x00-\x1F\x7F]/', $filename) === 1
    ) {
        return null;
    }

    return $filename;
}

function missingAdminRemovalReason(?string $filename): ?string
{
    if ($filename === null) {
        return null;
    }
    // if this gets fucked up somehow ima be pissed
    // but we don't want to die if the db is gone or something
    $configPath = __DIR__ . '/../config.json';
    $rawConfig = @file_get_contents($configPath);
    if ($rawConfig === false) {
        error_log('Uguu missing-file page could not read config.json.');
        return null;
    }
    $config = json_decode($rawConfig, true);
    if (!is_array($config)) {
        error_log('Uguu missing-file page found invalid config.json.');
        return null;
    }

    $dbPath = (string) ($config['DB_PATH'] ?? '/var/www/db/uguu.sq3');
    if ($dbPath === '' || !is_file($dbPath)) {
        return null;
    }

    try {
        $db = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 2,
        ]);
        $table = $db->query(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'uguu_admin_removals'"
        )->fetchColumn();
        if ($table === false) {
            return null;
        }

        $stmt = $db->prepare('SELECT reason FROM uguu_admin_removals WHERE filename = :f');
        $stmt->execute([':f' => $filename]);
        $reason = $stmt->fetchColumn();
        return is_string($reason) ? $reason : null;
    } catch (PDOException $e) {
        error_log('Uguu missing-file page could not query admin removals: ' . $e->getMessage());
        return null;
    }
}

$filename = missingFileName();
$adminReason = missingAdminRemovalReason($filename);
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; font-src 'self'; base-uri 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>this file is no longer available ~ uguu</title>
    <link rel="stylesheet" href="/fonts.css">
    <style>
        :root{color-scheme:light;--bg:#f7f5ef;--surface:#fffdf8;--text:#22261f;--muted:#68685f;--border:rgba(34,38,31,.14);--pink:#c2557f}
        *{box-sizing:border-box}
        body{min-height:100vh;margin:0;padding:24px;display:grid;place-items:center;background:var(--bg);color:var(--text);font:16px/1.55 "Neue Haas Display","Helvetica Neue",Helvetica,Arial,sans-serif}
        main{width:min(100%,520px);padding:clamp(26px,7vw,48px);border:1px solid var(--border);border-radius:16px;background:var(--surface);text-align:center;box-shadow:0 12px 40px #22261f0b}
        .mark{display:grid;width:64px;height:64px;margin:0 auto 20px;place-items:center;border-radius:50%;background:#faeaf0;color:var(--pink)}
        .mark svg{width:30px;height:30px}
        h1{margin:0;font-size:clamp(25px,6vw,34px);letter-spacing:-.035em}
        p{margin:12px 0;color:var(--muted)}
        .reason{margin:22px 0;padding:14px 16px;border:1px solid var(--border);border-radius:9px;background:#fff;font-size:14px;text-align:left}
        .reason strong{display:block;margin-bottom:4px;color:var(--text)}
        .home{display:inline-flex;margin-top:12px;padding:10px 17px;border-radius:7px;background:var(--pink);color:#fff;font-weight:600;text-decoration:none}
        .home:hover{background:#a23c66}
        :focus-visible{outline:3px solid #e6a3bd;outline-offset:3px}
    </style>
</head>
<body>
<main>
    <div class="mark" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="9"></circle><path d="M9 9l6 6m0-6l-6 6"></path>
        </svg>
    </div>
    <?php if ($adminReason !== null): ?>
        <h1>this file was removed</h1>
        <p>an administrator removed this file from uguu</p>
        <?php if (trim($adminReason) !== ''): ?>
            <div class="reason"><strong>removal reason</strong><?= nl2br($escape($adminReason), false) ?></div>
        <?php endif; ?>
    <?php else: ?>
        <h1>this file is no longer available</h1>
        <p>it may have expired or been removed, files are only kept temporarily so the link may no longer work</p>
    <?php endif; ?>
    <a class="home" href="/">back to uploads</a>
</main>
</body>
</html>

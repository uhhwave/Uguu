<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

/**
 * One place for HTTP security headers across every endpoint.
 */
final class SecurityHeaders
{
    public static function nonce(): string
    {
        return base64_encode(random_bytes(18));
    }

    public static function apply(string $profile = 'api', ?string $nonce = null): void
    {
        if (headers_sent()) {
            return;
        }

        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('X-Permitted-Cross-Domain-Policies: none');

        switch ($profile) {
            case 'app':
                $policy = "default-src 'none'; script-src 'self'; style-src 'self'; " .
                    "img-src 'self' data:; font-src 'self'; connect-src 'self'; " .
                    "form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
                header('Cache-Control: no-cache');
                header('X-Frame-Options: DENY');
                header('Content-Security-Policy: ' . $policy);
                break;

            case 'api':
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('X-Frame-Options: DENY');
                header('X-Robots-Tag: noindex, nofollow, noarchive');
                header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
                break;

            case 'nonce':
                $n = $nonce ?? self::nonce();
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('X-Frame-Options: DENY');
                header('Referrer-Policy: no-referrer');
                header('X-Robots-Tag: noindex, nofollow, noarchive');
                header(
                    "Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-{$n}'; " .
                    "style-src 'self'; img-src 'self' data:; font-src 'self'; " .
                    "connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
                );
                break;

            case 'strict':
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('X-Frame-Options: DENY');
                header('Referrer-Policy: no-referrer');
                header('X-Robots-Tag: noindex, nofollow, noarchive');
                header(
                    "Content-Security-Policy: default-src 'none'; script-src 'self'; " .
                    "style-src 'self'; img-src 'self' data:; font-src 'self'; " .
                    "connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
                );
                break;
        }
    }
}

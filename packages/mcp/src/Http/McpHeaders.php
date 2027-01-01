<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Http;

use Illuminate\Http\Request;

/**
 * HTTP header & body-size helpers for MCP 2026-07-28 Streamable HTTP transport (P5.1).
 */
final class McpHeaders
{
    public const string PROTOCOL_VERSION = '2026-07-28';

    public static function extractBearerToken(Request $request): ?string
    {
        $auth = $request->headers->get('Authorization');
        if (! is_string($auth) || preg_match('/\ABearer\s+(\S+)\z/i', trim($auth), $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /**
     * @param  array<mixed>  $allowedOrigins
     */
    public static function isOriginAllowed(Request $request, array $allowedOrigins): bool
    {
        $origin = $request->headers->get('Origin');
        if ($origin === null || $origin === '') {
            // Native clients may omit Origin.
            return true;
        }
        $normalized = self::normalizeOrigin($origin);
        if ($normalized === null) {
            return false;
        }

        return array_any($allowedOrigins, fn ($allowed): bool => is_string($allowed) && self::normalizeOrigin($allowed) === $normalized);
    }

    public static function normalizeOrigin(string $origin): ?string
    {
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):\/\/(\[[^\]]+\]|[^:\/?#]+)(?::(\d+))?(?:\/)?$/', trim($origin), $matches) !== 1) {
            return null;
        }
        $scheme = strtolower($matches[1]);
        $host = strtolower($matches[2]);
        $port = ($matches[3] ?? '') !== '' ? ':'.$matches[3] : '';

        return $scheme.'://'.$host.$port;
    }

    public static function acceptsJsonAndSse(Request $request): bool
    {
        $accept = strtolower((string) $request->headers->get('Accept', ''));
        if ($accept === '') {
            return false;
        }
        $hasJson = str_contains($accept, 'application/json');
        $hasSse = str_contains($accept, 'text/event-stream');

        return $hasJson && $hasSse;
    }

    public static function isJsonContentType(Request $request): bool
    {
        $ct = strtolower((string) $request->headers->get('Content-Type', ''));
        $media = trim(explode(';', $ct, 2)[0]);

        return $media === 'application/json';
    }

    public static function decodeHeaderValue(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/\A=\?base64\?([A-Za-z0-9+\/=]+)\?=\z/', $trimmed, $m) === 1) {
            $decoded = base64_decode($m[1], true);

            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        }

        return $trimmed;
    }

    public static function readBoundedBody(Request $request, int $maxBytes): ?string
    {
        $contentLength = $request->headers->get('Content-Length');
        if (is_string($contentLength) && ctype_digit(trim($contentLength)) && (int) trim($contentLength) > $maxBytes) {
            return null;
        }

        $content = $request->getContent();
        if (strlen($content) > $maxBytes) {
            return null;
        }

        return $content;
    }
}

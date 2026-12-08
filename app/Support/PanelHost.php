<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The bare host behind a panel connection, shared by the panel modules so a
 * link is built from the same value the API client connects to.
 */
final class PanelHost
{
    public static function name(?string $apiUrl, ?string $ipAddress): string
    {
        $raw = trim((string) ($apiUrl ?: $ipAddress));

        if ($raw === '') {
            return '';
        }

        if (str_contains($raw, '://')) {
            $host = parse_url($raw, PHP_URL_HOST);

            return is_string($host) ? trim($host) : '';
        }

        if (str_contains($raw, ':')) {
            return trim((string) explode(':', $raw)[0]);
        }

        return $raw;
    }
}

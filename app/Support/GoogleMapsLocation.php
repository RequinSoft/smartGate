<?php

namespace App\Support;

final class GoogleMapsLocation
{
    public const MAX_URL_LENGTH = 2048;

    public static function url(string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }

        if (preg_match('~\A(?:[a-z][a-z0-9+.-]*:(?!\s)|//)~i', $location)) {
            return self::isMapsLink($location) ? $location : null;
        }

        if (preg_match('/\A([+-]?\d+(?:\.\d+)?)\s*,\s*([+-]?\d+(?:\.\d+)?)\z/', $location, $coordinates)) {
            if (abs((float) $coordinates[1]) > 90 || abs((float) $coordinates[2]) > 180) {
                return null;
            }
            $location = $coordinates[1].','.$coordinates[2];
        }

        $url = 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($location);

        return strlen($url) <= self::MAX_URL_LENGTH ? $url : null;
    }

    private static function isMapsLink(string $url): bool
    {
        if (strlen($url) > self::MAX_URL_LENGTH || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        if (strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        $path = $parts['path'] ?? '';
        $decodedPath = rawurldecode($path);
        if (str_contains($decodedPath, '\\') || in_array('..', explode('/', $decodedPath), true)) {
            return false;
        }
        $mapsPath = $path === '/maps' || str_starts_with($path, '/maps/');

        return match (strtolower($parts['host'] ?? '')) {
            'maps.app.goo.gl' => (bool) preg_match('~\A/[a-z0-9]+/?\z~i', $path),
            'goo.gl' => (bool) preg_match('~\A/maps/[a-z0-9]+/?\z~i', $path),
            'maps.google.com', 'maps.google.com.mx' => $mapsPath || in_array($path, ['', '/'], true),
            'google.com', 'www.google.com', 'google.com.mx', 'www.google.com.mx' => $mapsPath,
            default => false,
        };
    }
}

<?php

namespace App\Services;

class UrlSafetyService
{
    /**
     * Validate that a configured webhook / external API URL uses HTTPS (no plaintext HTTP/file/ftp)
     * and does not resolve to a loopback, private, link-local, or reserved IP range (SSRF protection).
     */
    public static function isSafeExternalUrl(?string $url): bool
    {
        if (!$url || !is_string($url)) {
            return false;
        }

        $parts = parse_url(trim($url));
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        if (strtolower($parts['scheme']) !== 'https') {
            return false;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        // Reject raw private/reserved IPv4 or IPv6 literals directly
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublicIp($host);
        }

        // Resolve DNS A/AAAA records when available and block any private/reserved destination
        $ips = @gethostbynamel($host);
        if (is_array($ips) && !empty($ips)) {
            foreach ($ips as $ip) {
                if (!self::isPublicIp($ip)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}

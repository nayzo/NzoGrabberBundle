<?php

/*
 * This file is part of the NzoGrabberBundle package.
 *
 * (c) Ala Eddine Khefifi <alakfpro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Nzo\GrabberBundle\Grabber;

use Symfony\Component\DomCrawler\UriResolver;

/** @internal */
final class Url
{
    private const MAX_LENGTH = 8192;

    public static function resolve(string $reference, string $base): ?string
    {
        $reference = trim($reference, " \t\n\r\f");
        if ('' === $reference || str_starts_with($reference, '#') || \strlen($reference) > self::MAX_LENGTH || self::hasInvalidCharacters($reference)) {
            return null;
        }

        // Older versions of UriResolver can treat slashes in a relative reference's query as path segments.
        $reference = substr($reference, 0, strcspn($reference, '#'));
        $queryOffset = strcspn($reference, '?');
        if (0 === $queryOffset) {
            return self::normalize(UriResolver::resolve($reference, $base));
        }

        $path = substr($reference, 0, $queryOffset);
        if ('0' === $path) {
            $path = './0';
        }

        // Keep a double slash in the base path from being parsed as a second authority.
        $origin = self::origin($base);
        $basePath = substr($base, \strlen($origin));
        if (str_starts_with($basePath, '//')) {
            $base = $origin . '/.' . $basePath;
        }

        return self::normalize(UriResolver::resolve($path, $base) . substr($reference, $queryOffset));
    }

    public static function normalize(string $url): ?string
    {
        if (\strlen($url) > self::MAX_LENGTH || self::hasInvalidCharacters($url)) {
            return null;
        }

        $parts = parse_url($url);
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (!\in_array($scheme, ['http', 'https'], true) || !self::isValidHost($host)) {
            return null;
        }

        $defaultPort = 'https' === $scheme ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;
        if ($port < 1) {
            return null;
        }

        $origin = $scheme . '://' . $host . ($port === $defaultPort ? '' : ':' . $port);
        $path = self::removeDotSegments(self::encode($parts['path'] ?? '/'));
        $query = isset($parts['query']) ? '?' . self::encode($parts['query']) : '';

        $normalized = $origin . $path . $query;

        return \strlen($normalized) <= self::MAX_LENGTH ? $normalized : null;
    }

    /** @param string $url A normalized URL */
    public static function origin(string $url): string
    {
        return implode('/', \array_slice(explode('/', $url, 4), 0, 3));
    }

    private static function isValidHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return false !== filter_var(substr($host, 1, -1), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6);
        }

        return false !== filter_var($host, \FILTER_VALIDATE_DOMAIN, \FILTER_FLAG_HOSTNAME);
    }

    private static function hasInvalidCharacters(string $value): bool
    {
        return str_contains($value, '\\') || 1 === preg_match('/[\x00-\x1f\x7f]/', $value);
    }

    private static function removeDotSegments(string $path): string
    {
        if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
            $path .= '/';
        }

        $segments = [];
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ('..' === $segment) {
                array_pop($segments);
            } elseif ('.' !== $segment) {
                $segments[] = $segment;
            }
        }

        return '/' . implode('/', $segments);
    }

    private static function encode(string $value): string
    {
        return preg_replace_callback("#%[0-9a-f]{2}|[^a-z0-9._~!$&'()*+,;=:@/?-]#i", static function (array $match): string {
            if (3 === \strlen($match[0])) {
                $decoded = rawurldecode($match[0]);

                return 1 === preg_match('/[a-z0-9._~-]/i', $decoded) ? $decoded : strtoupper($match[0]);
            }

            return rawurlencode($match[0]);
        }, $value) ?? $value;
    }
}

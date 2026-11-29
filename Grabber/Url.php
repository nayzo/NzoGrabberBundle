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

/** @internal */
final class Url
{
    private const MAX_LENGTH = 8192;

    /** @param string $base A normalized absolute URL */
    public static function resolve(string $reference, string $base): ?string
    {
        $reference = trim($reference, " \t\n\r\f");
        if ('' === $reference || str_starts_with($reference, '#') || \strlen($reference) > self::MAX_LENGTH || self::hasInvalidCharacters($reference)) {
            return null;
        }

        $reference = substr($reference, 0, strcspn($reference, '#'));
        $queryOffset = strcspn($reference, '?');
        $path = substr($reference, 0, $queryOffset);
        if (1 === preg_match('/^[a-z][a-z0-9+.-]*:/i', $path)) {
            return self::normalize($reference);
        }
        if (str_starts_with($path, '//')) {
            return self::normalize(substr($base, 0, strcspn($base, ':')) . ':' . $reference);
        }

        $origin = self::origin($base);
        $basePath = explode('?', substr($base, \strlen($origin)), 2)[0];
        if ('' === $path) {
            $path = $basePath;
        } elseif (!str_starts_with($path, '/')) {
            $path = substr($basePath, 0, strrpos($basePath, '/') + 1) . $path;
        }

        return self::build($origin, $path, substr($reference, $queryOffset));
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

        return self::build($origin, $parts['path'] ?? '/', isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** @param string $url A normalized URL */
    public static function origin(string $url): string
    {
        return implode('/', \array_slice(explode('/', $url, 4), 0, 3));
    }

    private static function build(string $origin, string $path, string $query): ?string
    {
        // Encode before removing dot segments so escapes and trailing path spaces are handled consistently.
        $url = $origin . self::removeDotSegments(self::encode($path)) . self::encode($query);

        return \strlen($url) <= self::MAX_LENGTH ? $url : null;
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

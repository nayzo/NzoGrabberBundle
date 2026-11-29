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

use Nzo\GrabberBundle\Exception\CrawlException;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class Grabber
{
    public const DEFAULT_MAX_DEPTH = 2;
    public const DEFAULT_MAX_PAGES = 25;
    public const DEFAULT_TIMEOUT = 5.0;
    public const DEFAULT_MAX_RESPONSE_BYTES = 2_097_152;
    public const DEFAULT_MAX_LINKS = 1000;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly int $maxDepth = self::DEFAULT_MAX_DEPTH,
        private readonly int $maxPages = self::DEFAULT_MAX_PAGES,
        private readonly float $timeout = self::DEFAULT_TIMEOUT,
        private readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        private readonly bool $sameOrigin = true,
        private readonly int $maxLinks = self::DEFAULT_MAX_LINKS,
    ) {
        if ($maxDepth < 0 || $maxPages < 1 || !is_finite($timeout) || $timeout < 0.001 || $maxResponseBytes < 1 || $maxLinks < 1) {
            throw new \InvalidArgumentException('Invalid crawl limits.');
        }
    }

    /**
     * @param list<string>|null $notScannedUrlsTab Absolute URLs to exclude
     * @param list<string>|null $extensionTab      File extensions to exclude, with or without the leading dot
     *
     * @return list<string>
     */
    public function grabUrls(string $url, ?array $notScannedUrlsTab = null, ?string $exclude = null, ?array $extensionTab = null): array
    {
        return $this->crawl($url, $this->maxDepth, $notScannedUrlsTab ?? [], $exclude, $extensionTab ?? []);
    }

    /**
     * @param list<string>|null $extensionTab File extensions to exclude, with or without the leading dot
     *
     * @return list<string>
     */
    public function grabUrlsNoRecursive(string $url, ?string $exclude = null, ?array $extensionTab = null): array
    {
        return $this->crawl($url, 0, [], $exclude, $extensionTab ?? []);
    }

    /** @return list<string> */
    public function grabImg(string $url): array
    {
        return $this->grabResources($url, ['img[src]' => 'src']);
    }

    /** @return list<string> */
    public function grabJs(string $url): array
    {
        return $this->grabResources($url, ['script[src]' => 'src']);
    }

    /** @return list<string> */
    public function grabCss(string $url): array
    {
        return $this->grabResources($url, ['link[rel][href]' => 'href']);
    }

    /** @return list<string> */
    public function grabAssets(string $url): array
    {
        return $this->grabResources($url, [
            'link[rel][href]' => 'href',
            'img[src]' => 'src',
            'script[src]' => 'src',
        ]);
    }

    /**
     * @return list<string>
     *
     * @deprecated use grabAssets() instead
     */
    public function grabExtrat(string $url): array
    {
        return $this->grabAssets($url);
    }

    /**
     * @param list<string> $excludedUrls
     * @param list<string> $excludedExtensions
     *
     * @return list<string>
     */
    private function crawl(string $url, int $maxDepth, array $excludedUrls, ?string $exclude, array $excludedExtensions): array
    {
        $start = $this->startUrl($url);
        $originAllows = $this->originFilter($start);
        $blocked = [];
        foreach ($excludedUrls as $excludedUrl) {
            $normalized = $this->startUrl($excludedUrl);
            $blocked[$normalized] = true;
        }

        $extensions = array_map(static fn (string $extension): string => '.' . strtolower(ltrim($extension, '.')), $excludedExtensions);
        $allows = static function (string $target) use ($originAllows, $blocked, $exclude, $extensions): bool {
            if (!$originAllows($target) || isset($blocked[$target]) || (null !== $exclude && '' !== $exclude && str_contains($target, $exclude))) {
                return false;
            }

            $path = strtolower(rtrim((string) parse_url($target, \PHP_URL_PATH), '/'));
            foreach ($extensions as $extension) {
                if ('.' !== $extension && str_ends_with($path, $extension)) {
                    return false;
                }
            }

            return true;
        };

        $found = [$start => true];
        $requested = [];
        $frontier = [$start];
        for ($depth = 0; [] !== $frontier && $depth <= $maxDepth && \count($requested) < $this->maxPages; ++$depth) {
            $next = [];
            foreach ($frontier as $page) {
                if (\count($requested) >= $this->maxPages) {
                    break;
                }
                if (isset($requested[$page])) {
                    continue;
                }

                try {
                    [$crawler, $base] = $this->fetch($page, $requested, $allows);
                } catch (CrawlException $e) {
                    if ($start === $page) {
                        throw $e;
                    }

                    continue;
                }

                if (1 === $this->maxLinks) {
                    return [$start];
                }

                foreach ($this->extract($crawler, $base, ['a[href]' => 'href']) as $link) {
                    if (!isset($found[$link]) && $allows($link)) {
                        $found[$link] = true;
                        if (\count($found) >= $this->maxLinks) {
                            return array_keys($found);
                        }
                        if ($depth < $maxDepth && !isset($requested[$link])) {
                            $next[] = $link;
                        }
                    }
                }
            }
            $frontier = $next;
        }

        return array_keys($found);
    }

    /**
     * @param array<string, 'href'|'src'> $selectors
     *
     * @return list<string>
     */
    private function grabResources(string $url, array $selectors): array
    {
        $start = $this->startUrl($url);
        $requested = [];
        [$crawler, $base] = $this->fetch($start, $requested, $this->originFilter($start));

        $found = [];
        foreach ($this->extract($crawler, $base, $selectors) as $asset) {
            $found[$asset] = true;
            if (\count($found) >= $this->maxLinks) {
                break;
            }
        }

        return array_keys($found);
    }

    /**
     * @param array<string, 'href'|'src'> $selectors
     *
     * @return iterable<string>
     */
    private function extract(Crawler $crawler, string $base, array $selectors): iterable
    {
        foreach ($selectors as $selector => $attribute) {
            foreach ($crawler->filter($selector) as $node) {
                if (!$node instanceof \DOMElement) {
                    continue;
                }
                if ('link' === $node->tagName && !\in_array('stylesheet', preg_split('/\s+/', strtolower($node->getAttribute('rel'))) ?: [], true)) {
                    continue;
                }

                $target = Url::resolve($node->getAttribute($attribute), $base);
                if (null !== $target) {
                    yield $target;
                }
            }
        }
    }

    /**
     * @param array<string, true>    $requested
     * @param \Closure(string): bool $allows
     *
     * @return array{Crawler, string}
     */
    private function fetch(string $url, array &$requested, \Closure $allows): array
    {
        while (true) {
            $requested[$url] = true;
            $response = null;
            try {
                $response = $this->client->request('GET', $url, [
                    'headers' => ['Accept' => 'text/html, application/xhtml+xml', 'Accept-Encoding' => 'identity'],
                    'max_redirects' => 0,
                    'timeout' => $this->timeout,
                    'max_duration' => $this->timeout,
                    'buffer' => false,
                ]);

                $status = $response->getStatusCode();
                $headers = $response->getHeaders(false);
                if (\in_array($status, [301, 302, 303, 307, 308], true)) {
                    $location = $headers['location'][0] ?? '';
                    $target = Url::resolve($location, $url);
                    if (null === $target || !$allows($target)) {
                        throw new CrawlException('The redirect destination is missing, invalid or not allowed.');
                    }
                    if (isset($requested[$target])) {
                        throw new CrawlException('The redirect destination has already been requested.');
                    }
                    if (\count($requested) >= $this->maxPages) {
                        throw new CrawlException('The request limit was reached before following the redirect.');
                    }

                    $url = $target;

                    continue;
                }

                if ($status < 200 || $status >= 300) {
                    throw new CrawlException(\sprintf('The page returned HTTP %d.', $status));
                }

                $contentType = $headers['content-type'][0] ?? null;
                if (null !== $contentType && !\in_array(strtolower(trim(explode(';', $contentType, 2)[0])), ['text/html', 'application/xhtml+xml'], true)) {
                    throw new CrawlException('The response is not HTML.');
                }

                $html = $this->readBody($response, $headers['content-length'][0] ?? null);
                $response = null;
            } catch (TransportExceptionInterface $e) {
                throw new CrawlException('The page could not be fetched.', 0, $e);
            } finally {
                $response?->cancel();
            }

            $crawler = $this->parseHtml($html, $contentType);
            $base = $crawler->filter('base[href]')->extract(['href'])[0] ?? null;

            return [$crawler, (\is_string($base) ? Url::resolve($base, $url) : null) ?? $url];
        }
    }

    private function parseHtml(string $html, ?string $contentType): Crawler
    {
        $crawler = new Crawler();
        if ('' === $html) {
            return $crawler;
        }

        $charset = HeaderUtils::combine(HeaderUtils::split($contentType ?? '', ';='))['charset'] ?? null;
        if (\is_string($charset) && '' !== $charset) {
            try {
                $crawler->addHtmlContent($html, $charset);

                return $crawler;
            } catch (\ValueError) {
                // Fall back to DomCrawler's encoding detection if the parser rejects the declared charset.
            }
        }

        // Parse XHTML in HTML mode too; the same selectors and safety rules apply.
        $crawler->addContent($html, 'text/html');

        return $crawler;
    }

    private function readBody(ResponseInterface $response, ?string $contentLength): string
    {
        if (null !== $contentLength && (float) $contentLength > $this->maxResponseBytes) {
            throw new CrawlException('The response exceeds the size limit.');
        }

        $body = '';
        foreach ($this->client->stream($response) as $chunk) {
            if ($chunk->isTimeout()) {
                throw new CrawlException('The page timed out.');
            }

            $content = $chunk->getContent();
            if (\strlen($content) > $this->maxResponseBytes - \strlen($body)) {
                throw new CrawlException('The response exceeds the size limit.');
            }

            $body .= $content;
        }

        return $body;
    }

    private function startUrl(string $url): string
    {
        return Url::normalize($url) ?? throw new \InvalidArgumentException('Expected an absolute HTTP or HTTPS URL without credentials.');
    }

    /** @return \Closure(string): bool */
    private function originFilter(string $start): \Closure
    {
        $sameOrigin = $this->sameOrigin;
        $origin = Url::origin($start);

        return static fn (string $target): bool => !$sameOrigin || $origin === Url::origin($target);
    }
}

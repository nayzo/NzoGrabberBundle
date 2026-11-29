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

namespace Nzo\GrabberBundle\Tests\Grabber;

use Nzo\GrabberBundle\Exception\CrawlException;
use Nzo\GrabberBundle\Grabber\Grabber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class GrabberTest extends TestCase
{
    private const SITE = 'https://example.test';

    public function testOnePageResolvesAndDeduplicatesLinks(): void
    {
        $client = new MockHttpClient([
            new MockResponse(<<<'HTML'
                <a href="chapter">Chapter</a><a href="./chapter#details">Details</a>
                <a href="../about">About</a><a href="?view=all&amp;sort=asc">All</a>
                <a href="0?back=/a/../b">Zero</a>
                <a href="//EXAMPLE.test:443/news">News</a><a href="/news/">News archive</a>
                <a href="/a/../%6Eews">Same news</a><a href="new page">New page</a>
                <a href="//www.example.test/news">Other host</a><a href="//example.test:8443/">Other port</a>
                <a href="http://example.test/news">Other scheme</a>
                <a href="#chapter">Fragment</a><a href="">Empty</a><a href="mailto:info@example.test">Email</a>
                <a href="https://user@example.test/">Credentials</a><a href="///broken">Malformed</a>
                HTML),
        ]);

        $this->assertSame([
            self::SITE . '/docs/index',
            self::SITE . '/docs/chapter',
            self::SITE . '/about',
            self::SITE . '/docs/index?view=all&sort=asc',
            self::SITE . '/docs/0?back=/a/../b',
            self::SITE . '/news',
            self::SITE . '/news/',
            self::SITE . '/docs/new%20page',
        ], (new Grabber($client))->grabUrlsNoRecursive('HTTPS://EXAMPLE.test:443/docs/index#top'));
        $this->assertSame(1, $client->getRequestsCount());
    }

    public function testCrawlIsBreadthFirstAndFiltersByUrlSubstringAndPathExtension(): void
    {
        $root = new MockResponse(<<<'HTML'
            <a href="/guide">Guide</a><a href="/faq">FAQ</a><a href="/account">Account</a>
            <a href="/old">Old</a><a href="/manual.PDF?download=1">PDF</a>
            <a href="/guide#top">Duplicate</a>
            HTML);
        $guide = new MockResponse('<a href="/faq">FAQ</a><a href="/tips">Tips</a>');
        $faq = new MockResponse('<a href="/">Start</a><a href="/support">Support</a>');
        $client = new MockHttpClient([$root, $guide, $faq]);
        $grabber = new Grabber($client, maxDepth: 1);

        $this->assertSame([
            self::SITE . '/', self::SITE . '/guide', self::SITE . '/faq', self::SITE . '/tips', self::SITE . '/support',
        ], $grabber->grabUrls(self::SITE, [self::SITE . '/account#settings'], '/old', ['.pdf']));
        $this->assertSame(self::SITE . '/guide', $guide->getRequestUrl());
        $this->assertSame(self::SITE . '/faq', $faq->getRequestUrl());
        $this->assertSame(3, $client->getRequestsCount());
    }

    public function testRelativeLinkKeepsRepeatedSlashesInTheBasePath(): void
    {
        $client = new MockHttpClient([new MockResponse('<a href="next">Next</a><a href="?all=1">All</a>')]);

        $this->assertSame([
            self::SITE . '//docs/index', self::SITE . '//docs/next', self::SITE . '//docs/index?all=1',
        ], (new Grabber($client))->grabUrlsNoRecursive(self::SITE . '//docs/index'));
    }

    /** @dataProvider equivalentReferences */
    public function testEquivalentReferencesResolveToOneCanonicalUrl(string $relative, string $rootRelative, string $expectedPath): void
    {
        $html = \sprintf(
            '<a href="%s">Relative</a><a href="%s">Root-relative</a><a href="//example.test%s">Scheme-relative</a><a href="%s%s">Absolute</a>',
            $relative,
            $rootRelative,
            $rootRelative,
            self::SITE,
            $rootRelative,
        );
        $client = new MockHttpClient([new MockResponse($html)]);
        $page = self::SITE . '/docs/chapter/index';

        $this->assertSame([$page, self::SITE . $expectedPath], (new Grabber($client))->grabUrlsNoRecursive($page));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function equivalentReferences(): iterable
    {
        yield 'path space before query' => ['plan ?v=1', '/docs/chapter/plan%20?v=1', '/docs/chapter/plan%20?v=1'];
        yield 'path space before fragment' => ['plan #top', '/docs/chapter/plan%20', '/docs/chapter/plan%20'];
        yield 'encoded and literal dot segments' => ['%2e%2e/../plan?next=/a/../b', '/docs/chapter/%2e%2e/../plan?next=/a/../b', '/plan?next=/a/../b'];
        yield 'terminal dot segment' => ['topics/.', '/docs/chapter/topics/.', '/docs/chapter/topics/'];
        yield 'terminal parent segment' => ['topics/..', '/docs/chapter/topics/..', '/docs/chapter/'];
        yield 'parent of the root' => ['../../../plan', '/docs/chapter/../../../plan', '/plan'];
    }

    /** @dataProvider declaredCharsets */
    public function testLinkIsDecodedUsingTheHttpCharset(string $contentType, string $name, string $expectedPath): void
    {
        $client = new MockHttpClient([
            new MockResponse('<a href="' . $name . '">Link</a>', ['response_headers' => ['Content-Type: ' . $contentType]]),
        ]);

        $this->assertSame([self::SITE . '/', self::SITE . $expectedPath], (new Grabber($client))->grabUrlsNoRecursive(self::SITE));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function declaredCharsets(): iterable
    {
        // The two bytes also form a valid UTF-8 sequence, but decode to different characters in ISO-8859-1.
        yield 'ISO-8859-1' => ['text/html; charset=ISO-8859-1', "caf\xc3\xa9", '/caf%C3%83%C2%A9'];
        yield 'quoted Shift_JIS in XHTML' => ['application/xhtml+xml; boundary="a;b"; ChArSeT = "Shift_JIS"', "\x83\x65\x83\x58\x83\x67", '/%E3%83%86%E3%82%B9%E3%83%88'];
    }

    public function testRequestBudgetKeepsDiscoveredLinksEvenWhenTheyAreNotFetched(): void
    {
        $client = new MockHttpClient([new MockResponse('<a href="/guide">Guide</a><a href="/faq">FAQ</a>')]);
        $grabber = new Grabber($client, maxPages: 1);

        $this->assertSame([self::SITE . '/', self::SITE . '/guide', self::SITE . '/faq'], $grabber->grabUrls(self::SITE));
        $this->assertSame(1, $client->getRequestsCount());
    }

    public function testResultLimitCountsUniqueUrlsIncludingTheStart(): void
    {
        $client = new MockHttpClient([new MockResponse('<a href="/">Start</a><a href="/guide">Guide</a><a href="/faq">FAQ</a>')]);

        $this->assertSame([self::SITE . '/', self::SITE . '/guide'], (new Grabber($client, maxLinks: 2))->grabUrls(self::SITE));
        $this->assertSame(1, $client->getRequestsCount());
    }

    public function testRedirectDestinationIsSubjectToTheExclusionFilters(): void
    {
        $client = new MockHttpClient([
            new MockResponse('<a href="/guide">Guide</a>'),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: /private.pdf?download=1']]),
            fn () => $this->fail('The excluded redirect destination must not be requested.'),
        ]);

        $this->assertSame([self::SITE . '/', self::SITE . '/guide'], (new Grabber($client))->grabUrls(self::SITE, extensionTab: ['pdf']));
        $this->assertSame(2, $client->getRequestsCount());
    }

    public function testFailedChildDoesNotPreventCrawlingItsSiblingsOrLeakState(): void
    {
        $client = new MockHttpClient([
            new MockResponse('<a href="/missing">Missing</a><a href="/guide">Guide</a>'),
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('<a href="/topic">Topic</a>'),
            new MockResponse(),
        ]);
        $grabber = new Grabber($client, maxDepth: 1);

        $this->assertSame([self::SITE . '/', self::SITE . '/missing', self::SITE . '/guide', self::SITE . '/topic'], $grabber->grabUrls(self::SITE));
        $this->assertSame([self::SITE . '/other'], $grabber->grabUrls(self::SITE . '/other'));
    }

    public function testRedirectUsesFinalUrlAndBaseElementForRelativeLinks(): void
    {
        $redirect = new MockResponse('', ['http_code' => 301, 'response_headers' => ['Location: /docs/start']]);
        $page = new MockResponse('<base href="./v4/"><a href="setup">Setup</a>');
        $client = new MockHttpClient([$redirect, $page]);
        $grabber = new Grabber($client, maxPages: 2, timeout: 1.25);

        $this->assertSame([self::SITE . '/', self::SITE . '/docs/v4/setup'], $grabber->grabUrls(self::SITE));
        $this->assertSame(self::SITE . '/docs/start', $page->getRequestUrl());
        $this->assertSame(0, $page->getRequestOptions()['max_redirects']);
        $this->assertSame(1.25, $page->getRequestOptions()['max_duration']);
        $this->assertSame(1.25, $page->getRequestOptions()['timeout']);
        $this->assertFalse($page->getRequestOptions()['buffer']);
    }

    public function testAnExternalBaseDoesNotExpandCrawlScopeButAssetUrlsCanBeExternal(): void
    {
        $html = '<base href="https://cdn.example.test/docs/"><a href="guide">Guide</a><img src="cover.png">';
        $grabber = new Grabber(new MockHttpClient([new MockResponse($html), new MockResponse($html)]));

        $this->assertSame([self::SITE . '/'], $grabber->grabUrls(self::SITE));
        $this->assertSame(['https://cdn.example.test/docs/cover.png'], $grabber->grabImg(self::SITE));
    }

    public function testCrossOriginCrawlsCanBeEnabledExplicitly(): void
    {
        $external = new MockResponse('<a href="chapter">Chapter</a>');
        $client = new MockHttpClient([new MockResponse('<a href="https://docs.example.test/start">Docs</a>'), $external]);

        $this->assertSame([self::SITE . '/', 'https://docs.example.test/start', 'https://docs.example.test/chapter'], (new Grabber($client, maxDepth: 1, sameOrigin: false))->grabUrls(self::SITE));
        $this->assertSame('https://docs.example.test/start', $external->getRequestUrl());
    }

    public function testAssetExtractionUsesOnePageAndKeepsOnlySupportedTags(): void
    {
        $html = <<<'HTML'
            <link rel="alternate StyleSheet" href="css/theme?v=4"><link rel="icon" href="icon.css">
            <img src="../logo.png#asset"><img src="../logo.png"><img src="data:image/png;base64,x">
            <script src="//cdn.example.test/site.js"></script><script>inline()</script>
            <script src=""></script><img src="//cdn.example.test/site.js">
            HTML;
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($html));
        $grabber = new Grabber($client);
        $page = self::SITE . '/docs/index';
        $css = self::SITE . '/docs/css/theme?v=4';
        $img = self::SITE . '/logo.png';
        $js = 'https://cdn.example.test/site.js';

        $this->assertSame([$css, $img, $js], $grabber->grabAssets($page));
        $this->assertSame(1, $client->getRequestsCount());
        $this->assertSame([$img, $js], $grabber->grabImg($page));
        $this->assertSame([$js], $grabber->grabJs($page));
        $this->assertSame([$css], $grabber->grabCss($page));
        $this->assertSame([$css, $img, $js], $grabber->grabExtrat($page));
    }

    /** @dataProvider rejectedStartUrls */
    public function testInvalidStartUrlIsRejectedBeforeAnHttpRequest(string $url): void
    {
        $grabber = new Grabber(new MockHttpClient([]));

        $this->expectException(\InvalidArgumentException::class);
        $grabber->grabUrls($url);
    }

    /** @return iterable<string, array{string}> */
    public static function rejectedStartUrls(): iterable
    {
        yield 'local file' => ['file:///tmp/example.html'];
        yield 'relative' => ['/docs'];
        yield 'credentials' => ['https://user:pass@example.test/'];
        yield 'malformed authority' => ['https:///example.test'];
        yield 'invalid port' => ['https://example.test:0/'];
        yield 'too long' => [self::SITE . '/' . str_repeat('a', 8192)];
    }

    /** @dataProvider refusedRedirects */
    public function testRefusedRedirectDoesNotReachItsDestination(string $location, int $budget): void
    {
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: ' . $location]]),
            fn () => $this->fail('The refused redirect destination must not be requested.'),
        ]);

        $this->expectException(CrawlException::class);
        (new Grabber($client, maxPages: $budget))->grabUrls(self::SITE);
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusedRedirects(): iterable
    {
        yield 'other host' => ['https://other.example.test/', 2];
        yield 'other port' => ['https://example.test:8080/', 2];
        yield 'other scheme' => ['file:///tmp/example.html', 2];
        yield 'loop' => ['/#top', 2];
        yield 'budget exhausted' => ['/docs', 1];
    }

    /** @dataProvider failedResponses */
    public function testSeedResponseErrorsAreReported(MockResponse $response, string $message): void
    {
        $client = new MockHttpClient([$response]);
        $grabber = new Grabber($client, maxResponseBytes: 16);

        $this->expectException(CrawlException::class);
        $this->expectExceptionMessage($message);
        $grabber->grabUrls(self::SITE);
    }

    /** @return iterable<string, array{MockResponse, string}> */
    public static function failedResponses(): iterable
    {
        yield 'HTTP failure' => [new MockResponse('', ['http_code' => 503]), 'HTTP 503'];
        yield 'non-HTML' => [new MockResponse('[]', ['response_headers' => ['Content-Type: application/json']]), 'not HTML'];
        yield 'declared size exceeded' => [new MockResponse(str_repeat('a', 17), ['response_headers' => ['Content-Length: 17']]), 'size limit'];
        yield 'streamed size exceeded' => [new MockResponse(['12345678', '123456789']), 'size limit'];
        yield 'idle timeout' => [new MockResponse(['start', '']), 'timed out'];
    }

    public function testTransportErrorIsKeptAsTheCause(): void
    {
        $cause = new TransportException('Connection failed.');
        $client = new MockHttpClient(static fn () => throw $cause);

        try {
            (new Grabber($client))->grabImg(self::SITE);
            $this->fail('A transport failure must surface as a crawl exception.');
        } catch (CrawlException $e) {
            $this->assertSame($cause, $e->getPrevious());
        }
    }
}

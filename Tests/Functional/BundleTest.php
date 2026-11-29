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

namespace Nzo\GrabberBundle\Tests\Functional;

use Nzo\GrabberBundle\Grabber\Grabber;
use Nzo\GrabberBundle\Tests\Functional\Fixtures\DocumentationLinks;
use Nzo\GrabberBundle\Tests\Functional\Fixtures\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class BundleTest extends TestCase
{
    private ?TestKernel $kernel = null;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nzo_grabber_' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        (new Filesystem())->remove($this->directory);
    }

    public function testTheServiceIsAutowirableAndUsesBundleConfiguration(): void
    {
        $this->kernel = new TestKernel($this->directory, ['max_depth' => 0, 'timeout' => 1.25]);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');

        $response = new MockResponse(<<<'HTML'
            <a href="install">Install</a><a href="archive/">Archive</a>
            <a href="/preview/guide">Preview</a><a href="migration.PDF?download=1">PDF</a>
            HTML);
        $client = new MockHttpClient([$response]);
        $container->set('nzo_grabber.http_client', $client);
        $links = $container->get(DocumentationLinks::class);

        $this->assertSame($container->get(Grabber::class), $links->grabber);
        $this->assertSame($container->get('nzo_grabber.grabber'), $links->grabber);
        $this->assertSame(['https://docs.example.com/guide/', 'https://docs.example.com/guide/install'], $links->collect());
        $this->assertSame(1, $client->getRequestsCount());
        $this->assertSame(1.25, $response->getRequestOptions()['timeout']);
    }

    public function testBundleUsesCurlWithThePrivateNetworkGuardByDefault(): void
    {
        $this->kernel = new TestKernel($this->directory);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');

        $client = $container->get('nzo_grabber.http_client');
        $this->assertInstanceOf(NoPrivateNetworkHttpClient::class, $client);
        $this->assertInstanceOf(CurlHttpClient::class, (new \ReflectionProperty(NoPrivateNetworkHttpClient::class, 'client'))->getValue($client));

        // The guard rejects a loopback literal before sending a request or resolving a host.
        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('blocked');
        $client->request('GET', 'http://127.0.0.1/');
    }

    public function testInvalidConfigurationFailsDuringContainerBuild(): void
    {
        $this->kernel = new TestKernel($this->directory, ['max_pages' => 0]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nzo_grabber.max_pages');
        $this->kernel->boot();
    }
}

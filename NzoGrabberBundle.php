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

namespace Nzo\GrabberBundle;

use Nzo\GrabberBundle\Grabber\Grabber;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class NzoGrabberBundle extends AbstractBundle
{
    public function getPath(): string
    {
        return __DIR__;
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $root = $definition->rootNode();

        $root->children()
            ->integerNode('max_depth')->min(0)->defaultValue(Grabber::DEFAULT_MAX_DEPTH)->end()
            ->integerNode('max_pages')->min(1)->defaultValue(Grabber::DEFAULT_MAX_PAGES)->end()
            ->floatNode('timeout')->min(0.001)->defaultValue(Grabber::DEFAULT_TIMEOUT)->end()
            ->integerNode('max_response_bytes')->min(1)->defaultValue(Grabber::DEFAULT_MAX_RESPONSE_BYTES)->end()
            ->booleanNode('same_origin')->defaultTrue()->end()
            ->integerNode('max_links')->min(1)->defaultValue(Grabber::DEFAULT_MAX_LINKS)->end();
    }

    /** @param array{max_depth: int, max_pages: int, timeout: float, max_response_bytes: int, same_origin: bool, max_links: int} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        // Disable HTTP/2 server push so only requested pages are downloaded.
        $services->set('nzo_grabber.http_client', NoPrivateNetworkHttpClient::class)
            ->args([inline_service(HttpClientInterface::class)->factory([HttpClient::class, 'create'])->args([['no_proxy' => '*'], 6, 0])])
            ->tag('kernel.reset', ['method' => 'reset']);

        $services->set('nzo_grabber.grabber', Grabber::class)
            ->args([
                service('nzo_grabber.http_client'),
                $config['max_depth'],
                $config['max_pages'],
                $config['timeout'],
                $config['max_response_bytes'],
                $config['same_origin'],
                $config['max_links'],
            ]);
        $services->alias(Grabber::class, 'nzo_grabber.grabber');
    }
}

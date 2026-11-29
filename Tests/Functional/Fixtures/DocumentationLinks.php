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

namespace Nzo\GrabberBundle\Tests\Functional\Fixtures;

use Nzo\GrabberBundle\Grabber\Grabber;

class DocumentationLinks
{
    public function __construct(public readonly Grabber $grabber)
    {
    }

    /** @return list<string> */
    public function collect(): array
    {
        return $this->grabber->grabUrls(
            'https://docs.example.com/guide/',
            notScannedUrlsTab: ['https://docs.example.com/guide/archive/'],
            exclude: '/preview/',
            extensionTab: ['pdf', 'zip'],
        );
    }
}

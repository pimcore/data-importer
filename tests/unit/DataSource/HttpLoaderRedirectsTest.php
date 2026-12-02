<?php

declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\Tests\Unit\DataSource;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\HttpLoader;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ContextRecordingHttpStreamStub;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\HttpStreamStub;
use Symfony\Component\Filesystem\Filesystem;

class HttpLoaderRedirectsTest extends Unit
{
    private const string SCHEME = 'https';

    protected function _before(): void
    {
        ContextRecordingHttpStreamStub::$httpOptions = [];
        HttpStreamStub::$requestedUrls = [];
        stream_wrapper_unregister(self::SCHEME);
        stream_wrapper_register(self::SCHEME, ContextRecordingHttpStreamStub::class, STREAM_IS_URL);
    }

    protected function _after(): void
    {
        stream_wrapper_restore(self::SCHEME);
    }

    public function testALoaderWithoutRedirectsAsksTheStreamNotToFollowThem(): void
    {
        $loader = $this->loader()->withoutRedirects();

        $path = $loader->loadData();

        try {
            static::assertSame(['https://example.com/feed.json'], HttpStreamStub::$requestedUrls);
            static::assertSame([['follow_location' => 0]], ContextRecordingHttpStreamStub::$httpOptions);
            static::assertSame(HttpStreamStub::BODY, file_get_contents($path));
        } finally {
            $loader->cleanup();
        }
    }

    /** an import keeps following redirects */
    public function testTheLoaderItselfIsLeftAsItWas(): void
    {
        $loader = $this->loader();
        $loader->withoutRedirects();

        $path = $loader->loadData();

        try {
            static::assertNotContains(['follow_location' => 0], ContextRecordingHttpStreamStub::$httpOptions);
            static::assertSame(HttpStreamStub::BODY, file_get_contents($path));
        } finally {
            $loader->cleanup();
        }
    }

    private function loader(): HttpLoader
    {
        $loader = new HttpLoader(new Filesystem());
        $loader->setSettings(['schema' => 'https://', 'url' => 'example.com/feed.json']);

        return $loader;
    }
}

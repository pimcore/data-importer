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
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ContextRecordingHttpStreamStub;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\HttpStreamStub;
use Symfony\Component\Filesystem\Filesystem;

class HttpLoaderUnapprovedTargetTest extends Unit
{
    private const string SCHEME = 'https';

    private const string PUBLIC_ADDRESS = '93.184.215.14';

    protected function _before(): void
    {
        ContextRecordingHttpStreamStub::$options = [];
        HttpStreamStub::$requestedUrls = [];
        stream_wrapper_unregister(self::SCHEME);
        stream_wrapper_register(self::SCHEME, ContextRecordingHttpStreamStub::class, STREAM_IS_URL);
    }

    protected function _after(): void
    {
        stream_wrapper_restore(self::SCHEME);
    }

    /** the address the host was judged by is the one connected to: a second lookup cannot move it */
    public function testTheFetchConnectsToTheResolvedAddressUnderTheHostsName(): void
    {
        $lookups = [];
        $loader = $this->loader('feed:secret@Feed.Example.com:8443/cars.json?page=1')->forUnapprovedTarget(
            static function (string $host) use (&$lookups): array {
                $lookups[] = $host;

                return [self::PUBLIC_ADDRESS];
            }
        );

        $path = $loader->loadData();

        try {
            static::assertSame(['feed.example.com'], $lookups);
            static::assertSame(
                ['https://feed:secret@' . self::PUBLIC_ADDRESS . ':8443/cars.json?page=1'],
                HttpStreamStub::$requestedUrls
            );
            static::assertSame(
                [[
                    'http' => ['follow_location' => 0, 'header' => 'Host: feed.example.com:8443'],
                    'ssl' => ['peer_name' => 'feed.example.com', 'SNI_server_name' => 'feed.example.com'],
                ]],
                ContextRecordingHttpStreamStub::$options
            );
            static::assertSame(HttpStreamStub::BODY, file_get_contents($path));
        } finally {
            $loader->cleanup();
        }
    }

    public function testAnIpv6AddressIsConnectedToInBrackets(): void
    {
        $address = '2606:2800:21f:cb07:6820:80da:af6b:8b2c';
        $loader = $this->loader('feed.example.com/cars.json')->forUnapprovedTarget(static fn (): array => [$address]);

        $loader->loadData();
        $loader->cleanup();

        static::assertSame(['https://[' . $address . ']/cars.json'], HttpStreamStub::$requestedUrls);
    }

    public function testAHostResolvingToAPrivateAddressIsNotOpened(): void
    {
        $loader = $this->loader('feed.example.com/cars.json')->forUnapprovedTarget(
            static fn (): array => [self::PUBLIC_ADDRESS, '10.0.0.7']
        );

        try {
            $loader->loadData();
            static::fail('a private address was fetched');
        } catch (InvalidConfigurationException) {
            static::assertSame([], HttpStreamStub::$requestedUrls);
        }
    }

    /** an import keeps its own connection and redirects */
    public function testTheLoaderItselfIsLeftAsItWas(): void
    {
        $loader = $this->loader('feed.example.com/cars.json');
        $loader->forUnapprovedTarget(static fn (): array => [self::PUBLIC_ADDRESS]);

        $path = $loader->loadData();

        try {
            static::assertSame(['https://feed.example.com/cars.json'], HttpStreamStub::$requestedUrls);
            static::assertSame(HttpStreamStub::BODY, file_get_contents($path));
        } finally {
            $loader->cleanup();
        }
    }

    private function loader(string $url): HttpLoader
    {
        $loader = new HttpLoader(new Filesystem());
        $loader->setSettings(['schema' => 'https://', 'url' => $url]);

        return $loader;
    }
}

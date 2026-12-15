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
use LogicException;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\UnapprovedLoaderTarget;

class UnapprovedLoaderTargetTest extends Unit
{
    private const string PUBLIC_ADDRESS = '93.184.215.14';

    private const string HTTPS = 'https://';

    /**
     * @return iterable<string, array{string}>
     */
    private static function refusedSchemes(): iterable
    {
        yield 'file' => ['file://'];
        yield 'php' => ['php://'];
        yield 'ftp' => ['ftp://'];
        yield 'phar' => ['phar://'];
        yield 'upper case' => ['HTTPS://'];
        yield 'without slashes' => ['https:'];
    }

    public function testOnlyHttpAndHttpsAreAccepted(): void
    {
        foreach (self::refusedSchemes() as $case => [$schema]) {
            static::assertSame(
                'loaderConfig: settings.schema must be one of "https://", "http://".',
                UnapprovedLoaderTarget::httpProblem(['schema' => $schema, 'url' => 'example.com/feed.json']),
                $case
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    private static function localAddresses(): iterable
    {
        yield 'loopback' => ['127.0.0.1/feed.json'];
        yield 'loopback with port' => ['127.0.0.1:8080/feed.json'];
        yield 'short loopback' => ['127.1/feed.json'];
        yield 'hex loopback' => ['0x7f.1/feed.json'];
        yield 'decimal loopback' => ['2130706433/feed.json'];
        yield 'private' => ['10.0.0.5/feed.json'];
        yield 'private 192' => ['192.168.1.1/feed.json'];
        yield 'link local' => ['169.254.169.254/latest/meta-data'];
        yield 'shared address space' => ['100.64.0.1/feed.json'];
        yield 'unspecified' => ['0.0.0.0/feed.json'];
        yield 'ipv6 loopback' => ['[::1]/feed.json'];
        yield 'ipv4 mapped ipv6' => ['[::ffff:127.0.0.1]/feed.json'];
        yield 'localhost' => ['localhost/feed.json'];
        yield 'localhost with dot' => ['localhost./feed.json'];
        yield 'below localhost' => ['api.localhost/feed.json'];
        yield 'internal name' => ['erp.internal/feed.json'];
        yield 'single label' => ['erp/feed.json'];
        yield 'credentials before the host' => ['example.com@127.0.0.1/feed.json'];
        yield 'backslash' => ['127.0.0.1\\@example.com/feed.json'];
        yield 'whitespace' => ['example.com /feed.json'];
        yield 'invalid utf-8' => ["example.com\xff/feed.json"];
        yield 'no host' => ['/etc/hostname'];
    }

    public function testALocalOrPrivateAddressIsRefused(): void
    {
        foreach (self::localAddresses() as $case => [$url]) {
            static::assertStringStartsWith(
                'loaderConfig: settings.url must name a public host',
                (string) UnapprovedLoaderTarget::httpProblem(['schema' => self::HTTPS, 'url' => $url]),
                $case
            );
        }
    }

    public function testAPublicAddressIsAccepted(): void
    {
        $byName = ['schema' => self::HTTPS, 'url' => 'example.com/feed.json'];
        $byAddress = ['schema' => 'http://', 'url' => self::PUBLIC_ADDRESS . '/a'];

        static::assertNull(UnapprovedLoaderTarget::httpProblem($byName));
        static::assertNull(UnapprovedLoaderTarget::httpProblem($byAddress));
    }

    /** the loader names what is missing */
    public function testMissingSettingsAreNoProblemOfTheTarget(): void
    {
        static::assertNull(UnapprovedLoaderTarget::httpProblem([]));
        static::assertNull(UnapprovedLoaderTarget::httpProblem(['schema' => self::HTTPS]));
        static::assertNull(UnapprovedLoaderTarget::httpProblem(['url' => '127.0.0.1/feed.json']));
    }

    public function testAnAddressWithItsOwnSchemeIsAProblem(): void
    {
        static::assertSame(
            'loaderConfig: settings.url is the address without its scheme, e.g. "example.com/feed.json".',
            UnapprovedLoaderTarget::httpProblem(['schema' => self::HTTPS, 'url' => 'file:///etc/hostname'])
        );
    }

    public function testAFetchIsRefusedWhenTheHostResolvesToAPrivateAddress(): void
    {
        $problem = UnapprovedLoaderTarget::httpFetchProblem(
            ['schema' => self::HTTPS, 'url' => 'feed.example.com/a.json'],
            static fn (string $host): array => [self::PUBLIC_ADDRESS, '10.1.2.3'],
        );

        static::assertStringStartsWith('loaderConfig: settings.url must name a public host', (string) $problem);
    }

    public function testAFetchIsRefusedWhenTheHostDoesNotResolve(): void
    {
        $problem = UnapprovedLoaderTarget::httpFetchProblem(
            ['schema' => self::HTTPS, 'url' => 'feed.example.com/a.json'],
            static fn (string $host): array => [],
        );

        static::assertNotNull($problem);
    }

    public function testAFetchFromAPublicHostIsAccepted(): void
    {
        $resolved = [];
        $problem = UnapprovedLoaderTarget::httpFetchProblem(
            ['schema' => self::HTTPS, 'url' => 'Feed.Example.com:8443/a.json?page=1'],
            static function (string $host) use (&$resolved): array {
                $resolved[] = $host;

                return [self::PUBLIC_ADDRESS, '2606:2800:21f:cb07:6820:80da:af6b:8b2c'];
            },
        );

        static::assertNull($problem);
        static::assertSame(['feed.example.com'], $resolved);
    }

    public function testAFetchFromAPublicAddressAsksNoResolver(): void
    {
        $problem = UnapprovedLoaderTarget::httpFetchProblem(
            ['schema' => self::HTTPS, 'url' => self::PUBLIC_ADDRESS . '/a.json'],
            static function (): array {
                throw new LogicException('an address is not resolved');
            },
        );

        static::assertNull($problem);
    }
}

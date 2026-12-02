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

namespace Pimcore\Bundle\DataImporterBundle\Tests\Unit\ChangeControl;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\LoaderSettingsCheck;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\AssetLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\DataLoaderInterface;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\HttpLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\SqlLoader;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

class LoaderSettingsCheckTest extends Unit
{
    private const array CONFIGURATION = ['loaderConfig' => ['type' => 'vendor.loader', 'settings' => ['a' => 1]]];

    private const string MISSING_SETTING = 'a missing setting';

    private const array CONNECTIONS = [
        'default' => 'doctrine.dbal.default_connection',
        'vendor' => 'doctrine.dbal.vendor_connection',
    ];

    private int $errorReporting;

    protected function _before(): void
    {
        $this->errorReporting = error_reporting(E_ALL);
    }

    protected function _after(): void
    {
        error_reporting($this->errorReporting);
    }

    public function testASilencedNoticeWhileReadingTheSettingsIsNoProblem(): void
    {
        $check = $this->check(static function (): void {
            @trigger_error('a silenced notice', E_USER_NOTICE);
        });

        static::assertSame([], $check->problems(self::CONFIGURATION));
    }

    public function testADeprecationWhileReadingTheSettingsIsNoProblem(): void
    {
        $check = $this->check(static function (): void {
            trigger_error('a deprecated option', E_USER_DEPRECATED);
        });

        static::assertSame([], $check->problems(self::CONFIGURATION));
    }

    public function testAWarningWhileReadingTheSettingsIsAProblem(): void
    {
        $check = $this->check(static function (): void {
            trigger_error(self::MISSING_SETTING, E_USER_WARNING);
        });

        static::assertSame(
            ['loaderConfig: the "vendor.loader" loader cannot read its settings: a missing setting.'],
            $check->problems(self::CONFIGURATION)
        );
    }

    public function testAWarningIsAProblemWhenNothingIsReportedAnyway(): void
    {
        error_reporting(0);
        $check = $this->check(static function (): void {
            trigger_error(self::MISSING_SETTING, E_USER_WARNING);
        });

        static::assertSame(
            ['loaderConfig: the "vendor.loader" loader cannot read its settings: a missing setting.'],
            $check->problems(self::CONFIGURATION)
        );
    }

    public function testAnHttpLoaderWithoutItsSchemaNamesTheSettingsItNeeds(): void
    {
        $problems = $this->realLoaders()->problems(
            ['loaderConfig' => ['type' => 'http', 'settings' => ['url' => 'https://example.com/feed.json']]]
        );

        static::assertCount(1, $problems);
        static::assertStringStartsWith('loaderConfig: Empty Schema.', $problems[0]);
        static::assertStringContainsString('settings.schema ("https://" or "http://")', $problems[0]);
        static::assertStringContainsString('settings.url (the address without its scheme', $problems[0]);
    }

    public function testAnHttpLoaderWithoutSettingsNamesTheSettingsItNeeds(): void
    {
        $problems = $this->realLoaders()->problems(['loaderConfig' => ['type' => 'http']]);

        static::assertCount(1, $problems);
        static::assertStringStartsWith('loaderConfig: Empty URL.', $problems[0]);
        static::assertStringContainsString('settings.schema', $problems[0]);
        static::assertStringContainsString('settings.url', $problems[0]);
    }

    public function testAnHttpLoaderWithSchemaAndUrlIsNoProblem(): void
    {
        $configuration = ['loaderConfig' => [
            'type' => 'http',
            'settings' => ['schema' => 'https://', 'url' => 'example.com/feed.json'],
        ]];

        static::assertSame([], $this->realLoaders()->problems($configuration));
    }

    public function testAnHttpLoaderReadingThroughAnotherSchemeIsAProblem(): void
    {
        $configuration = ['loaderConfig' => [
            'type' => 'http',
            'settings' => ['schema' => 'file://', 'url' => '/etc/hostname'],
        ]];

        static::assertSame(
            ['loaderConfig: settings.schema must be one of "https://", "http://".'],
            $this->realLoaders()->problems($configuration)
        );
    }

    public function testAnHttpLoaderFetchingFromALocalAddressIsAProblem(): void
    {
        $configuration = ['loaderConfig' => [
            'type' => 'http',
            'settings' => ['schema' => 'http://', 'url' => '169.254.169.254/latest/meta-data'],
        ]];

        $problems = $this->realLoaders()->problems($configuration);

        static::assertCount(1, $problems);
        static::assertStringStartsWith('loaderConfig: settings.url must name a public host', $problems[0]);
    }

    public function testALoaderWithoutAKnownShapeKeepsItsOwnMessage(): void
    {
        static::assertSame(
            ['loaderConfig: Empty asset path.'],
            $this->realLoaders()->problems(['loaderConfig' => ['type' => 'asset', 'settings' => ['assetPath' => '']]])
        );
    }

    public function testAWarningOfAnHttpLoaderAlsoNamesTheSettingsItNeeds(): void
    {
        $check = $this->check(static function (): void {
            trigger_error(self::MISSING_SETTING, E_USER_WARNING);
        }, 'http');

        static::assertSame(
            ['loaderConfig: the "http" loader cannot read its settings: a missing setting. '
                . 'The "http" loader needs settings.schema ("https://" or "http://") and settings.url '
                . '(the address without its scheme, e.g. "example.com/feed.json").'],
            $check->problems(['loaderConfig' => ['type' => 'http', 'settings' => []]])
        );
    }

    public function testASqlLoaderWhoseConnectionIsNoDatabaseConnectionIsAProblem(): void
    {
        static::assertSame(
            ['loaderConfig: settings.connection "no_such_service" is not a database connection here; '
                . 'use one of: "doctrine.dbal.default_connection", "doctrine.dbal.vendor_connection".'],
            $this->realLoaders()->problems($this->sqlConfiguration('no_such_service'))
        );
    }

    public function testASqlLoaderNamingAConnectionByItsNameInsteadOfItsServiceIsAProblem(): void
    {
        static::assertCount(1, $this->realLoaders()->problems($this->sqlConfiguration('default')));
    }

    public function testASqlLoaderWhoseConnectionIsNoStringIsAProblem(): void
    {
        $check = $this->check(static function (): void {
            // accepts it: the SQL loader itself refuses the wrong type, a loader that reads it still meets the check
        }, 'sql');
        $configuration = ['loaderConfig' => [
            'type' => 'sql',
            'settings' => ['connection' => 5, 'select' => '*', 'from' => 'vendor_items'],
        ]];

        static::assertSame(
            ['loaderConfig: settings.connection of this type is not a database connection here; '
                . 'use one of: "doctrine.dbal.default_connection", "doctrine.dbal.vendor_connection".'],
            $check->problems($configuration)
        );
    }

    public function testASqlLoaderWithADatabaseConnectionIsNoProblem(): void
    {
        static::assertSame(
            [],
            $this->realLoaders()->problems($this->sqlConfiguration('doctrine.dbal.vendor_connection'))
        );
    }

    public function testASqlLoaderWithoutAConnectionKeepsItsOwnMessage(): void
    {
        static::assertSame(
            ['loaderConfig: Empty connection.'],
            $this->realLoaders()->problems($this->sqlConfiguration(''))
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function sqlConfiguration(string $connection): array
    {
        return ['loaderConfig' => [
            'type' => 'sql',
            'settings' => ['connection' => $connection, 'select' => '*', 'from' => 'vendor_items'],
        ]];
    }

    private function realLoaders(): LoaderSettingsCheck
    {
        return new LoaderSettingsCheck(
            new ServiceLocator([
                'asset' => static fn (): AssetLoader => new AssetLoader(),
                'http' => static fn (): HttpLoader => new HttpLoader(new Filesystem()),
                'sql' => static fn (): SqlLoader => new SqlLoader(new Filesystem()),
            ]),
            self::CONNECTIONS
        );
    }

    private function check(callable $onSettings, string $type = 'vendor.loader'): LoaderSettingsCheck
    {
        $loader = new class($onSettings) implements DataLoaderInterface {
            /** @var callable */
            private $onSettings;

            public function __construct(callable $onSettings)
            {
                $this->onSettings = $onSettings;
            }

            public function setSettings(array $settings): void
            {
                ($this->onSettings)();
            }

            public function loadData(): string
            {
                return '';
            }

            public function cleanup(): void
            {
                // nothing to clean up: the check never loads data
            }
        };

        return new LoaderSettingsCheck(
            new ServiceLocator([$type => static fn (): DataLoaderInterface => $loader]),
            self::CONNECTIONS
        );
    }
}

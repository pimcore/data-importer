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
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\SqlLoader;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The settings of the HTTP and SQL data sources are checked when they are set, so a stored configuration is
 * held to the same limits as a proposed one.
 */
class LoaderHardeningTest extends Unit
{
    private const string CONNECTION = 'doctrine.dbal.default_connection';

    /**
     * @return array<string, array{mixed}>
     */
    public static function refusedSchemas(): array
    {
        return [
            'file' => ['file://'],
            'php' => ['php://'],
            'phar' => ['phar://'],
            'ftp' => ['ftp://'],
            'data' => ['data://'],
            'without slashes' => ['https:'],
            'upper case, which the proposal and preview checks refuse too' => ['HTTPS://'],
            'not a string' => [['https://']],
        ];
    }

    /**
     * @dataProvider refusedSchemas
     */
    public function testHttpLoaderRefusesOtherSchemas(mixed $schema): void
    {
        $loader = new HttpLoader(new Filesystem());

        $this->expectException(InvalidConfigurationException::class);
        $loader->setSettings(['schema' => $schema, 'url' => 'example.com/feed.csv']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedSchemas(): array
    {
        return [
            'http' => ['http://'],
            'https' => ['https://'],
        ];
    }

    /**
     * @dataProvider acceptedSchemas
     */
    public function testHttpLoaderAcceptsHttpAndHttps(string $schema): void
    {
        $loader = new HttpLoader(new Filesystem());

        $loader->setSettings(['schema' => $schema, 'url' => 'example.com/feed.csv']);

        $this->addToAssertionCount(1); // reaching this line means that nothing was thrown
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function fragmentsWithSemicolon(): array
    {
        return [
            'select' => [['select' => 'id; DROP TABLE users']],
            'from' => [['from' => 'users; DELETE FROM users']],
            'where' => [['where' => '1=1; DELETE FROM users']],
            'group by' => [['groupBy' => 'id; DELETE FROM users']],
        ];
    }

    /**
     * @param array<string, string> $override
     *
     * @dataProvider fragmentsWithSemicolon
     */
    public function testSqlLoaderRefusesSemicolonInEveryFragment(array $override): void
    {
        $loader = new SqlLoader(new Filesystem());

        $this->expectException(InvalidConfigurationException::class);
        $loader->setSettings(array_merge($this->plainSettings(), $override));
    }

    public function testSqlLoaderAcceptsPlainFragments(): void
    {
        $loader = new SqlLoader(new Filesystem());

        $loader->setSettings(array_merge($this->plainSettings(), ['where' => "name = 'x'", 'groupBy' => 'id']));

        $this->addToAssertionCount(1);
    }

    public function testSqlLoaderTreatsMissingWhereAndGroupByAsEmpty(): void
    {
        $loader = new SqlLoader(new Filesystem());

        $loader->setSettings(['connection' => self::CONNECTION, 'select' => 'id', 'from' => 'users']);

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, string>
     */
    private function plainSettings(): array
    {
        return [
            'connection' => self::CONNECTION,
            'select' => 'id',
            'from' => 'users',
            'where' => '',
            'groupBy' => '',
        ];
    }
}

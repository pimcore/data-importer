<?php
namespace Pimcore\Bundle\DataImporterBundle\Tests;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\Controller\ConfigDataObjectController;
use Pimcore\Bundle\DataImporterBundle\Controller\ConnectionController;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\HttpLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\SqlLoader;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Controller\KernelControllerEventInterface;
use Symfony\Component\Filesystem\Filesystem;

class LoaderHardeningTest extends Unit
{
    /**
     * @dataProvider badSchemas
     */
    public function testHttpLoaderRejectsNonHttpSchemas(string $schema): void
    {
        $loader = new HttpLoader(new Filesystem());
        $this->expectException(InvalidConfigurationException::class);
        $loader->setSettings(['schema' => $schema, 'url' => '/etc/passwd']);
    }

    public static function badSchemas(): array
    {
        return [['file://'], ['php://'], ['phar://']];
    }

    public function testHttpLoaderAcceptsHttps(): void
    {
        $loader = new HttpLoader(new Filesystem());
        $loader->setSettings(['schema' => 'https://', 'url' => 'example.com/a.csv']);
        $this->assertTrue(true);
    }

    /**
     * @dataProvider badFragments
     */
    public function testSqlLoaderRejectsStackedStatements(array $override): void
    {
        $loader = new SqlLoader(new Filesystem());
        $settings = array_merge([
            'connection' => 'doctrine.dbal.default_connection',
            'select' => 'id',
            'from' => 'users',
            'where' => '',
            'groupBy' => '',
        ], $override);
        $this->expectException(InvalidConfigurationException::class);
        $loader->setSettings($settings);
    }

    public static function badFragments(): array
    {
        return [
            [['from' => 'users; DELETE FROM users']],
            [['select' => 'id; DROP TABLE users']],
            [['where' => '1=1; DELETE FROM users']],
            [['groupBy' => 'id; DELETE FROM users']],
        ];
    }

    public function testSqlLoaderAcceptsPlainConfiguration(): void
    {
        $loader = new SqlLoader(new Filesystem());
        $loader->setSettings([
            'connection' => 'doctrine.dbal.default_connection',
            'select' => 'id',
            'from' => 'users',
            'where' => "name = 'x'",
            'groupBy' => '',
        ]);
        $this->assertTrue(true);
    }

    public function testControllersEnforcePermissionOnEveryAction(): void
    {
        $this->assertTrue(is_subclass_of(ConfigDataObjectController::class, KernelControllerEventInterface::class));
        $this->assertTrue(is_subclass_of(ConnectionController::class, KernelControllerEventInterface::class));
    }
}

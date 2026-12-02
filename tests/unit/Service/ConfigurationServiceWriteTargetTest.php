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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit\Service;

use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Pimcore\Bundle\DataImporterBundle\Hydrator\ConfigurationDetailHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Schema\ConfigurationDetail;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\ConfigurationService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;
use Pimcore\Cache;
use Pimcore\Cache\Core\CoreCacheHandler;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Tool\SettingsStore;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Tool\MaintenanceModeHelperInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

class ConfigurationServiceWriteTargetTest extends Unit
{
    private const SETTINGS_STORE_COLUMNS = 'system_resource_columns_settings_store';

    private ?KernelInterface $previousKernel = null;

    private ?CoreCacheHandler $previousCacheHandler = null;

    private ?SettingsStore $previousSettingsStore = null;

    private bool $columnsWereRegistered = false;

    private mixed $previousColumns = null;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
        $this->previousCacheHandler = (new \ReflectionProperty(Cache::class, 'handler'))->getValue();
        // the settings store keeps the connection of its first use
        $this->previousSettingsStore = (new \ReflectionProperty(SettingsStore::class, 'instance'))->getValue();
        (new \ReflectionProperty(SettingsStore::class, 'instance'))->setValue(null, null);
        $this->columnsWereRegistered = RuntimeCache::isRegistered(self::SETTINGS_STORE_COLUMNS);
        $this->previousColumns = $this->columnsWereRegistered ? RuntimeCache::get(self::SETTINGS_STORE_COLUMNS) : null;
        $this->directory = sys_get_temp_dir() . '/' . uniqid('data-importer-write-target-', true);
        (new Filesystem())->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
        (new \ReflectionProperty(Cache::class, 'handler'))->setValue(null, $this->previousCacheHandler);
        (new \ReflectionProperty(SettingsStore::class, 'instance'))->setValue(null, $this->previousSettingsStore);
        if ($this->columnsWereRegistered) {
            RuntimeCache::set(self::SETTINGS_STORE_COLUMNS, $this->previousColumns);
        } elseif (RuntimeCache::isRegistered(self::SETTINGS_STORE_COLUMNS)) {
            RuntimeCache::getInstance()->offsetUnset(self::SETTINGS_STORE_COLUMNS);
        }
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    public function testAnUpdateIsRefusedWhileTheWriteTargetIsDisabled(): void
    {
        $this->assertUpdateIsRefused('disabled', true);
    }

    public function testAnUpdateIsRefusedWhileTheSymfonyConfigTargetRunsWithoutDebug(): void
    {
        $this->assertUpdateIsRefused('symfony-config', false);
    }

    public function testAnUpdateOfAConfigurationFromAConfigFileIsRefusedWhileTheTargetIsTheSettingsStore(): void
    {
        $this->assertUpdateIsRefused('settings-store', true);
    }

    public function testAnUpdateOfAConfigurationFromTheSettingsStoreIsRefusedWhileTheWriteTargetIsDisabled(): void
    {
        $name = uniqid('write-target-import-', false);
        $stored = $this->storedConfiguration($name);

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(
            ['id' => $name, 'scope' => 'pimcore_data_hub', 'type' => 'string', 'data' => json_encode($stored)]
        );
        $connection->expects($this->never())->method('insert');
        $connection->expects($this->never())->method('update');

        $this->assertUpdateIsRefused('disabled', true, $name, [], $connection);
    }

    public function testAnUpdateWhoseConfigFileExistsIsRefusedWhileTheSymfonyConfigTargetRunsWithoutDebug(): void
    {
        // the item's own yaml in the write directory: only the missing debug mode makes it not writeable
        $name = uniqid('write-target-import-', false);
        $file = $this->configFile($name);
        $content = "pimcore_data_hub:\n    configurations:\n        {$name}:\n"
            . "            general:\n                name: {$name}\n";
        (new Filesystem())->dumpFile($file, $content);

        $this->assertUpdateIsRefused('symfony-config', false, $name);

        static::assertSame($content, file_get_contents($file));
    }

    public function testAnUpdateOfAConfigurationFromTheSettingsStoreIsStoredWhileTheTargetIsTheSettingsStore(): void
    {
        $name = uniqid('write-target-import-', false);
        $stored = $this->storedConfiguration($name);

        $inserted = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(
            ['id' => $name, 'scope' => 'pimcore_data_hub', 'type' => 'string', 'data' => json_encode($stored)]
        );
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->expects($this->once())->method('insert')->willReturnCallback(
            static function (string $table, array $data) use (&$inserted): int {
                $inserted[$table] = $data;

                return 1;
            }
        );
        // the settings store's primary key, which it reads from the table otherwise
        RuntimeCache::set(
            self::SETTINGS_STORE_COLUMNS,
            ['columns' => ['id', 'scope', 'data', 'type'], 'primaryKeyColumns' => ['id', 'scope']]
        );

        // the cache of the workspaces the save rewrites, set by a booted kernel otherwise
        (new \ReflectionProperty(Cache::class, 'handler'))->setValue(null, $this->createStub(CoreCacheHandler::class));

        $workersStopped = false;
        $this->installKernel($name, 'settings-store', true, [], $connection, $workersStopped);

        $detail = new ConfigurationDetail($name, [], [], 1);
        $hydrator = $this->createMock(ConfigurationDetailHydratorInterface::class);
        $hydrator->expects($this->once())->method('hydrate')->willReturn($detail);

        $result = (new ConfigurationService($hydrator))->saveConfiguration(
            $name,
            ['general' => ['name' => $name, 'type' => 'dataImporterDataObject', 'description' => 'updated']],
            time()
        );

        static::assertSame($detail, $result);
        static::assertArrayHasKey('settings_store', $inserted);
        static::assertSame($name, $inserted['settings_store']['id']);
        static::assertSame('pimcore_data_hub', $inserted['settings_store']['scope']);
        $saved = json_decode($inserted['settings_store']['data'], true);
        static::assertSame('updated', $saved['general']['description']);
        static::assertFalse($saved['general']['active']);
        static::assertTrue($workersStopped);
        static::assertFileDoesNotExist($this->configFile($name));
    }

    private function configFile(string $name): string
    {
        return $this->directory . '/' . $name . '.yaml';
    }

    /**
     * @return array<string, mixed>
     */
    private function storedConfiguration(string $name): array
    {
        return [
            'general' => ['name' => $name, 'type' => 'dataImporterDataObject', 'path' => '', 'modificationDate' => 1],
        ];
    }

    /**
     * @param array<string, mixed>|null $fileConfiguration null: the configuration comes from a config file
     */
    private function assertUpdateIsRefused(
        string $writeTarget,
        bool $debug,
        ?string $name = null,
        ?array $fileConfiguration = null,
        ?Connection $connection = null
    ): void {
        // the data access object caches loaded configurations per name for the whole run
        $name ??= uniqid('write-target-import-', false);
        $existed = file_exists($this->configFile($name));
        $this->installKernel($name, $writeTarget, $debug, $fileConfiguration, $connection);

        $hydrator = $this->createMock(ConfigurationDetailHydratorInterface::class);
        $hydrator->expects($this->never())->method('hydrate');

        try {
            (new ConfigurationService($hydrator))->saveConfiguration(
                $name,
                ['general' => ['name' => $name, 'type' => 'dataImporterDataObject', 'active' => true]],
                time()
            );
            static::fail('The update was not refused.');
        } catch (NotWriteableException $exception) {
            static::assertSame(
                sprintf('Cannot update configuration "%s" as it is not writeable.', $name),
                $exception->getMessage()
            );
        }

        if (!$existed) {
            static::assertFileDoesNotExist($this->configFile($name));
        }
    }

    /**
     * @param array<string, mixed>|null $fileConfiguration null: the configuration comes from a config file
     */
    private function installKernel(
        string $name,
        string $writeTarget,
        bool $debug,
        ?array $fileConfiguration = null,
        ?Connection $connection = null,
        bool &$workersStopped = false
    ): void {
        $dataHub = [
            'config_location' => [
                'data_hub' => [
                    'write_target' => ['type' => $writeTarget, 'options' => ['directory' => $this->directory]],
                ],
            ],
            'configurations' => $fileConfiguration ?? [
                $name => [
                    'general' => [
                        'name' => $name,
                        'type' => 'dataImporterDataObject',
                        'path' => '',
                        'modificationDate' => 1,
                    ],
                ],
            ],
        ];

        // a save stops the messenger workers through the console
        $stopWorkers = new class($workersStopped) extends Command {
            public function __construct(private bool &$stopped)
            {
                parent::__construct('messenger:stop-workers');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $this->stopped = true;

                return Command::SUCCESS;
            }
        };
        $commands = new FactoryCommandLoader(['messenger:stop-workers' => static fn (): Command => $stopWorkers]);

        $resolver = $this->createStub(TokenStorageUserResolver::class);
        $resolver->method('getUser')->willReturn(null);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnMap([
            [TokenStorageUserResolver::class, ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $resolver],
            ['event_dispatcher', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, new EventDispatcher()],
            ['doctrine.dbal.default_connection', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $connection],
            ['console.command_loader', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $commands],
            [
                MaintenanceModeHelperInterface::class,
                ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE,
                $this->createStub(MaintenanceModeHelperInterface::class),
            ],
        ]);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => $id === 'console.command_loader');
        $container->method('getParameter')->willReturnMap([['pimcore_data_hub', $dataHub]]);

        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $kernel->method('isDebug')->willReturn($debug);

        \Pimcore::setKernel($kernel);
    }
}

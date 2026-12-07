<?php declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Bundle\DataImporterBundle\PimcoreDataImporterBundle;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Lets the real queue and Data Hub configuration classes run without a database: both read through the container,
 * which a stub kernel answers. The one configuration has an array as mapping label, which MappingConfiguration
 * rejects with a TypeError. Collects what the importer writes to the application log and what it removes from the
 * queue, and puts the previous kernel back afterwards (the Codeception Pimcore module needs it).
 */
trait StubbedImportKernelTrait
{
    private const CONFIG_NAME = 'php_error_logging';

    private const COMPONENT = PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . self::CONFIG_NAME;

    private ?KernelInterface $previousKernel = null;

    private array $queueEntry = [];

    private array $deletedIds = [];

    private array $loggedErrors = [];

    protected function _before(): void
    {
        $this->queueEntry = [];
        $this->deletedIds = [];
        $this->loggedErrors = [];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn($this->createConnection());
        $container->method('getParameter')->willReturn($this->createDataHubParameter());

        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $this->previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
        \Pimcore::setKernel($kernel);
    }

    protected function _after(): void
    {
        (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
    }

    private function createApplicationLogger(): ApplicationLogger
    {
        $logger = $this->createStub(ApplicationLogger::class);
        $logger->method('error')->willReturnCallback(function (string $message, array $context = []): void {
            $this->loggedErrors[] = [$message, $context];
        });

        return $logger;
    }

    private function createConnection(): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        $connection->method('fetchAssociative')->willReturnCallback(fn (): array => $this->queueEntry);
        // the only statement these paths execute is the removal of the queue entry
        $connection->method('executeQuery')->willReturnCallback(function (string $sql, array $params): Result {
            $this->deletedIds = array_merge($this->deletedIds, $params);

            return $this->createStub(Result::class);
        });

        return $connection;
    }

    private function createDataHubParameter(): array
    {
        $configuration = [
            'general' => ['active' => true, 'name' => self::CONFIG_NAME, 'type' => 'dataImporterDataObject'],
            'loaderConfig' => ['type' => 'broken'],
            'processingConfig' => [
                'cleanup' => ['doCleanup' => true, 'strategy' => 'delete'],
                // a file object would need the Flysystem storage
                'logging' => ['disableErrorFileObjects' => true],
            ],
            'mappingConfig' => [['label' => ['broken']]],
        ];

        return [
            'configurations' => [self::CONFIG_NAME => $configuration],
            'config_location' => ['data_hub' => [
                'read_target' => ['type' => 'symfony-config'],
                'write_target' => ['type' => 'disabled'],
            ]],
        ];
    }
}

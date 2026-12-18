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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit;

use Codeception\Test\Unit;
use Doctrine\Persistence\ConnectionRegistry;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\SearchIndexRefresh;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\BulkOperationServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\GlobalIndexAliasServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexService\IndexService;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexService\IndexServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Model\DataObject\Concrete;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class AdHocSearchIndexRefreshTest extends Unit
{
    private const string DATA_OBJECTS = 'pimcore_data-object';

    private const string REFRESHED = 'refresh ' . self::DATA_OBJECTS;

    /** @var list<string> what reached the index, in order */
    private array $calls = [];

    public function testTheRunsObjectsAreWrittenToTheIndexThenItIsRefreshed(): void
    {
        $this->refresher()->refresh(self::runWith([11, 12], [77]));

        $this->assertSame(['index 11', 'index 12', 'index 77', 'commit', self::REFRESHED], $this->calls);
    }

    public function testALargeRunIsSentInParts(): void
    {
        $this->refresher()->refresh(self::runWith(range(1, 450), []));

        $this->assertCount(3, array_keys($this->calls, 'commit', true), 'two hundred objects at a time');
        $this->assertSame(self::REFRESHED, $this->calls[array_key_last($this->calls)]);
    }

    public function testAnObjectDeletedMeanwhileIsLeftOut(): void
    {
        $this->refresher(gone: [12])->refresh(self::runWith([11, 12], []));

        $this->assertSame(['index 11', 'commit', self::REFRESHED], $this->calls);
    }

    public function testARunThatSavedNothingLeavesTheIndexAlone(): void
    {
        $this->refresher()->refresh(self::runWith([], []));

        $this->assertSame([], $this->calls);
    }

    public function testAnIndexThatCannotBeReachedLeavesTheRunToEndAndIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('cluster unreachable'));

        $this->refresher(logger: $logger, failing: true)->refresh(self::runWith([11], []));
    }

    /**
     * @param list<int> $gone
     */
    private function refresher(
        array $gone = [],
        ?LoggerInterface $logger = null,
        bool $failing = false
    ): SearchIndexRefresh {
        $calls = &$this->calls;

        $index = $this->createStub(IndexServiceInterface::class);
        $index->method('updateIndexData')->willReturnCallback(
            static function (Concrete $object) use (&$calls, $failing): IndexService {
                if ($failing) {
                    throw new \UnexpectedValueException('cluster unreachable');
                }
                $calls[] = 'index ' . $object->getId();

                // final, and only returned for chaining
                return (new \ReflectionClass(IndexService::class))->newInstanceWithoutConstructor();
            }
        );
        $bulk = $this->createStub(BulkOperationServiceInterface::class);
        $bulk->method('commit')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'commit';
        });
        $searchIndex = $this->createStub(SearchIndexServiceInterface::class);
        $searchIndex->method('refreshIndex')->willReturnCallback(static function (string $name) use (&$calls): array {
            $calls[] = 'refresh ' . $name;

            return [];
        });
        $aliases = $this->createStub(GlobalIndexAliasServiceInterface::class);
        $aliases->method('getDataObjectAliasName')->willReturn(self::DATA_OBJECTS);

        $objects = $this->createStub(ConcreteObjectResolverInterface::class);
        $objects->method('getById')->willReturnCallback(function (int $id) use ($gone): ?Concrete {
            if (in_array($id, $gone, true)) {
                return null;
            }
            $object = $this->createStub(Concrete::class);
            $object->method('getId')->willReturn($id);

            return $object;
        });

        $helper = new LongRunningHelper($this->createStub(ConnectionRegistry::class));
        $helper->setLogger(new NullLogger());

        return new SearchIndexRefresh(
            $index,
            $bulk,
            $searchIndex,
            $aliases,
            $objects,
            new WorkerMemory($helper),
            $logger ?? new NullLogger()
        );
    }

    /**
     * @param list<int> $updated
     * @param list<int> $created
     */
    private static function runWith(array $updated, array $created): RunRecord
    {
        return AdHocRunFixtures::run()->withObjects($updated, $created);
    }
}

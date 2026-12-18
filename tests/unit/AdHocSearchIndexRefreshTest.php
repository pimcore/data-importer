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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\SearchIndexRefresh;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\GlobalIndexAliasServiceInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class AdHocSearchIndexRefreshTest extends Unit
{
    private const string DATA_OBJECTS = 'pimcore_data-object';

    public function testEveryDataObjectIndexIsRefreshedOnceForARunThatSavedObjects(): void
    {
        $searchIndex = $this->createMock(SearchIndexServiceInterface::class);
        $searchIndex->expects($this->once())->method('refreshIndex')->with(self::DATA_OBJECTS)->willReturn([]);

        (new SearchIndexRefresh($searchIndex, $this->aliases(), new NullLogger()))
            ->refresh(AdHocRunFixtures::run(['updated' => 1, 'created' => 2]));
    }

    public function testARunThatSavedNothingLeavesTheIndexAlone(): void
    {
        $searchIndex = $this->createMock(SearchIndexServiceInterface::class);
        $searchIndex->expects($this->never())->method('refreshIndex');

        (new SearchIndexRefresh($searchIndex, $this->aliases(), new NullLogger()))
            ->refresh(AdHocRunFixtures::run(['failed' => 3]));
    }

    public function testAnIndexThatCannotBeRefreshedLeavesTheRunToEndAndIsLogged(): void
    {
        $searchIndex = $this->createStub(SearchIndexServiceInterface::class);
        $searchIndex->method('refreshIndex')->willThrowException(new \RuntimeException('cluster unreachable'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('cluster unreachable'));

        (new SearchIndexRefresh($searchIndex, $this->aliases(), $logger))
            ->refresh(AdHocRunFixtures::run(['updated' => 1]));
    }

    private function aliases(): GlobalIndexAliasServiceInterface
    {
        $aliases = $this->createStub(GlobalIndexAliasServiceInterface::class);
        $aliases->method('getDataObjectAliasName')->willReturn(self::DATA_OBJECTS);

        return $aliases;
    }
}

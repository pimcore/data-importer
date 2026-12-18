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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Run;

use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\BulkOperationServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\GlobalIndexAliasServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexService\IndexServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * A save inside a transaction, as a Change Control merge does it, leaves the search index to its queue, which a busy
 * worker may reach many seconds later: a folder opened when the run ends would list part of the rows. So the run's
 * objects are written to the index here, those already there skipped by their checksum, and the index is refreshed.
 *
 * @internal
 */
final readonly class SearchIndexRefresh implements SearchIndexRefreshInterface
{
    // objects loaded and sent to the index at a time: a large run must fit a worker's memory
    private const int OBJECTS_PER_BULK = 200;

    public function __construct(
        private IndexServiceInterface $index,
        private BulkOperationServiceInterface $bulk,
        private SearchIndexServiceInterface $searchIndex,
        private GlobalIndexAliasServiceInterface $aliases,
        private ConcreteObjectResolverInterface $objects,
        private WorkerMemory $memory,
        private LoggerInterface $logger,
    ) {
    }

    public function refresh(RunRecord $run): void
    {
        $ids = [...$run->updatedIds, ...$run->createdIds];
        if ($ids === []) {
            return;
        }

        try {
            foreach (array_chunk($ids, self::OBJECTS_PER_BULK) as $chunk) {
                $this->indexChunk($chunk);
            }
            $this->searchIndex->refreshIndex($this->aliases->getDataObjectAliasName());
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 the rows are saved: the queue still indexes them
            $this->logger->warning(sprintf(
                'Ad hoc import of %s, its objects could not be written to the search index: %s',
                $run->fileId,
                $throwable->getMessage()
            ));
        }
    }

    /**
     * @param list<int> $ids
     */
    private function indexChunk(array $ids): void
    {
        foreach ($ids as $id) {
            // one deleted meanwhile is the queue's to take out
            $object = $this->objects->getById($id, ['force' => true]);
            if ($object !== null) {
                $this->index->updateIndexData($object);
            }
        }
        $this->bulk->commit();
        $this->memory->release();
    }
}

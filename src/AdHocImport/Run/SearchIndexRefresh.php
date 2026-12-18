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

use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\GlobalIndexAliasServiceInterface;
use Psr\Log\LoggerInterface;

/**
 * The search index shows a saved object only after its next refresh: a folder opened right when the run ends
 * would list part of the rows. One refresh of every data object index, classes and folders, ends that wait.
 *
 * @internal
 */
final readonly class SearchIndexRefresh implements SearchIndexRefreshInterface
{
    public function __construct(
        private SearchIndexServiceInterface $searchIndex,
        private GlobalIndexAliasServiceInterface $aliases,
        private LoggerInterface $logger,
    ) {
    }

    public function refresh(RunRecord $run): void
    {
        if ($run->updated + $run->created === 0) {
            return;
        }

        try {
            $this->searchIndex->refreshIndex($this->aliases->getDataObjectAliasName());
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 the rows are saved: the index shows them a moment later
            $this->logger->warning(sprintf(
                'Ad hoc import of %s, the search index could not be refreshed: %s',
                $run->fileId,
                $throwable->getMessage()
            ));
        }
    }
}

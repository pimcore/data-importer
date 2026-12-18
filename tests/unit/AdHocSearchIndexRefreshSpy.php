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

use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\SearchIndexRefreshInterface;

/**
 * Notes each run whose index is refreshed, and whether the run was ended already then.
 */
final class AdHocSearchIndexRefreshSpy implements SearchIndexRefreshInterface
{
    /** @var list<array{fileId: string, state: string}> */
    public array $refreshed = [];

    public function refresh(RunRecord $run): void
    {
        $this->refreshed[] = ['fileId' => $run->fileId, 'state' => $run->state];
    }
}

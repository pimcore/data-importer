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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Check;

use Generator;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;

/**
 * A finished check a run starts from: what it found about the file, and the rows the run imports.
 *
 * @internal
 */
final readonly class StoredCheck
{
    /**
     * @param int $total the rows the run imports, as the check counted them
     * @param iterable<int, list<int>> $imported per position in the file of the rows to import, the writers it goes
     *                                           without; read from the stored check only as it is iterated
     */
    public function __construct(
        public CheckSummary $summary,
        public int $total,
        public iterable $imported,
    ) {
    }

    /**
     * @param iterable<int, DryRunRow> $results in the order of the file
     * @param int $firstRowNumber the number of the file's first row, which a row's position is counted from
     *
     * @return Generator<int, list<int>> per position in the file of the rows to import, the writers it goes without
     */
    public static function importedRows(iterable $results, string $errorMode, int $firstRowNumber): Generator
    {
        foreach ($results as $result) {
            $position = $result->row - $firstRowNumber;
            if ($errorMode === AdHocImportDryRunServiceInterface::SKIP_ROWS) {
                if (!$result->hasErrors()) {
                    yield $position => [];
                }
            } elseif ($result->importsWithoutInvalidValues()) {
                yield $position => $result->leftOut;
            }
        }
    }
}

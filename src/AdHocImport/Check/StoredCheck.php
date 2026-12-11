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
     * @param array<int, list<int>> $imported per position in the file of the rows to import, the writers it goes
     *                                        without
     */
    public function __construct(
        public CheckSummary $summary,
        public array $imported,
    ) {
    }

    /**
     * @param iterable<int, DryRunRow> $results in the order of the file
     *
     * @return array<int, list<int>> per position in the file of the rows to import, the writers it goes without
     */
    public static function importedRows(iterable $results, string $errorMode): array
    {
        $imported = [];
        $index = 0;
        foreach ($results as $result) {
            if ($errorMode === AdHocImportDryRunServiceInterface::SKIP_ROWS) {
                if (!$result->hasErrors()) {
                    $imported[$index] = [];
                }
            } elseif ($result->importsWithoutInvalidValues()) {
                $imported[$index] = $result->leftOut;
            }
            ++$index;
        }

        return $imported;
    }
}

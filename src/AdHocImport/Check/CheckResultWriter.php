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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunRecord;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidInputException;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;

/**
 * Takes a check's rows block by block into local files, one line per row, and counts them; nothing of a block stays in
 * memory but its counts.
 *
 * @internal
 */
final class CheckResultWriter
{
    /** @var resource */
    private $rows;

    /** @var resource */
    private $skipped;

    private int $rowCount = 0;

    private int $withErrors = 0;

    /** @var array<string, array{updated: int, created: int}> */
    private array $counts = [
        AdHocImportDryRunServiceInterface::SKIP_ROWS => ['updated' => 0, 'created' => 0],
        AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES => ['updated' => 0, 'created' => 0],
    ];

    /**
     * @param string $rowsPath the local file the rows go to, one JSON object per line
     * @param string $skippedPath the local file the rows with errors go to, with their cells
     *
     * @throws InvalidInputException if either file cannot be written
     */
    public function __construct(
        public readonly string $rowsPath,
        public readonly string $skippedPath,
    ) {
        $this->rows = self::open($rowsPath);
        $this->skipped = self::open($skippedPath);
    }

    /**
     * @param list<DryRunRow> $results the block's rows, in the order of its plan
     */
    public function add(ImportPlan $block, array $results): void
    {
        foreach ($results as $index => $result) {
            fwrite($this->rows, self::line($result->toArray()));
            ++$this->rowCount;
            $this->count($result);
            if ($result->hasErrors()) {
                ++$this->withErrors;
                fwrite($this->skipped, self::line($this->skippedRow($block, $index, $result)));
            }
        }
    }

    /**
     * @param ImportPlan $basis what the check went by, without rows
     */
    public function summary(ImportPlan $basis): CheckSummary
    {
        $plan = $basis->dryRun;

        return new CheckSummary(
            $basis->matchColumn,
            $plan->newObjectFolder,
            $basis->newObjectFolderId,
            $plan->targetFolder,
            array_map(static function (int $position) use ($plan): array {
                $field = $plan->writers[$position]->field();

                return ['key' => $field->key, 'language' => $field->language, 'label' => $field->label];
            }, $plan->shown),
            RunRecord::fieldsOf($plan),
            $basis->configuration,
            $this->rowCount,
            $this->withErrors,
            $this->counts,
            $basis->firstRowNumber
        );
    }

    /**
     * The rows with errors as the skipped rows' download reads them, a line each after one of the columns, written to
     * a local file without loading them.
     *
     * @param array<int|string, string> $columns label per data index
     */
    public function writeSkippedRows(array $columns, string $path): void
    {
        $out = self::open($path);

        try {
            fwrite($out, self::line(['columns' => array_values($columns)]));
            rewind($this->skipped);
            stream_copy_to_stream($this->skipped, $out);
        } finally {
            fclose($out);
        }
    }

    public function close(): void
    {
        if (is_resource($this->rows)) {
            fclose($this->rows);
        }
        if (is_resource($this->skipped)) {
            fclose($this->skipped);
        }
    }

    /**
     * @return array{row: int, values: list<string>, error: string, importsWithoutInvalidValues: bool}
     */
    private function skippedRow(ImportPlan $block, int $index, DryRunRow $result): array
    {
        $messages = array_unique(array_column($result->invalid, 'message'));

        return [
            'row' => $result->row,
            'values' => $block->cells($index),
            'error' => $result->error ?? implode('; ', $messages),
            'importsWithoutInvalidValues' => $result->importsWithoutInvalidValues(),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    private static function line(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR) . "\n";
    }

    private function count(DryRunRow $result): void
    {
        if ($result->action === null) {
            return;
        }
        $action = $result->action === DryRunRow::CREATE ? 'created' : 'updated';
        if (!$result->hasErrors()) {
            ++$this->counts[AdHocImportDryRunServiceInterface::SKIP_ROWS][$action];
        }
        if ($result->importsWithoutInvalidValues()) {
            ++$this->counts[AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES][$action];
        }
    }

    /**
     * @return resource
     *
     * @throws InvalidInputException
     */
    private static function open(string $path)
    {
        $handle = fopen($path, 'w+b');
        if ($handle === false) {
            throw new InvalidInputException(sprintf('Cannot write %s', $path));
        }

        return $handle;
    }
}

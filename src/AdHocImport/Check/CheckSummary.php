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

use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;

/**
 * What a finished check found about a file as a whole, and what a run of it keeps of its plan.
 *
 * @phpstan-type Field array{key: string|null, language: string|null, label: string}
 * @phpstan-type RunField array{key: string, language: string|null, storeKey: string|null, label: string}
 * @phpstan-type Counts array{updated: int, created: int}
 *
 * @internal
 */
final readonly class CheckSummary
{
    private const array ERROR_MODES = [
        AdHocImportDryRunServiceInterface::SKIP_ROWS,
        AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES,
    ];

    /**
     * @param list<Field> $fields the fields the preview shows
     * @param list<RunField> $runFields the fields a run lists its objects with
     * @param array{configuration: array<mixed>, mapping: array<int|string, mixed>}|null $configuration the Data
     *     Importer configuration mapped with, as it was checked
     * @param array<string, Counts> $counts per error mode, the rows its import updates and creates
     * @param int $firstRowNumber the number of the file's first row: a stored row's position is its number less this
     */
    public function __construct(
        public string $matchColumn,
        public string $newObjectsFolder,
        public int $newObjectsFolderId,
        public string $targetFolder,
        public array $fields,
        public array $runFields,
        public ?array $configuration,
        public int $rowCount,
        public int $withErrors,
        public array $counts,
        public int $firstRowNumber = 2,
    ) {
    }

    public function imported(string $errorMode): int
    {
        $counts = $this->counts[$errorMode] ?? ['updated' => 0, 'created' => 0];

        return $counts['updated'] + $counts['created'];
    }

    /**
     * @param array<mixed> $data what toArray() gave, read back from storage
     */
    public static function fromArray(array $data): self
    {
        $counts = [];
        foreach (self::ERROR_MODES as $mode) {
            $counts[$mode] = [
                'updated' => (int) ($data['counts'][$mode]['updated'] ?? 0),
                'created' => (int) ($data['counts'][$mode]['created'] ?? 0),
            ];
        }

        return new self(
            (string) ($data['matchColumn'] ?? ''),
            (string) ($data['newObjectsFolder'] ?? ''),
            (int) ($data['newObjectsFolderId'] ?? 0),
            (string) ($data['targetFolder'] ?? ''),
            is_array($data['fields'] ?? null) ? array_values($data['fields']) : [],
            is_array($data['runFields'] ?? null) ? array_values($data['runFields']) : [],
            is_array($data['configuration'] ?? null) ? $data['configuration'] : null,
            (int) ($data['rowCount'] ?? 0),
            (int) ($data['withErrors'] ?? 0),
            $counts,
            (int) ($data['firstRowNumber'] ?? 2)
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'matchColumn' => $this->matchColumn,
            'newObjectsFolder' => $this->newObjectsFolder,
            'newObjectsFolderId' => $this->newObjectsFolderId,
            'targetFolder' => $this->targetFolder,
            'fields' => $this->fields,
            'runFields' => $this->runFields,
            'configuration' => $this->configuration,
            'rowCount' => $this->rowCount,
            'withErrors' => $this->withErrors,
            'counts' => $this->counts,
            'firstRowNumber' => $this->firstRowNumber,
        ];
    }
}

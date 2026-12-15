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

namespace Pimcore\Bundle\DataImporterBundle\Schema;

use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

/**
 * @phpstan-import-type Field from AdHocImportDryRunResponse
 *
 * @phpstan-type ModeCounts array{updated: int, created: int, imported: int, skipped: int}
 *
 * @internal
 */
#[Schema(
    schema: 'BundleDataImporterAdHocImportCheckSummaryResponse',
    title: 'Bundle Data Importer Ad Hoc Import Check Summary Response',
    required: ['matchColumn', 'newObjectsFolder', 'fields', 'rowCount', 'withErrors', 'counts'],
    type: 'object'
)]
final readonly class AdHocImportCheckSummaryResponse
{
    /**
     * @param list<Field> $fields
     * @param array{skip: ModeCounts, values: ModeCounts} $counts
     */
    public function __construct(
        #[Property(description: 'How the column holding the match value is called', type: 'string', example: 'SKU')]
        private string $matchColumn,
        #[Property(description: 'Path of the folder new objects go to', type: 'string', example: '/Products')]
        private string $newObjectsFolder,
        #[Property(
            description: 'The fields the import writes and the preview shows, beside the field matched by',
            type: 'array',
            items: new Items(
                required: ['key', 'language', 'label'],
                properties: [
                    new Property(
                        property: 'key',
                        description: 'Key of the field; null for a target the preview cannot read',
                        type: 'string',
                        nullable: true
                    ),
                    new Property(
                        property: 'language',
                        description: 'Language of a localized field',
                        type: 'string',
                        nullable: true
                    ),
                    new Property(property: 'label', description: 'How the field is called', type: 'string'),
                ],
                type: 'object'
            )
        )]
        private array $fields,
        #[Property(description: 'The rows of the file', type: 'integer', example: 20000)]
        private int $rowCount,
        #[Property(description: 'The rows with an error or a value that cannot be imported', type: 'integer')]
        private int $withErrors,
        #[Property(
            description: 'Per error mode, skip (rows with errors are skipped) or values (imported without their '
                . 'invalid values), what the import does',
            required: ['skip', 'values'],
            properties: [
                new Property(
                    property: 'skip',
                    required: ['updated', 'created', 'imported', 'skipped'],
                    properties: [
                        new Property(property: 'updated', description: 'Objects it updates', type: 'integer'),
                        new Property(property: 'created', description: 'Objects it creates', type: 'integer'),
                        new Property(property: 'imported', description: 'Rows it imports', type: 'integer'),
                        new Property(property: 'skipped', description: 'Rows it skips', type: 'integer'),
                    ],
                    type: 'object'
                ),
                new Property(
                    property: 'values',
                    required: ['updated', 'created', 'imported', 'skipped'],
                    properties: [
                        new Property(property: 'updated', description: 'Objects it updates', type: 'integer'),
                        new Property(property: 'created', description: 'Objects it creates', type: 'integer'),
                        new Property(property: 'imported', description: 'Rows it imports', type: 'integer'),
                        new Property(property: 'skipped', description: 'Rows it skips', type: 'integer'),
                    ],
                    type: 'object'
                ),
            ],
            type: 'object'
        )]
        private array $counts,
    ) {
    }

    public function getMatchColumn(): string
    {
        return $this->matchColumn;
    }

    public function getNewObjectsFolder(): string
    {
        return $this->newObjectsFolder;
    }

    /**
     * @return list<Field>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function getRowCount(): int
    {
        return $this->rowCount;
    }

    public function getWithErrors(): int
    {
        return $this->withErrors;
    }

    /**
     * @return array{skip: ModeCounts, values: ModeCounts}
     */
    public function getCounts(): array
    {
        return $this->counts;
    }
}

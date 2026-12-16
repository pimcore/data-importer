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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\SettingsInput;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @phpstan-type StoredColumn array{column: string, field: string, transformationPipeline: list<mixed>}
 *
 * @internal
 */
#[Schema(
    schema: 'BundleDataImporterAdHocImportStoredValuesParameters',
    title: 'Bundle Data Importer Ad Hoc Import Stored Values Parameters',
    required: ['classId', 'columns'],
    type: 'object'
)]
final readonly class AdHocImportStoredValuesParameters
{
    // more columns than a file of the ad hoc import has
    private const int MAX_COLUMNS = 500;

    /**
     * @param list<mixed> $columns
     */
    public function __construct(
        #[Property(description: 'The ID of the data object class to import into', type: 'string', example: 'Product')]
        #[Assert\NotBlank]
        private string $classId,
        #[Property(
            description: 'The mapped columns, each with its field and its transformations',
            type: 'array',
            items: new Items(
                required: ['column', 'field', 'transformationPipeline'],
                properties: [
                    new Property(property: 'column', description: 'Data index of the column', type: 'string'),
                    new Property(property: 'field', description: 'Key of the field it goes into', type: 'string'),
                    new Property(
                        property: 'transformationPipeline',
                        description: 'The transformations of the column, in order',
                        type: 'array',
                        items: new Items(type: 'object')
                    ),
                ],
                type: 'object'
            )
        )]
        #[Assert\Count(max: self::MAX_COLUMNS)]
        private array $columns = [],
        #[Property(
            description: 'CSV: the delimiter; empty for the detected one',
            type: 'string',
            example: ';',
            nullable: true
        )]
        private ?string $delimiter = null,
        #[Property(description: 'CSV: the enclosure', type: 'string', example: '"', nullable: true)]
        private ?string $enclosure = null,
        #[Property(description: 'CSV: the escape character', type: 'string', example: '\\', nullable: true)]
        private ?string $escape = null,
        #[Property(description: 'Whether the first row holds the column names', type: 'boolean', example: true)]
        private bool $hasHeaderRow = true,
        #[Property(
            description: 'XLSX: the sheet; empty for the first one',
            type: 'string',
            example: 'Products',
            nullable: true
        )]
        private ?string $sheetName = null,
    ) {
    }

    public function getClassId(): string
    {
        return $this->classId;
    }

    /**
     * @return list<StoredColumn>
     */
    public function getColumns(): array
    {
        $columns = [];
        foreach ($this->columns as $entry) {
            $entry = is_array($entry) ? $entry : [];
            $pipeline = $entry['transformationPipeline'] ?? [];
            $columns[] = [
                'column' => is_scalar($entry['column'] ?? null) ? (string) $entry['column'] : '',
                'field' => is_string($entry['field'] ?? null) ? $entry['field'] : '',
                'transformationPipeline' => is_array($pipeline) ? array_values($pipeline) : [],
            ];
        }

        return $columns;
    }

    public function toSettingsInput(): SettingsInput
    {
        return new SettingsInput(
            $this->delimiter,
            $this->enclosure,
            $this->escape,
            $this->hasHeaderRow,
            $this->sheetName
        );
    }
}

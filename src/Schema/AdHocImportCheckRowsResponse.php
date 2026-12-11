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
 * @phpstan-import-type Row from AdHocImportDryRunResponse
 *
 * @internal
 */
#[Schema(
    schema: 'BundleDataImporterAdHocImportCheckRowsResponse',
    title: 'Bundle Data Importer Ad Hoc Import Check Rows Response',
    required: ['totalItems', 'items'],
    type: 'object'
)]
final readonly class AdHocImportCheckRowsResponse
{
    /**
     * @param list<Row> $items
     */
    public function __construct(
        #[Property(description: 'The rows the filter keeps, on all pages', type: 'integer', example: 20000)]
        private int $totalItems,
        #[Property(
            description: 'The rows on the page, in the order of the file',
            type: 'array',
            items: new Items(
                required: ['row', 'matchValue', 'action', 'error', 'values', 'invalid', 'blocked'],
                properties: [
                    new Property(
                        property: 'row',
                        description: 'Number of the row in the file, the header row counted',
                        type: 'integer'
                    ),
                    new Property(property: 'matchValue', description: 'The value matched by', type: 'string'),
                    new Property(
                        property: 'action',
                        description: 'update or create; null for a row that means no object and is skipped',
                        type: 'string',
                        enum: ['update', 'create'],
                        nullable: true
                    ),
                    new Property(
                        property: 'error',
                        description: 'Why the row means no object',
                        type: 'string',
                        nullable: true
                    ),
                    new Property(
                        property: 'values',
                        description: 'Per field, the value before and after the import',
                        type: 'array',
                        items: new Items(
                            required: ['old', 'new'],
                            properties: [
                                new Property(property: 'old', type: 'string', nullable: true),
                                new Property(property: 'new', type: 'string', nullable: true),
                            ],
                            type: 'object'
                        )
                    ),
                    new Property(
                        property: 'invalid',
                        description: 'The values that cannot go into their field; skipping the row or leaving the '
                            . 'field unchanged',
                        type: 'array',
                        items: new Items(
                            required: ['field', 'label', 'value', 'message'],
                            properties: [
                                new Property(
                                    property: 'field',
                                    description: 'Position of the field among fields; null for the field matched by',
                                    type: 'integer',
                                    nullable: true
                                ),
                                new Property(property: 'label', description: 'How the field is called', type: 'string'),
                                new Property(property: 'value', description: 'The value in the file', type: 'string'),
                                new Property(property: 'message', description: 'What is wrong', type: 'string'),
                            ],
                            type: 'object'
                        )
                    ),
                    new Property(
                        property: 'blocked',
                        description: 'A save would refuse the row even without its invalid values, so it is skipped '
                            . 'in either error mode',
                        type: 'boolean'
                    ),
                ],
                type: 'object'
            )
        )]
        private array $items,
    ) {
    }

    public function getTotalItems(): int
    {
        return $this->totalItems;
    }

    /**
     * @return list<Row>
     */
    public function getItems(): array
    {
        return $this->items;
    }
}

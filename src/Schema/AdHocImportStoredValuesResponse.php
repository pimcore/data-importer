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
 * @internal
 */
#[Schema(
    schema: 'BundleDataImporterAdHocImportStoredValuesResponse',
    title: 'Bundle Data Importer Ad Hoc Import Stored Values Response',
    required: ['items'],
    type: 'object'
)]
final readonly class AdHocImportStoredValuesResponse
{
    /**
     * @param list<AdHocImportTransformationResponse> $items
     */
    public function __construct(
        #[Property(
            description: 'Per column asked for, in its order: its values after its transformations and the conversion',
            type: 'array',
            items: new Items(ref: AdHocImportTransformationResponse::class)
        )]
        private array $items
    ) {
    }

    /**
     * @return list<AdHocImportTransformationResponse>
     */
    public function getItems(): array
    {
        return $this->items;
    }
}

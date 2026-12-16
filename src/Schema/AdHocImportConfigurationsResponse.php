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
 * @phpstan-type ImportConfiguration array{
 *     name: string,
 *     classId: string|null,
 *     className: string|null,
 *     matchBy: 'id'|'field'|'none'|null,
 *     matchField: string|null,
 *     matchFieldTitle: string|null,
 *     matchLanguage: string|null,
 *     matchColumn: string|null,
 *     newObjectsFolder: string|null,
 *     columns: list<string>,
 *     columnsBy: 'name'|'position',
 *     unusable: string|null,
 *     format: string|null,
 *     sheet: string|null,
 *     headerRow: bool,
 *     source: string|null,
 *     sourcePath: string|null,
 *     fieldCount: int,
 *     transformedCount: int,
 *     schedule: string|null
 * }
 *
 * @internal
 */
#[Schema(
    schema: 'BundleDataImporterAdHocImportConfigurationsResponse',
    title: 'Bundle Data Importer Ad Hoc Import Configurations Response',
    required: ['configurations'],
    type: 'object'
)]
final readonly class AdHocImportConfigurationsResponse
{
    /**
     * @param list<ImportConfiguration> $configurations
     */
    public function __construct(
        #[Property(
            description: 'The data object import configurations the user may read, by name',
            type: 'array',
            items: new Items(ref: AdHocImportConfigurationItem::class)
        )]
        private array $configurations,
    ) {
    }

    /**
     * @return list<ImportConfiguration>
     */
    public function getConfigurations(): array
    {
        return $this->configurations;
    }
}

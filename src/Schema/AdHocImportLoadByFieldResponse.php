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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\LoadByField;

/**
 * @phpstan-import-type LoadField from LoadByField
 *
 * @phpstan-type LoadClass array{id: string, name: string, fields: list<LoadField>}
 *
 * @internal
 */
#[Schema(
    schema: 'BundleDataImporterAdHocImportLoadByFieldResponse',
    title: 'Bundle Data Importer Ad Hoc Import Load By Field Response',
    required: ['classes', 'languages'],
    type: 'object'
)]
final readonly class AdHocImportLoadByFieldResponse
{
    /**
     * @param list<LoadClass> $classes
     * @param list<string> $languages
     */
    public function __construct(
        #[Property(
            description: 'The classes whose objects the field takes, with the fields to find an object by',
            type: 'array',
            items: new Items(
                required: ['id', 'name', 'fields'],
                properties: [
                    new Property(property: 'id', description: 'Class ID', type: 'string', example: 'MANU'),
                    new Property(property: 'name', description: 'Class name', type: 'string', example: 'Manufacturer'),
                    new Property(
                        property: 'fields',
                        description: 'The fields to find an object by',
                        type: 'array',
                        items: new Items(
                            required: ['key', 'title', 'localized'],
                            properties: [
                                new Property(property: 'key', type: 'string', example: 'name'),
                                new Property(property: 'title', type: 'string', example: 'Name'),
                                new Property(
                                    property: 'localized',
                                    description: 'The field holds a value per language',
                                    type: 'boolean',
                                    example: false
                                ),
                            ],
                            type: 'object'
                        )
                    ),
                ],
                type: 'object'
            )
        )]
        private array $classes,
        #[Property(
            description: 'The languages a localized field can be matched in',
            type: 'array',
            items: new Items(type: 'string', example: 'en')
        )]
        private array $languages,
    ) {
    }

    /**
     * @return list<LoadClass>
     */
    public function getClasses(): array
    {
        return $this->classes;
    }

    /**
     * @return list<string>
     */
    public function getLanguages(): array
    {
        return $this->languages;
    }
}

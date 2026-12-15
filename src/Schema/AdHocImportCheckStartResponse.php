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

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

/**
 * @internal
 */
#[Schema(
    schema: 'BundleDataImporterAdHocImportCheckStartResponse',
    title: 'Bundle Data Importer Ad Hoc Import Check Start Response',
    required: ['jobRunId'],
    type: 'object'
)]
final readonly class AdHocImportCheckStartResponse
{
    public function __construct(
        #[Property(
            description: 'The job run checking the file; the execution engine\'s abort endpoint cancels it',
            type: 'integer',
            example: 42
        )]
        private int $jobRunId,
    ) {
    }

    public function getJobRunId(): int
    {
        return $this->jobRunId;
    }
}

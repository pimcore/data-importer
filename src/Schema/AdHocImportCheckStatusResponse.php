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
    schema: 'BundleDataImporterAdHocImportCheckStatusResponse',
    title: 'Bundle Data Importer Ad Hoc Import Check Status Response',
    required: ['state', 'jobRunId', 'processedRows', 'totalRows', 'error'],
    type: 'object'
)]
final readonly class AdHocImportCheckStatusResponse
{
    public function __construct(
        #[Property(
            description: 'Whether the check is still going, has its result, failed or was cancelled',
            type: 'string',
            enum: ['running', 'done', 'failed', 'cancelled'],
            example: 'running'
        )]
        private string $state,
        #[Property(
            description: 'The job run checking the file; null for a check made in the request',
            type: 'integer',
            example: 42,
            nullable: true
        )]
        private ?int $jobRunId,
        #[Property(description: 'The rows checked so far', type: 'integer', example: 1500)]
        private int $processedRows,
        #[Property(
            description: 'The rows of the file; null until the check has read the file',
            type: 'integer',
            example: 20000,
            nullable: true
        )]
        private ?int $totalRows,
        #[Property(
            description: 'Why the check failed: what is wrong with the file or its mapping, or that it stopped '
                . 'unexpectedly',
            type: 'string',
            example: null,
            nullable: true
        )]
        private ?string $error = null,
    ) {
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getJobRunId(): ?int
    {
        return $this->jobRunId;
    }

    public function getProcessedRows(): int
    {
        return $this->processedRows;
    }

    public function getTotalRows(): ?int
    {
        return $this->totalRows;
    }

    public function getError(): ?string
    {
        return $this->error;
    }
}

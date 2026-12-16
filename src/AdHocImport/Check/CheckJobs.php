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

use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Model\Exception\NotFoundException;
use Pimcore\Model\User;

/**
 * The engine's job runs that check files: started, cancelled and read for their user only.
 *
 * @internal
 */
final readonly class CheckJobs
{
    public function __construct(
        private JobExecutionAgentInterface $agent,
        private JobRunRepositoryInterface $jobRuns,
    ) {
    }

    /**
     * @return int the job run's id
     */
    public function start(User $user, string $fileId, string $checkId, AdHocImportDryRunParameters $parameters): int
    {
        $job = new Job(
            CheckHandler::JOB_NAME,
            [new JobStep(CheckHandler::JOB_NAME, CheckMessage::class, '', [])],
            [new ElementDescriptor(CheckHandler::ELEMENT_TYPE, 0)],
            [
                CheckHandler::ENV_USER => $user->getId(),
                CheckHandler::ENV_FILE => $fileId,
                CheckHandler::ENV_CHECK => $checkId,
                CheckHandler::ENV_PARAMETERS => $parameters->toArray(),
            ]
        );

        return $this->agent->startJobExecution($job, $user->getId(), CheckHandler::CONTEXT)->getId();
    }

    /**
     * A job run still going or still queued is cancelled; one already ended is left alone.
     */
    public function cancelRunning(User $user, int $jobRunId): void
    {
        $state = $this->find($user, $jobRunId)?->getState();
        if ($state === JobRunStates::RUNNING || $state === JobRunStates::NOT_STARTED) {
            $this->agent->cancelJobRun($jobRunId);
        }
    }

    /**
     * Only the user's own job run: another's is not found.
     */
    public function find(User $user, int $jobRunId): ?JobRun
    {
        try {
            $jobRun = $this->jobRuns->getJobRunById($jobRunId, true);
        } catch (NotFoundException) {
            return null;
        }

        return $jobRun->getOwnerId() === $user->getId() ? $jobRun : null;
    }
}

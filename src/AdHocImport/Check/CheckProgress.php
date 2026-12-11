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

use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckStatusResponse;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Model\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * How a file's check stands: by its record, and by its user's job run while the record says it is still going.
 *
 * @internal
 */
final readonly class CheckProgress
{
    // what failed is logged; the user is not shown internals
    private const string ENDED_WITHOUT_RESULT = 'The check ended without a result.';

    public function __construct(
        private FileStore $files,
        private CheckJobs $jobs,
    ) {
    }

    /**
     * @throws NotFoundHttpException if the user has no check of such a file
     */
    public function status(User $user, string $fileId): AdHocImportCheckStatusResponse
    {
        $check = $this->files->findCheck($user->getId(), $fileId)
            ?? throw new NotFoundHttpException(sprintf('No check of file %s found', $fileId));
        if ($check->state !== CheckState::Running) {
            return $this->ended($check);
        }
        if ($check->jobRunId === null) {
            return new AdHocImportCheckStatusResponse(CheckStatus::Running->value, null, 0, null);
        }

        $jobRun = $this->jobs->find($user, $check->jobRunId);
        if ($jobRun?->getState() === JobRunStates::FINISHED) {
            // the check keeps its result before its run ends: read again, it has it, or it ended without one
            return $this->ended($this->endedCheck($user, $fileId, $check));
        }
        $context = $jobRun?->getContext() ?? [];
        $state = match ($jobRun?->getState()) {
            JobRunStates::RUNNING, JobRunStates::NOT_STARTED => CheckStatus::Running,
            JobRunStates::CANCELLED => CheckStatus::Cancelled,
            default => CheckStatus::Failed,
        };

        return new AdHocImportCheckStatusResponse(
            $state->value,
            $check->jobRunId,
            (int) ($context[CheckHandler::CONTEXT_PROCESSED] ?? 0),
            isset($context[CheckHandler::CONTEXT_TOTAL]) ? (int) $context[CheckHandler::CONTEXT_TOTAL] : null,
            $state === CheckStatus::Failed ? self::ENDED_WITHOUT_RESULT : null
        );
    }

    /**
     * The check as its run ended: with its result, or failed without one, as after a worker that died.
     */
    private function endedCheck(User $user, string $fileId, CheckRecord $check): CheckRecord
    {
        $now = $this->files->findCheck($user->getId(), $fileId);
        if ($now?->checkId === $check->checkId && $now->state !== CheckState::Running) {
            return $now;
        }

        return $check->failed(self::ENDED_WITHOUT_RESULT);
    }

    private function ended(CheckRecord $check): AdHocImportCheckStatusResponse
    {
        if ($check->state === CheckState::Done && $check->summary !== null) {
            $rows = $check->summary->rowCount;

            return new AdHocImportCheckStatusResponse(CheckStatus::Done->value, $check->jobRunId, $rows, $rows);
        }

        return new AdHocImportCheckStatusResponse(
            CheckStatus::Failed->value,
            $check->jobRunId,
            0,
            null,
            $check->error ?? self::ENDED_WITHOUT_RESULT
        );
    }
}

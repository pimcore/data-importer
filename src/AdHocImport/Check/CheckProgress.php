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

    // a block of 500 rows took about 15 s against 23,000 objects matched by a field without an index: a worker
    // silent for this long died, and its message is delivered again only after the transport's redelivery, an hour on
    private const int STALLED_AFTER_SECONDS = 300;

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
        if ($state === CheckStatus::Running && $check->stalled(time(), self::STALLED_AFTER_SECONDS)) {
            return $this->ended($this->stalledCheck($user, $fileId, $check));
        }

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
    private function endedCheck(
        User $user,
        string $fileId,
        CheckRecord $check,
        string $error = self::ENDED_WITHOUT_RESULT
    ): CheckRecord {
        $now = $this->files->findCheck($user->getId(), $fileId);
        if ($now?->checkId === $check->checkId && $now->state !== CheckState::Running) {
            return $now;
        }

        return $check->failed($error);
    }

    /**
     * Fails a check its worker stopped getting on with, as the worker's message would once delivered again: kept, so
     * the worker cannot overwrite it should it come back.
     */
    private function stalledCheck(User $user, string $fileId, CheckRecord $check): CheckRecord
    {
        $this->files->failCheck($user->getId(), $fileId, $check->checkId, CheckRunner::UNEXPECTED);

        // it may have ended just before
        return $this->endedCheck($user, $fileId, $check, CheckRunner::UNEXPECTED);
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

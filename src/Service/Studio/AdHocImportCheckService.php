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

namespace Pimcore\Bundle\DataImporterBundle\Service\Studio;

use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckHandler;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckMessage;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckStatus;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckSummary;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\StoredCheck;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckRowsResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckStartResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckStatusResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckSummaryResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\Traits\CurrentUserResolverTrait;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Model\Exception\NotFoundException;
use Pimcore\Model\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * @internal
 */
final readonly class AdHocImportCheckService implements AdHocImportCheckServiceInterface
{
    use CurrentUserResolverTrait;

    private const int MAX_PAGE_SIZE = 500;

    // what failed is in the job run's error log; the user is not shown internals
    private const string ENDED_WITHOUT_RESULT = 'The check ended without a result.';

    private const array ERROR_MODES = [
        AdHocImportDryRunServiceInterface::SKIP_ROWS,
        AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES,
    ];

    public function __construct(
        private SecurityServiceInterface $securityService, // NOSONAR php:S1068 read by CurrentUserResolverTrait
        private AdHocImportDryRunServiceInterface $dryRunService,
        private FileStore $files,
        private JobExecutionAgentInterface $agent,
        private JobRunRepositoryInterface $jobRuns,
    ) {
    }

    public function start(string $fileId, AdHocImportDryRunParameters $parameters): AdHocImportCheckStartResponse
    {
        $user = $this->resolveCurrentUser();
        $fingerprint = $this->dryRunService->fingerprint($fileId, $parameters, $user);
        $this->cancelRunning($user, $fileId);

        // recorded before the job starts: a worker that takes it at once must find it as the file's check
        $checkId = Uuid::v4()->toRfc4122();
        if (!$this->files->startCheck($user->getId(), $fileId, CheckRecord::running($checkId, $fingerprint))) {
            throw $this->fileNotFound($fileId);
        }

        $jobRun = $this->agent->startJobExecution(
            new Job(
                CheckHandler::JOB_NAME,
                [new JobStep(CheckHandler::JOB_NAME, CheckMessage::class, '', [])],
                [new ElementDescriptor(CheckHandler::ELEMENT_TYPE, 0)],
                [
                    CheckHandler::ENV_USER => $user->getId(),
                    CheckHandler::ENV_FILE => $fileId,
                    CheckHandler::ENV_CHECK => $checkId,
                    CheckHandler::ENV_PARAMETERS => $parameters->toArray(),
                ]
            ),
            $user->getId(),
            CheckHandler::CONTEXT
        );
        $this->files->attachJobRun($user->getId(), $fileId, $checkId, $jobRun->getId());

        return new AdHocImportCheckStartResponse($jobRun->getId());
    }

    public function status(string $fileId): AdHocImportCheckStatusResponse
    {
        $user = $this->resolveCurrentUser();
        $check = $this->files->findCheck($user->getId(), $fileId)
            ?? throw new NotFoundHttpException(sprintf('No check of file %s found', $fileId));

        if ($check->state === CheckState::Done && $check->summary !== null) {
            $rows = $check->summary->rowCount;

            return new AdHocImportCheckStatusResponse(CheckStatus::Done->value, $check->jobRunId, $rows, $rows);
        }
        if ($check->state === CheckState::Failed) {
            return new AdHocImportCheckStatusResponse(
                CheckStatus::Failed->value,
                $check->jobRunId,
                0,
                null,
                $check->error
            );
        }

        return $this->runningStatus($user, $check);
    }

    public function rows(string $fileId, bool $errorsOnly, int $page, int $pageSize): AdHocImportCheckRowsResponse
    {
        $user = $this->resolveCurrentUser();
        $this->finishedSummary($user, $fileId);
        $pageSize = max(1, min($pageSize, self::MAX_PAGE_SIZE));
        $from = (max(1, $page) - 1) * $pageSize;

        $total = 0;
        $items = [];
        foreach ($this->files->checkRows($user->getId(), $fileId) as $data) {
            $row = DryRunRow::fromArray($data);
            if ($errorsOnly && !$row->hasErrors()) {
                continue;
            }
            if ($total >= $from && count($items) < $pageSize) {
                $items[] = $this->shown($row);
            }
            ++$total;
        }

        return new AdHocImportCheckRowsResponse($total, $items);
    }

    public function summary(string $fileId): AdHocImportCheckSummaryResponse
    {
        $summary = $this->finishedSummary($this->resolveCurrentUser(), $fileId);
        $counts = [];
        foreach (self::ERROR_MODES as $mode) {
            $imported = $summary->imported($mode);
            $counts[$mode] = [
                'updated' => $summary->counts[$mode]['updated'] ?? 0,
                'created' => $summary->counts[$mode]['created'] ?? 0,
                'imported' => $imported,
                'skipped' => $summary->rowCount - $imported,
            ];
        }

        return new AdHocImportCheckSummaryResponse(
            $summary->matchColumn,
            $summary->newObjectsFolder,
            $summary->fields,
            $summary->rowCount,
            $summary->withErrors,
            $counts
        );
    }

    public function forRun(
        User $user,
        string $fileId,
        AdHocImportDryRunParameters $settings,
        string $errorMode
    ): StoredCheck {
        if (!in_array($errorMode, self::ERROR_MODES, true)) {
            throw new InvalidArgumentException(sprintf('Unknown error mode %s', $errorMode));
        }
        $fingerprint = $this->dryRunService->fingerprint($fileId, $settings, $user);
        $check = $this->files->findCheck($user->getId(), $fileId);
        // a run imports what its user saw checked: a check of other settings, or none, is no ground to import on
        if ($check?->state !== CheckState::Done || $check->summary === null || $check->fingerprint !== $fingerprint) {
            throw new InvalidArgumentException(sprintf(
                'File %s has no finished check with these settings; check it again.',
                $fileId
            ));
        }

        return new StoredCheck(
            $check->summary,
            StoredCheck::importedRows($this->storedRows($user, $fileId), $errorMode)
        );
    }

    /**
     * @return iterable<int, DryRunRow>
     */
    private function storedRows(User $user, string $fileId): iterable
    {
        foreach ($this->files->checkRows($user->getId(), $fileId) as $data) {
            yield DryRunRow::fromArray($data);
        }
    }

    private function runningStatus(User $user, CheckRecord $check): AdHocImportCheckStatusResponse
    {
        if ($check->jobRunId === null) {
            return new AdHocImportCheckStatusResponse(CheckStatus::Running->value, null, 0, null);
        }

        $jobRun = $this->jobRun($user, $check->jobRunId);
        $context = $jobRun?->getContext() ?? [];
        $processed = (int) ($context[CheckHandler::CONTEXT_PROCESSED] ?? 0);
        $total = isset($context[CheckHandler::CONTEXT_TOTAL]) ? (int) $context[CheckHandler::CONTEXT_TOTAL] : null;

        return match ($jobRun?->getState()) {
            JobRunStates::CANCELLED => new AdHocImportCheckStatusResponse(
                CheckStatus::Cancelled->value,
                $check->jobRunId,
                $processed,
                $total
            ),
            // the run ends just after the check keeps its result, which the next answer then gives
            JobRunStates::RUNNING,
            JobRunStates::NOT_STARTED,
            JobRunStates::FINISHED => new AdHocImportCheckStatusResponse(
                CheckStatus::Running->value,
                $check->jobRunId,
                $processed,
                $total
            ),
            default => new AdHocImportCheckStatusResponse(
                CheckStatus::Failed->value,
                $check->jobRunId,
                $processed,
                $total,
                self::ENDED_WITHOUT_RESULT
            ),
        };
    }

    /**
     * Only the user's own job run: another's is not found.
     */
    private function jobRun(User $user, int $jobRunId): ?JobRun
    {
        try {
            $jobRun = $this->jobRuns->getJobRunById($jobRunId, true);
        } catch (NotFoundException) {
            return null;
        }

        return $jobRun->getOwnerId() === $user->getId() ? $jobRun : null;
    }

    /**
     * A check still going is cancelled before the next one starts; one already ended is left alone.
     */
    private function cancelRunning(User $user, string $fileId): void
    {
        $check = $this->files->findCheck($user->getId(), $fileId);
        if ($check?->state !== CheckState::Running || $check->jobRunId === null) {
            return;
        }
        $jobRun = $this->jobRun($user, $check->jobRunId);
        if ($jobRun?->getState() === JobRunStates::RUNNING) {
            $this->agent->cancelJobRun($check->jobRunId);
        }
    }

    private function finishedSummary(User $user, string $fileId): CheckSummary
    {
        $check = $this->files->findCheck($user->getId(), $fileId);
        if ($check?->state !== CheckState::Done || $check->summary === null) {
            throw new NotFoundHttpException(sprintf('No finished check of file %s found', $fileId));
        }

        return $check->summary;
    }

    /**
     * @return array{
     *     row: int,
     *     matchValue: string,
     *     action: string|null,
     *     error: string|null,
     *     values: list<array{old: string|null, new: string|null}>,
     *     invalid: list<array{field: int|null, label: string, value: string, message: string}>,
     *     blocked: bool
     * }
     */
    private function shown(DryRunRow $row): array
    {
        $shown = $row->toArray();
        unset($shown['leftOut']);

        return $shown;
    }

    private function fileNotFound(string $fileId): NotFoundHttpException
    {
        return new NotFoundHttpException(sprintf('File %s not found', $fileId));
    }
}

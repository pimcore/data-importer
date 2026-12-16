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

use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckJobs;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckProgress;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\StoredCheck;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\StoredRows;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckRowsResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckStartResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckStatusResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckSummaryResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\Traits\CurrentUserResolverTrait;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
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

    private const array ERROR_MODES = [
        AdHocImportDryRunServiceInterface::SKIP_ROWS,
        AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES,
    ];

    public function __construct(
        private SecurityServiceInterface $securityService, // NOSONAR php:S1068 read by CurrentUserResolverTrait
        private AdHocImportDryRunServiceInterface $dryRunService,
        private FileStore $files,
        private CheckJobs $jobs,
        private CheckProgress $progress,
        private StoredRows $storedRows,
    ) {
    }

    public function start(string $fileId, AdHocImportDryRunParameters $parameters): AdHocImportCheckStartResponse
    {
        $user = $this->resolveCurrentUser();
        $fingerprint = $this->dryRunService->fingerprint($fileId, $parameters, $user);
        $earlier = $this->files->findCheck($user->getId(), $fileId);
        if ($earlier?->state === CheckState::Running && $earlier->jobRunId !== null) {
            $this->jobs->cancelRunning($user, $earlier->jobRunId);
        }

        // recorded before the job starts: a worker that takes it at once must find it as the file's check
        $checkId = Uuid::v4()->toRfc4122();
        if (!$this->files->startCheck($user->getId(), $fileId, CheckRecord::running($checkId, $fingerprint))) {
            throw new NotFoundHttpException(sprintf('File %s not found', $fileId));
        }

        $jobRunId = null;

        try {
            $jobRunId = $this->jobs->start($user, $fileId, $checkId, $parameters);
            $this->files->attachJobRun($user->getId(), $fileId, $checkId, $jobRunId);
        } catch (\Throwable $throwable) {
            $this->startFailed($user, $fileId, $checkId, $jobRunId);

            throw $throwable;
        }

        return new AdHocImportCheckStartResponse($jobRunId);
    }

    /**
     * Without its job the check would show running for good, and a job its check does not know runs for nothing.
     */
    private function startFailed(User $user, string $fileId, string $checkId, ?int $jobRunId): void
    {
        try {
            if ($jobRunId !== null) {
                $this->jobs->cancelRunning($user, $jobRunId);
            }
            $this->files->failCheck($user->getId(), $fileId, $checkId, CheckRunner::UNEXPECTED);
        } catch (\Throwable) { // NOSONAR php:S2221 the request reports what stopped the start, not this
            // the store that could not take the job cannot take the failure either
        }
    }

    public function status(string $fileId): AdHocImportCheckStatusResponse
    {
        return $this->progress->status($this->resolveCurrentUser(), $fileId);
    }

    public function rows(string $fileId, bool $errorsOnly, int $page, int $pageSize): AdHocImportCheckRowsResponse
    {
        $user = $this->resolveCurrentUser();
        $check = $this->finished($user, $fileId);
        $pageSize = max(1, min($pageSize, self::MAX_PAGE_SIZE));
        $from = (max(1, $page) - 1) * $pageSize;

        $total = 0;
        $items = [];
        foreach ($this->storedRows->of($user, $fileId, $check) as $row) {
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
        $summary = $this->finished($this->resolveCurrentUser(), $fileId)->summary
            ?? throw new NotFoundHttpException(sprintf('No finished check of file %s found', $fileId));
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
            throw StoredRows::checkAgain($fileId);
        }

        return $this->storedRows->forRun($user, $fileId, $check, $check->summary, $errorMode);
    }

    private function finished(User $user, string $fileId): CheckRecord
    {
        $check = $this->files->findCheck($user->getId(), $fileId);
        if ($check?->state !== CheckState::Done || $check->summary === null) {
            throw new NotFoundHttpException(sprintf('No finished check of file %s found', $fileId));
        }

        return $check;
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
}

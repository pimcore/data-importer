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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Run;

use Iterator;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\Processing\AdHocRowProcessorInterface;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\User;
use Psr\Log\LoggerInterface;

/**
 * Works off a run's queue items, one per row. The plan is built once per file and process, and the file read block by
 * block as the rows come, in its order: only the block of the row is in memory, its values converted. The outcome of
 * each row is kept in the run, so another worker can go on. A row that fails counts like any other, so a run always
 * ends.
 *
 * @internal
 */
final class RunProcessor implements AdHocRowProcessorInterface
{
    // as the check took the rows, so a value converts as it did there
    private const int BLOCK_SIZE = 500;

    private ?string $planFileId = null;

    // the plan without rows, null if it cannot be built
    private ?ImportPlan $plan = null;

    /** @var Iterator<int, ImportPlan>|null the file's blocks from the current one on */
    private ?Iterator $blocks = null;

    public function __construct(
        private readonly RunStoreInterface $runs,
        private readonly AdHocImportDryRunServiceInterface $dryRunService,
        private readonly FileStore $files,
        private readonly RowImporter $rowImporter,
        private readonly RowWriterInterface $writer,
        private readonly RunMessages $messages,
        private readonly RunNotifier $notifier,
        private readonly UserResolverInterface $userResolver,
        private readonly LoggerInterface $logger,
        private readonly ?BranchMergeInterface $branchMerge = null,
    ) {
    }

    public function processRow(string $queueName, int $userId, string $data): void
    {
        $fileId = RunRecord::fileIdOf($queueName);
        $run = $this->runs->find($userId, $fileId);
        if ($run === null || !$run->isRunning()) {
            return;
        }
        $item = json_decode($data, true);
        $index = is_array($item) ? (int) ($item['row'] ?? 0) : 0;
        $leftOut = is_array($item) && is_array($item['leftOut'] ?? null)
            ? array_map(intval(...), $item['leftOut'])
            : [];

        $user = $this->currentUser($userId);
        [$outcome, $block] = $this->rowOutcome($run, $user, $index, $leftOut);
        $plan = $this->planFileId === $run->fileId ? $this->plan : null;

        $run = $run->counted($outcome);
        $this->runs->save($run);
        if ($outcome->isFailure()) {
            $failure = new RowFailure(
                ($plan->firstRowNumber ?? 2) + $index,
                $outcome->matchValue,
                $outcome->action,
                (string) $outcome->message,
                $block === null ? [] : $block[0]->cells($block[1])
            );
            $this->attempt($run, function () use ($run, $failure): void {
                $this->runs->addFailure($run, $failure);
            });
        }

        if ($run->isComplete()) {
            $this->finish($run, $plan, $user);
        }
    }

    /**
     * A worker lives through many rows, and what the user may do can change meanwhile.
     */
    private function currentUser(int $userId): ?User
    {
        $this->forgetUser($userId);
        $user = $this->userResolver->getById($userId);
        foreach ($user?->getRoles() ?? [] as $roleId) {
            $this->forgetUser((int) $roleId);
        }

        return $user;
    }

    private function forgetUser(int $id): void
    {
        // not set to null: getById would take that for a user that does not exist
        $key = 'user_' . $id;
        if (RuntimeCache::isRegistered($key)) {
            RuntimeCache::getInstance()->offsetUnset($key);
        }
    }

    /**
     * @param list<int> $leftOut
     *
     * @return array{RowOutcome, array{ImportPlan, int}|null} the outcome, and the row's block and index in it
     */
    private function rowOutcome(RunRecord $run, ?User $user, int $index, array $leftOut): array
    {
        // a user deleted meanwhile: nobody is left to write as
        if (!$user instanceof User) {
            return [RowOutcome::failed('', null, ''), null];
        }

        // rights on objects stay with a deactivated account, so they do not stop it
        if (!$user->isActive()) {
            return [RowOutcome::failed('', null, $this->messages->cannotGoOn($user)), null];
        }

        $block = $this->blockOf($run, $user, $index);
        if ($block === null) {
            return [RowOutcome::failed('', null, $this->messages->cannotGoOn($user)), null];
        }

        try {
            return [$this->rowImporter->import($block[0], $user, $block[1], $leftOut, $run), $block];
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 one row must not end the run, whatever stops it
            // what the row importer does not expect, such as the database going away while it looks for the object
            $this->logFailure($run, $throwable);

            return [RowOutcome::failed('', null, $this->messages->cannotGoOn($user)), $block];
        }
    }

    /**
     * The block holding the row, read on from the current one: a row before it, as after a restart of the run's
     * rows, reads the file again from its start.
     *
     * @return array{ImportPlan, int}|null the block and the row's index in it; null if the file cannot give the row
     */
    private function blockOf(RunRecord $run, User $user, int $index): ?array
    {
        try {
            $behind = $this->blocks !== null && $this->blocks->valid() && $index < $this->blocks->key();
            if ($this->planFileId !== $run->fileId || $behind) {
                $this->planFile($run, $user);
            }
            while ($this->blocks !== null && $this->blocks->valid()) {
                $offset = $this->blocks->key();
                $block = $this->blocks->current();
                if ($index < $offset) {
                    return null;
                }
                if ($index < $offset + count($block->rows)) {
                    return [$block, $index - $offset];
                }
                $this->blocks->next();
            }
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 a block that cannot be read must not end the run
            // the file is gone or cannot give its rows: the rows after report that, and the run ends
            $this->logFailure($run, $throwable);
            $this->blocks = null;
        }

        return null;
    }

    private function planFile(RunRecord $run, User $user): void
    {
        $this->planFileId = $run->fileId;
        $this->plan = null;
        $this->blocks = null;

        try {
            $planned = $this->dryRunService->planForRun(
                $run->fileId,
                $run->type,
                AdHocImportDryRunParameters::fromArray($run->parameters),
                $run->configuration,
                $user,
                self::BLOCK_SIZE
            );
            $this->plan = $planned->basis;
            $this->blocks = $planned->blocks;
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 a plan that cannot be built must not end the run
            // the file or its folder is gone: every row of the run reports that, and the run ends
            $this->logFailure($run, $throwable);
        }
    }

    private function finish(RunRecord $run, ?ImportPlan $plan, ?User $user): void
    {
        $failures = [];
        $this->attempt($run, function () use ($run, &$failures): void {
            $failures = $this->runs->takeFailures($run);
        });
        $foundAtClose = [];
        $this->attempt($run, function () use ($run, &$foundAtClose): void {
            $foundAtClose = $this->writer->close($run);
        });
        foreach ($foundAtClose as $failure) {
            $run = $run->failedAtClose($failure);
        }
        $failures = [...$failures, ...$foundAtClose];
        if ($run->throughBranch() && $this->branchMerge !== null) {
            $this->forgetPlan();
            $this->endInBranch($run, $plan, $user, $failures);

            return;
        }

        if ($failures !== []) {
            $this->attempt($run, function () use ($run, $plan, $failures): void {
                $this->storeFailures($run, $plan, $failures);
            });
        }

        $run = $run->finished(time());
        $this->runs->save($run);
        $this->forgetPlan();

        $this->attempt($run, function () use ($run): void {
            $this->files->deleteUpload($run->userId, $run->fileId, $run->type);
        });
        if ($user instanceof User) {
            $this->attempt($run, function () use ($run, $failures, $user): void {
                $this->notifier->notify($run, $failures, $user);
            });
        }
    }

    private function forgetPlan(): void
    {
        $this->planFileId = null;
        $this->plan = null;
        $this->blocks = null;
    }

    /**
     * The rows are in the branch: it is merged, or the user decides. A step that fails still ends the run.
     *
     * @param list<RowFailure> $failures
     */
    private function endInBranch(RunRecord $run, ?ImportPlan $plan, ?User $user, array $failures): void
    {
        try {
            $this->branchMerge?->rowsWritten($run, $plan, $user, $failures);
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 a run always ends, whatever stops its merge
            $this->logFailure($run, $throwable);
            $run = $this->runs->find($run->userId, $run->fileId) ?? $run;
            if ($run->state === RunRecord::RUNNING) {
                $this->endUnmerged($run, $plan, $user, $failures);
            }
        }
    }

    /**
     * Nothing of the branch is saved: it is closed, and the run ends as one that saved nothing.
     *
     * @param list<RowFailure> $failures
     */
    private function endUnmerged(RunRecord $run, ?ImportPlan $plan, ?User $user, array $failures): void
    {
        if ($user instanceof User) {
            // the rows in the branch are not saved either: they stay in the failed rows, to be imported again
            $this->attempt($run, function () use ($run, $user, &$failures): void {
                $failures = $this->withRecordedRows($run, $failures, $this->messages->cannotGoOn($user));
            });
        }
        $this->attempt($run, function () use ($run, $user): void {
            if ($user instanceof User) {
                $this->branchMerge?->discard($run, $user);
            } else {
                $this->runs->forgetRecorded($run);
            }
        });
        if ($failures !== []) {
            $this->attempt($run, function () use ($run, $plan, $failures): void {
                $this->storeFailures($run, $plan, $failures);
            });
        }

        $run = $run->nothingSaved()
            ->withNotice($user instanceof User ? $this->messages->cannotGoOn($user) : null)
            ->finished(time());
        $this->attempt($run, function () use ($run): void {
            $this->runs->save($run);
        });
        $this->attempt($run, function () use ($run): void {
            $this->files->deleteUpload($run->userId, $run->fileId, $run->type);
        });
        if ($user instanceof User) {
            $this->attempt($run, function () use ($run, $failures, $user): void {
                $this->notifier->notify($run, $failures, $user);
            });
        }
    }

    /**
     * @param list<RowFailure> $failures
     *
     * @return list<RowFailure> one per row, by their row; a row that failed before the branch keeps its reason
     */
    private function withRecordedRows(RunRecord $run, array $failures, string $message): array
    {
        $byRow = [];
        foreach ($this->runs->recorded($run) as $row) {
            $byRow[$row->row] = $row->failure($message);
        }
        foreach ($failures as $failure) {
            $byRow[$failure->row] = $failure;
        }
        ksort($byRow);

        return array_values($byRow);
    }

    /**
     * @param list<RowFailure> $failures
     */
    private function storeFailures(RunRecord $run, ?ImportPlan $plan, array $failures): void
    {
        $this->files->storeFailedRows($run->userId, $run->fileId, (string) json_encode([
            'columns' => $plan === null ? [] : array_values($plan->columns),
            'rows' => array_map(static fn (RowFailure $failure): array => $failure->toArray(), $failures),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * What a run still has to record or tidy up: a step that fails is logged, so that the run ends all the same.
     *
     * @param callable(): void $step
     */
    private function attempt(RunRecord $run, callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 a run always ends, whatever stops one of its steps
            $this->logFailure($run, $throwable);
        }
    }

    private function logFailure(RunRecord $run, \Throwable $throwable): void
    {
        $this->logger->error(sprintf('Ad hoc import of %s: %s', $run->fileId, $throwable->getMessage()));
    }
}

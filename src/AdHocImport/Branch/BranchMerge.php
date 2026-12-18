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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Branch;

use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\BranchMergeInterface;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\CurrentUser;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\MergeFollowMessage;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RecordedRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RowFailure;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RowImporter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunMessages;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunStoreInterface;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\SearchIndexRefreshInterface;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\DataImporterBundle\Event\DataObject\PostSaveEvent;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Contracts\ChangeControl\BranchServiceInterface;
use Pimcore\Contracts\ChangeControl\ConflictPolicy;
use Pimcore\Contracts\ChangeControl\Exception\BranchNotFoundException;
use Pimcore\Contracts\ChangeControl\Exception\ChangeControlExceptionInterface;
use Pimcore\Contracts\ChangeControl\MergeMode;
use Pimcore\Contracts\ChangeControl\MergeProblem;
use Pimcore\Contracts\ChangeControl\MergeState;
use Pimcore\Contracts\ChangeControl\MergeStatus;
use Pimcore\Contracts\ChangeControl\ObjectRef;
use Pimcore\Model\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Merges a run's branch as the user who started it, at once when every row went in. Changed objects keep whether they
 * are published, new ones are published when the user chose so; the file wins over what changed on an object
 * meanwhile. What the merge cannot save is told per row of the file, in the import's own words.
 *
 * @internal
 */
final readonly class BranchMerge implements BranchMergeInterface // NOSONAR php:S1200 php:S1448 a merge's whole course
{
    // how often a worker looks how a merge goes
    private const int FOLLOW_DELAY_MS = 2000;

    // a merge that writes nothing for this long is given up: a run must not show as running for good
    private const int STALLED_AFTER_SECONDS = 1800;

    // a follow's lock lasts this long; it is extended once less than half of it is left
    private const float FOLLOW_LOCK_SECONDS = 300.0;

    // a merge's rows are read and their objects loaded this many at a time: a large run must fit a worker's memory
    private const int ROWS_BETWEEN_RELEASES = 200;

    public function __construct(
        private RunStoreInterface $runs,
        private FileStore $files,
        private RunMessages $messages,
        private MessageBusInterface $bus,
        private EventDispatcherInterface $eventDispatcher,
        private ConcreteObjectResolverInterface $objects,
        private CurrentUser $users,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
        private WorkerMemory $memory,
        private SearchIndexRefreshInterface $searchIndex,
        private ?BranchServiceInterface $branches = null,
    ) {
    }

    public function rowsWritten(RunRecord $run, ?ImportPlan $plan, ?User $user, array $failures): void
    {
        if ($plan !== null) {
            $run = $run->withColumns(array_values($plan->columns));
        }

        if (!$user instanceof User) {
            // nobody is left to merge as
            $this->finish($run, $failures);

            return;
        }

        if ($failures !== []) {
            $this->waitForDecision($run, $failures);

            return;
        }

        if ($run->updated + $run->created === 0) {
            // nothing went into the branch
            $this->discard($run, $user);
            $this->finish($run, []);

            return;
        }

        $this->startMerge($run, $user);
    }

    public function follow(int $userId, string $fileId): void
    {
        // a worker and the maintenance may both look: only one goes on with what the merge came to
        $lock = $this->lockFactory->createLock(
            sprintf('data_importer_ad_hoc_merge_%d_%s', $userId, $fileId),
            self::FOLLOW_LOCK_SECONDS
        );
        if (!$lock->acquire()) {
            return;
        }

        try {
            $this->followLocked($userId, $fileId, $lock);
        } finally {
            $lock->release();
        }
    }

    private function followLocked(int $userId, string $fileId, LockInterface $lock): void
    {
        $run = $this->runs->find($userId, $fileId);
        if ($run === null || $run->state !== RunRecord::MERGING) {
            return;
        }

        // a worker follows for long: the user's roles are read again, not taken from an earlier follow
        $user = $this->users->get($userId);
        if (!$user instanceof User) {
            $this->finish($run, $this->storedFailures($run));

            return;
        }

        $status = $this->branches()->mergeStatus(
            BranchRowWriter::branchOf($run),
            BranchRowWriter::context($run),
            $user
        );
        if ($status === null) {
            $this->failRemaining($run, $this->messages->mergeInterrupted($user), $lock);

            return;
        }

        $this->apply($run, $status, $user, $lock);
    }

    public function mergeLeavingOut(RunRecord $run, User $user): RunRecord
    {
        if (!$run->isWaitingForDecision()) {
            throw new \LogicException(sprintf('The import of %s waits for no decision.', $run->fileId));
        }

        $failed = array_flip(array_map(
            static fn (RowFailure $failure): int => $failure->row,
            $this->storedFailures($run)
        ));
        // read one at a time: only the objects of the rows left out are kept
        $recorded = 0;
        $leftOut = [];
        foreach ($this->runs->eachRecorded($run) as $row) {
            ++$recorded;
            if (isset($failed[$row->row])) {
                $leftOut[$row->row] = self::refOf($row);
            }
        }
        if ($recorded === 0 && $run->updated + $run->created > 0) {
            // the rows in the branch are no longer known: none of them can be merged, so none of them is saved
            $this->discard($run, $user);

            return $this->finish(
                $run->nothingSaved()->withNotice($this->messages->cannotGoOn($user)),
                $this->storedFailures($run)
            );
        }

        if ($leftOut !== []) {
            $this->branches()->takeOut(
                BranchRowWriter::branchOf($run),
                BranchRowWriter::context($run),
                $user,
                array_values($leftOut)
            );
            $this->runs->removeRecorded($run, array_keys($leftOut));
        }

        $run = $run->withNotice(null);
        if ($recorded === count($leftOut)) {
            $this->discard($run, $user);

            return $this->finish($run, $this->storedFailures($run));
        }

        return $this->startMerge($run, $user);
    }

    public function discard(RunRecord $run, User $user): void
    {
        $this->closeBranch($run, $user);
        $this->runs->forgetRecorded($run);
    }

    private function closeBranch(RunRecord $run, User $user): void
    {
        try {
            $this->branches()->discard(BranchRowWriter::branchOf($run), BranchRowWriter::context($run), $user);
        } catch (BranchNotFoundException) {
            // gone already: nothing is left to close
        }
    }

    private function closeBranchLogged(RunRecord $run, User $user): void
    {
        try {
            $this->closeBranch($run, $user);
        } catch (ChangeControlExceptionInterface $notClosed) {
            $this->log($run, $notClosed->getMessage());
        }
    }

    private function startMerge(RunRecord $run, User $user): RunRecord
    {
        try {
            $status = $this->branches()->merge(
                BranchRowWriter::branchOf($run),
                BranchRowWriter::context($run),
                $user,
                // objects that exist keep whether they are published either way
                ($run->parameters['publishNewObjects'] ?? false) === true
                    ? MergeMode::SaveAndPublishNew
                    : MergeMode::Save,
                ConflictPolicy::BranchWins
            );
        } catch (ChangeControlExceptionInterface $exception) {
            $this->log($run, $exception->getMessage());
            $this->closeBranchLogged($run, $user);

            return $this->failRemaining($run, $this->messages->mergeProblem('other', null, $user));
        }

        return $this->apply($run, $status, $user);
    }

    /**
     * @param LockInterface|null $following the follow's lock, kept while the rows of a large merge are gone through
     */
    private function apply(RunRecord $run, MergeStatus $status, User $user, ?LockInterface $following = null): RunRecord
    {
        return match ($status->state) {
            MergeState::Running => $this->goingOn($run, $status, $user, $following),
            MergeState::Refused => $this->refused($run, $status, $user, $following),
            MergeState::Merged, MergeState::Partial => $this->merged($run, $status, $user, $following),
        };
    }

    private function goingOn(RunRecord $run, MergeStatus $status, User $user, ?LockInterface $following): RunRecord
    {
        $now = time();
        $run = $run->merging($status->total, $status->done, $now);
        if ($run->stalled($now, self::STALLED_AFTER_SECONDS)) {
            $timedOut = $this->messages->mergeTimedOut($user);

            return $this->failRemaining($run->withNotice($timedOut), $timedOut, $following);
        }

        $this->runs->save($run);

        try {
            $this->bus->dispatch(
                new MergeFollowMessage($run->userId, $run->fileId),
                [new DelayStamp(self::FOLLOW_DELAY_MS)]
            );
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 the run stays merging; the merge goes on without it
            $this->log($run, $throwable->getMessage());
        }

        return $run;
    }

    /**
     * Nothing was written and the branch is open: the rows that cannot be saved wait for the user's decision.
     */
    private function refused(RunRecord $run, MergeStatus $status, User $user, ?LockInterface $following): RunRecord
    {
        [$messages, $notice] = $this->rowProblems($run, $status->problems, $user);
        if ($messages === []) {
            // no row to leave out: merging again would be refused the same way
            $notice ??= $this->messages->mergeProblem('other', null, $user);
            $this->closeBranchLogged($run, $user);

            return $this->failRemaining($run->withNotice($notice), $notice, $following);
        }

        $failures = $this->storedFailures($run);
        foreach ($this->runs->eachRecorded($run) as $row) {
            self::keepFollowing($following);
            if (isset($messages[$row->row])) {
                $run = $run->failedAfterWrite($row->action);
                $failures[] = $row->failure($messages[$row->row]);
            }
        }

        return $this->waitForDecision($run->withNotice($notice), $failures);
    }

    /**
     * What was written stays and the branch is closed; a row whose object the merge did not get to is not saved.
     * A row the merge did not cover at all held no change, as on an unchanged import again: it counts as saved.
     */
    private function merged(RunRecord $run, MergeStatus $status, User $user, ?LockInterface $following): RunRecord
    {
        [$messages, $notice] = $this->rowProblems($run, $status->problems, $user);
        $saved = self::keyed([...$status->written, ...$status->leftOut]);
        // the total counts the objects that failed too: only when each is accounted for, the merge got to every one
        $coveredAll = $status->total === count($status->written) + count($status->leftOut)
            + self::failedCount($status->problems, $saved);
        $written = self::keyed($status->written);
        $idsByToken = self::idsByToken($status);

        $failures = $this->storedFailures($run);
        $updated = [];
        $created = [];
        $seen = 0;
        foreach ($this->runs->eachRecorded($run) as $row) {
            self::keepFollowing($following);
            if (++$seen % self::ROWS_BETWEEN_RELEASES === 0) {
                $this->memory->release();
            }
            if (isset($saved[self::keyOf($row)]) || ($coveredAll && !isset($messages[$row->row]))) {
                if ($row->token === null) {
                    $updated[(int) $row->objectId] = true;
                } elseif (isset($idsByToken[$row->token])) {
                    // only the merge gave a new object its id
                    $created[$idsByToken[$row->token]] = true;
                }
                $this->afterSave($run, ($written[self::keyOf($row)] ?? null)?->id, $row);

                continue;
            }
            $run = $run->failedAfterWrite($row->action);
            $failures[] = $row->failure($messages[$row->row] ?? $this->messages->mergeInterrupted($user));
        }

        $run = $run->withObjects(array_keys($updated), array_keys($created));

        return $this->finish($run->withNotice($notice), $failures);
    }

    /**
     * Without its lock the maintenance would take the follow up meanwhile and end the run a second time; the lock's
     * own clock tells when to extend it, so rows that take long keep it as well as many quick ones.
     */
    private static function keepFollowing(?LockInterface $following): void
    {
        $left = $following?->getRemainingLifetime();
        if ($left !== null && $left < self::FOLLOW_LOCK_SECONDS / 2) {
            $following->refresh();
        }
    }

    /**
     * Every row still in the branch fails with the same reason, and the run ends.
     * No merge wrote anything, so no object counts as saved by the run.
     */
    private function failRemaining(
        RunRecord $run,
        string $message,
        ?LockInterface $following = null
    ): RunRecord {
        $run = $run->withObjects([], []);
        $failures = $this->storedFailures($run);
        foreach ($this->runs->eachRecorded($run) as $row) {
            self::keepFollowing($following);
            $run = $run->failedAfterWrite($row->action);
            $failures[] = $row->failure($message);
        }

        return $this->finish($run, $failures);
    }

    /**
     * @param list<RowFailure> $failures
     */
    private function waitForDecision(RunRecord $run, array $failures): RunRecord
    {
        $failures = self::byRow($failures);
        $this->storeFailures($run, $failures);
        $run = $run->waitingForDecision(time());
        $this->runs->save($run);

        return $run;
    }

    /**
     * @param list<RowFailure> $failures
     */
    private function finish(RunRecord $run, array $failures): RunRecord
    {
        $failures = self::byRow($failures);
        if ($failures !== []) {
            $this->storeFailures($run, $failures);
        }
        $this->searchIndex->refresh($run);
        $run = $run->finished(time());
        $this->runs->save($run);
        $this->runs->forgetRecorded($run);

        try {
            $this->files->deleteUpload($run->userId, $run->fileId, $run->type);
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 the run has ended, whatever keeps its file
            $this->log($run, $throwable->getMessage());
        }

        return $run;
    }

    /**
     * The events of an import for a row whose object the merge wrote: a listener's failure does not undo the merge.
     *
     * @param int|null $objectId the object written; null for one the merge left out or named no id for
     */
    private function afterSave(RunRecord $run, ?int $objectId, RecordedRow $row): void
    {
        if ($objectId === null) {
            return;
        }

        try {
            $object = $this->objects->getById($objectId, ['force' => true]);
            if ($object !== null) {
                $this->eventDispatcher->dispatch(new PostSaveEvent(RowImporter::CONFIG_NAME, $row->data, $object));
            }
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 the object is saved, whatever a listener does after that
            $this->log(
                $run,
                sprintf(
                    'a listener failed after object %d was saved: %s',
                    $objectId,
                    $throwable->getMessage()
                )
            );
        }
    }

    /**
     * The import's words for each problem, by the row of the file it is about; a problem no row shows is a notice.
     *
     * @param list<MergeProblem> $problems
     *
     * @return array{0: array<int, string>, 1: string|null} per row number, why it cannot be saved; and the notice
     */
    private function rowProblems(RunRecord $run, array $problems, User $user): array
    {
        $rowsByKey = $this->problemRows($run, $problems);
        $messages = [];
        $notices = [];
        foreach ($problems as $problem) {
            $this->log(
                $run,
                sprintf(
                    'merge problem %s%s: %s',
                    $problem->code->value,
                    $problem->field === null ? '' : ' at ' . $problem->field,
                    $problem->reason
                )
            );
            $rows = [];
            foreach ($problem->object === null ? [] : self::keysOf($problem->object) as $key) {
                $rows = [...$rows, ...($rowsByKey[$key] ?? [])];
            }
            if ($rows === []) {
                $notices[$problem->code->value] = $this->messages->mergeNotice($problem->code->value, $user);

                continue;
            }
            foreach ($rows as $row) {
                $messages[$row->row] ??= $this->messages->mergeProblem($problem->code->value, $row, $user);
            }
        }

        return [$messages, $notices === [] ? null : implode("\n", $notices)];
    }

    /**
     * @return list<RowFailure>
     */
    private function storedFailures(RunRecord $run): array
    {
        $stored = $this->files->readFailedRows($run->userId, $run->fileId);
        $failed = $stored === null ? null : json_decode($stored, true);
        if (!is_array($failed) || !is_array($failed['rows'] ?? null)) {
            return [];
        }

        return array_values(array_map(RowFailure::fromArray(...), $failed['rows']));
    }

    /**
     * @param list<RowFailure> $failures
     */
    private function storeFailures(RunRecord $run, array $failures): void
    {
        $this->files->storeFailedRows(
            $run->userId,
            $run->fileId,
            (string) json_encode(
                [
                    'columns' => $run->columns,
                    'rows' => array_map(static fn (RowFailure $failure): array => $failure->toArray(), $failures),
                ],
                JSON_THROW_ON_ERROR
            )
        );
    }

    /**
     * @param list<RowFailure> $failures
     *
     * @return list<RowFailure> one per row, the later one kept, by their row
     */
    private static function byRow(array $failures): array
    {
        $byRow = [];
        foreach ($failures as $failure) {
            $byRow[$failure->row] = $failure;
        }
        ksort($byRow);

        return array_values($byRow);
    }

    /**
     * The rows a problem names, by their key: only those are held, not every row of the run.
     *
     * @param list<MergeProblem> $problems
     *
     * @return array<string, list<RecordedRow>>
     */
    private function problemRows(RunRecord $run, array $problems): array
    {
        $named = self::keyed(array_values(array_filter(array_map(
            static fn (MergeProblem $problem): ?ObjectRef => $problem->object,
            $problems
        ))));
        $rowsByKey = [];
        foreach ($named === [] ? [] : $this->runs->eachRecorded($run) as $row) {
            if (isset($named[self::keyOf($row)])) {
                $rowsByKey[self::keyOf($row)][] = $row;
            }
        }

        return $rowsByKey;
    }

    /**
     * @param list<ObjectRef> $objects
     *
     * @return array<string, ObjectRef> each object by every key it is known by
     */
    private static function keyed(array $objects): array
    {
        $keyed = [];
        foreach ($objects as $object) {
            foreach (self::keysOf($object) as $key) {
                $keyed[$key] = $object;
            }
        }

        return $keyed;
    }

    /**
     * The objects that failed and were neither written nor left out: the total counts them too.
     *
     * @param list<MergeProblem> $problems
     * @param array<string, ObjectRef> $saved
     */
    private static function failedCount(array $problems, array $saved): int
    {
        $failed = [];
        foreach ($problems as $problem) {
            $keys = $problem->object === null ? [] : self::keysOf($problem->object);
            if ($keys !== [] && array_intersect_key($saved, array_flip($keys)) === []) {
                $failed[implode(' ', $keys)] = true;
            }
        }

        return count($failed);
    }

    /**
     * @return array<string, int> the id the merge gave each new object, by its token
     */
    private static function idsByToken(MergeStatus $status): array
    {
        $idsByToken = [];
        foreach ([...$status->written, ...$status->leftOut] as $object) {
            if ($object->token !== null && $object->id !== null) {
                $idsByToken[$object->token] = $object->id;
            }
        }

        return $idsByToken;
    }

    private static function refOf(RecordedRow $row): ObjectRef
    {
        return $row->token !== null ? ObjectRef::token($row->token) : ObjectRef::of((int) $row->objectId);
    }

    private static function keyOf(RecordedRow $row): string
    {
        return $row->token !== null ? 'token:' . $row->token : 'id:' . $row->objectId;
    }

    /**
     * @return list<string> a created object is known by its token and its new id
     */
    private static function keysOf(ObjectRef $object): array
    {
        return array_values(array_filter([
            $object->token === null ? null : 'token:' . $object->token,
            $object->id === null ? null : 'id:' . $object->id,
        ]));
    }

    private function branches(): BranchServiceInterface
    {
        return $this->branches ?? throw new \LogicException('Change Control is not installed.');
    }

    private function log(RunRecord $run, string $message): void
    {
        $this->logger->error(sprintf('Ad hoc import of %s: %s', $run->fileId, $message));
    }
}

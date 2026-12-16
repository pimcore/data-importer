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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport;

use Generator;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use LogicException;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckClaim;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\UnreadableCheckException;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunStoreInterface;
use Pimcore\Helper\TemporaryFileHelperTrait;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Uploaded files until their import ran, the last check of each and the rows it would skip, each reachable only by the
 * user who uploaded it.
 *
 * @internal
 */
final class FileStore // NOSONAR php:S1448 every file of a user goes through one lock and one path scheme
{
    use TemporaryFileHelperTrait;

    // a dialog closed without its Cancel (browser closed, session ended) leaves its file behind
    private const int ABANDONED_AFTER_SECONDS = 86400;

    private const string SKIPPED_ROWS_SUFFIX = '.skipped.json';

    private const string FAILED_ROWS_SUFFIX = '.failed.json';

    private const string CHECK_SUFFIX = '.check.json';

    private const string CHECK_ROWS_SUFFIX = '.check.jsonl';

    private const string PARTIAL_SUFFIX = '.partial';

    public function __construct(
        private readonly FilesystemOperator $pimcoreDataImporterAdHocStorage,
        private readonly LockFactory $lockFactory,
        private readonly ?RunStoreInterface $runs = null,
    ) {
    }

    /**
     * @return string the id of the stored file
     */
    public function store(int $userId, FileType $type, string $sourcePath): string
    {
        $this->removeAbandoned($userId);

        $fileId = Uuid::v4()->toRfc4122();
        $source = fopen($sourcePath, 'rb');

        try {
            $this->pimcoreDataImporterAdHocStorage->writeStream($this->path($userId, $fileId, $type), $source);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }

        return $fileId;
    }

    public function findType(int $userId, string $fileId): ?FileType
    {
        if (!Uuid::isValid($fileId)) {
            return null;
        }

        foreach (FileType::cases() as $type) {
            if ($this->pimcoreDataImporterAdHocStorage->fileExists($this->path($userId, $fileId, $type))) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @return string a local path with the file's extension, which the spreadsheet reader goes by
     */
    public function localPath(int $userId, string $fileId, FileType $type): string
    {
        return self::getLocalFileFromStream(
            $this->pimcoreDataImporterAdHocStorage->readStream($this->path($userId, $fileId, $type))
        );
    }

    /**
     * Deletes the file and the skipped rows of its last dry run.
     */
    public function delete(int $userId, string $fileId, FileType $type): void
    {
        $lock = $this->lock($userId, $fileId);

        try {
            $this->pimcoreDataImporterAdHocStorage->delete($this->path($userId, $fileId, $type));
            $this->pimcoreDataImporterAdHocStorage->delete($this->skippedRowsPath($userId, $fileId));
            $this->deleteCheck($userId, $fileId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Deletes the upload and its check, when its run ended: what the result offers for download stays.
     */
    public function deleteUpload(int $userId, string $fileId, FileType $type): void
    {
        $lock = $this->lock($userId, $fileId);

        try {
            $this->pimcoreDataImporterAdHocStorage->delete($this->path($userId, $fileId, $type));
            $this->deleteCheck($userId, $fileId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Deletes what a finished run left for download.
     */
    public function deleteRunOutput(int $userId, string $fileId): void
    {
        $lock = $this->lock($userId, $fileId);

        try {
            $this->pimcoreDataImporterAdHocStorage->delete($this->skippedRowsPath($userId, $fileId));
            $this->pimcoreDataImporterAdHocStorage->delete($this->failedRowsPath($userId, $fileId));
        } finally {
            $lock->release();
        }
    }

    public function storeFailedRows(int $userId, string $fileId, string $content): void
    {
        $this->pimcoreDataImporterAdHocStorage->write($this->failedRowsPath($userId, $fileId), $content);
    }

    public function readFailedRows(int $userId, string $fileId): ?string
    {
        $path = $this->failedRowsPath($userId, $fileId);
        if (!Uuid::isValid($fileId) || !$this->pimcoreDataImporterAdHocStorage->fileExists($path)) {
            return null;
        }

        return $this->pimcoreDataImporterAdHocStorage->read($path);
    }

    /**
     * Keeps the rows the last dry run of a file would skip, replacing those of an earlier one, until the file is
     * deleted or abandoned. A dry run still going when its file is deleted keeps nothing.
     */
    public function storeSkippedRows(int $userId, string $fileId, string $content): void
    {
        $lock = $this->lock($userId, $fileId);

        try {
            if ($this->findType($userId, $fileId) !== null) {
                $this->pimcoreDataImporterAdHocStorage->write($this->skippedRowsPath($userId, $fileId), $content);
            }
        } finally {
            $lock->release();
        }
    }

    public function readSkippedRows(int $userId, string $fileId): ?string
    {
        $path = $this->skippedRowsPath($userId, $fileId);
        if (!Uuid::isValid($fileId) || !$this->pimcoreDataImporterAdHocStorage->fileExists($path)) {
            return null;
        }

        return $this->pimcoreDataImporterAdHocStorage->read($path);
    }

    /**
     * Makes this the file's check, replacing an earlier one: what that one still finds is dropped, and so are its rows
     * and the rows it would skip.
     *
     * @return bool false if the upload is gone
     */
    public function startCheck(int $userId, string $fileId, CheckRecord $record): bool
    {
        $lock = $this->lock($userId, $fileId);

        try {
            if ($this->findType($userId, $fileId) === null) {
                return false;
            }
            $this->deleteCheckRows($userId, $fileId);
            $this->pimcoreDataImporterAdHocStorage->delete($this->skippedRowsPath($userId, $fileId));
            $this->writeCheck($userId, $fileId, $record);

            return true;
        } finally {
            $lock->release();
        }
    }

    public function attachJobRun(int $userId, string $fileId, string $checkId, int $jobRunId): void
    {
        $this->replaceCheck(
            $userId,
            $fileId,
            $checkId,
            static fn (CheckRecord $current): CheckRecord => $current->withJobRun($jobRunId),
            // a worker quicker than the request may have ended it already
            true
        );
    }

    /**
     * A worker takes the check once: a message delivered again after its worker died finds it taken.
     */
    public function claimCheck(int $userId, string $fileId, string $checkId): CheckClaim
    {
        $lock = $this->lock($userId, $fileId);

        try {
            $current = $this->findCheck($userId, $fileId);
            if ($current?->checkId !== $checkId || $this->findType($userId, $fileId) === null) {
                return CheckClaim::Replaced;
            }
            if ($current->started) {
                return CheckClaim::ClaimedBefore;
            }
            $this->writeCheck($userId, $fileId, $current->asStarted(time()));

            return CheckClaim::Claimed;
        } finally {
            $lock->release();
        }
    }

    /**
     * Keeps a finished check with its rows, and the rows it would skip for download, unless a later check replaced it
     * or the upload is gone.
     *
     * @param string $rowsPath a local file of the rows, one JSON object per line
     * @param string $skippedPath a local file of the skipped rows, as skippedRows() reads them
     */
    public function finishCheck(
        int $userId,
        string $fileId,
        CheckRecord $done,
        string $rowsPath,
        string $skippedPath
    ): bool {
        $summary = $done->summary ?? throw new LogicException('A finished check has a summary.');

        return $this->replaceCheck(
            $userId,
            $fileId,
            $done->checkId,
            function (CheckRecord $current) use ($userId, $fileId, $done, $summary, $rowsPath, $skippedPath) {
                $this->writeLocal($this->checkRowsPath($userId, $fileId, $current->checkId), $rowsPath);
                $this->writeLocal($this->skippedRowsPath($userId, $fileId), $skippedPath);

                // the fingerprint of what the check found, which can differ from what it was started with
                return new CheckRecord(
                    $current->checkId,
                    $done->fingerprint,
                    CheckState::Done,
                    $current->jobRunId,
                    null,
                    $summary,
                    $current->started,
                    $current->movedAt
                );
            }
        );
    }

    /**
     * Tells the check's worker got on, unless the check is no longer the running one: replaced, or failed meanwhile.
     */
    public function checkMoved(int $userId, string $fileId, string $checkId, int $time): bool
    {
        return $this->replaceCheck(
            $userId,
            $fileId,
            $checkId,
            static fn (CheckRecord $current): CheckRecord => $current->movedOn($time)
        );
    }

    public function failCheck(int $userId, string $fileId, string $checkId, string $error): bool
    {
        return $this->replaceCheck(
            $userId,
            $fileId,
            $checkId,
            fn (CheckRecord $current): CheckRecord => $this->failedCheck($userId, $fileId, $current, $error)
        );
    }

    /**
     * failCheck() for a check found stalled, only while it has not got on since it was found so: its worker tells it
     * between the rows of a block.
     *
     * @param CheckRecord $seen the check as it was found stalled
     */
    public function failStalledCheck(int $userId, string $fileId, CheckRecord $seen, string $error): bool
    {
        return $this->replaceCheck(
            $userId,
            $fileId,
            $seen->checkId,
            fn (CheckRecord $current): ?CheckRecord => $current->movedAt === $seen->movedAt
                ? $this->failedCheck($userId, $fileId, $current, $error)
                : null
        );
    }

    private function failedCheck(int $userId, string $fileId, CheckRecord $current, string $error): CheckRecord
    {
        $this->pimcoreDataImporterAdHocStorage->delete($this->skippedRowsPath($userId, $fileId));

        return $current->failed($error);
    }

    /**
     * @throws UnreadableCheckException if the stored check cannot be read
     */
    public function findCheck(int $userId, string $fileId): ?CheckRecord
    {
        $path = $this->checkPath($userId, $fileId);
        if (!Uuid::isValid($fileId) || !$this->pimcoreDataImporterAdHocStorage->fileExists($path)) {
            return null;
        }
        $data = json_decode($this->pimcoreDataImporterAdHocStorage->read($path), true);
        $record = is_array($data) ? CheckRecord::fromArray($data) : null;

        return $record ?? throw new UnreadableCheckException(sprintf('The check of file %s cannot be read.', $fileId));
    }

    /**
     * The rows of a finished check, in the order of the file.
     *
     * @return Generator<int, array<mixed>> each as DryRunRow::toArray() gave it
     *
     * @throws UnreadableCheckException if the rows are gone, as a later check removes them, or a row cannot be read
     */
    public function checkRows(int $userId, string $fileId, string $checkId): Generator
    {
        $path = Uuid::isValid($fileId) ? $this->checkRowsPath($userId, $fileId, $checkId) : null;
        if ($path === null || !$this->pimcoreDataImporterAdHocStorage->fileExists($path)) {
            throw new UnreadableCheckException(sprintf('The rows of check %s are gone.', $checkId));
        }

        return $this->jsonLines($path);
    }

    /**
     * The rows a file's last check would skip, as the download lists them: first the columns, then a row per line.
     *
     * @return Generator<int, array<mixed>>|null null if there are none, or the check that has them is not finished
     *
     * @throws UnreadableCheckException if a row cannot be read
     */
    public function skippedRows(int $userId, string $fileId): ?Generator
    {
        $path = $this->skippedRowsPath($userId, $fileId);
        if (!Uuid::isValid($fileId) || !$this->pimcoreDataImporterAdHocStorage->fileExists($path)) {
            return null;
        }
        // a run deletes the check it started from, and leaves its skipped rows for download
        $check = $this->findCheck($userId, $fileId);
        if ($check !== null && $check->state !== CheckState::Done) {
            return null;
        }

        return $this->jsonLines($path);
    }

    /**
     * @return Generator<int, array<mixed>>
     *
     * @throws UnreadableCheckException
     */
    private function jsonLines(string $path): Generator
    {
        $stream = $this->pimcoreDataImporterAdHocStorage->readStream($path);

        try {
            while (($line = fgets($stream)) !== false) {
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    throw new UnreadableCheckException(sprintf('A line of %s cannot be read.', basename($path)));
                }

                yield $row;
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param callable(CheckRecord): ?CheckRecord $replace null leaves the check as it is
     * @param bool $ended whether a check that ended is replaced too
     *
     * @return bool false if the check is no longer the file's, has ended, was left as it is, or the upload is gone
     */
    private function replaceCheck(
        int $userId,
        string $fileId,
        string $checkId,
        callable $replace,
        bool $ended = false
    ): bool {
        $lock = $this->lock($userId, $fileId);

        try {
            $current = $this->findCheck($userId, $fileId);
            // a check that ended stays as it ended: a worker that comes back late changes nothing
            if (
                $current?->checkId !== $checkId
                || (!$ended && $current->state !== CheckState::Running)
                || $this->findType($userId, $fileId) === null
            ) {
                return false;
            }
            $replaced = $replace($current);
            if ($replaced === null) {
                return false;
            }
            $this->writeCheck($userId, $fileId, $replaced);

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Written aside and moved in place: a reader without the lock never finds half a record.
     */
    private function writeCheck(int $userId, string $fileId, CheckRecord $record): void
    {
        $path = $this->checkPath($userId, $fileId);
        $this->pimcoreDataImporterAdHocStorage->write(
            $path . self::PARTIAL_SUFFIX,
            json_encode($record->toArray(), JSON_THROW_ON_ERROR)
        );
        $this->pimcoreDataImporterAdHocStorage->move($path . self::PARTIAL_SUFFIX, $path);
    }

    private function writeLocal(string $path, string $localPath): void
    {
        $source = fopen($localPath, 'rb');

        try {
            $this->pimcoreDataImporterAdHocStorage->writeStream($path, $source);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }
    }

    private function deleteCheck(int $userId, string $fileId): void
    {
        $this->deleteCheckRows($userId, $fileId);
        $this->pimcoreDataImporterAdHocStorage->delete($this->checkPath($userId, $fileId));
    }

    private function deleteCheckRows(int $userId, string $fileId): void
    {
        try {
            $checkId = $this->findCheck($userId, $fileId)?->checkId;
        } catch (UnreadableCheckException) {
            // a damaged record is replaced all the same; its rows go with the abandoned files
            return;
        }
        if ($checkId !== null) {
            $this->pimcoreDataImporterAdHocStorage->delete($this->checkRowsPath($userId, $fileId, $checkId));
        }
    }

    /**
     * Sweeps every user's folder: an abandoned upload must not wait for its user's next one.
     */
    public function removeAllAbandoned(): void
    {
        /** @var list<StorageAttributes> $folders */
        $folders = $this->pimcoreDataImporterAdHocStorage->listContents('')->toArray();
        foreach ($folders as $folder) {
            $userId = basename($folder->path());
            if ($folder->isDir() && ctype_digit($userId)) {
                $this->removeAbandoned((int) $userId);
            }
        }
    }

    private function removeAbandoned(int $userId): void
    {
        $oldest = time() - self::ABANDONED_AFTER_SECONDS;

        /** @var list<StorageAttributes> $items */
        $items = $this->pimcoreDataImporterAdHocStorage->listContents((string)$userId)->toArray();
        foreach ($items as $item) {
            if (!$item->isFile() || $item->lastModified() === null || $item->lastModified() >= $oldest) {
                continue;
            }

            $run = $this->runOf($userId, $item->path());
            if (!$this->inUse($run, $item->path()) && !$this->beingChecked($userId, $item->path(), $oldest)) {
                $this->removeWithItsSkippedRows($item->path(), $run !== null);
            }
        }
    }

    private function runOf(int $userId, string $path): ?RunRecord
    {
        $fileId = strstr(basename($path), '.', true);

        return $fileId === false ? null : $this->runs?->find($userId, $fileId);
    }

    /**
     * A check still going keeps its upload, however old: one its user started or its worker got on with within the
     * day, so that a check whose worker is gone does not keep it for good.
     */
    private function beingChecked(int $userId, string $path, int $oldest): bool
    {
        $fileId = strstr(basename($path), '.', true);
        if ($fileId === false) {
            return false;
        }
        $checkPath = $this->checkPath($userId, $fileId);

        try {
            return $this->pimcoreDataImporterAdHocStorage->fileExists($checkPath)
                && $this->pimcoreDataImporterAdHocStorage->lastModified($checkPath) >= $oldest
                && $this->findCheck($userId, $fileId)?->state === CheckState::Running;
        } catch (UnreadableCheckException) {
            return false;
        }
    }

    /**
     * A run that has not ended still needs its files, however long it waits for a decision; an ended one keeps what
     * its result offers for download as long as its record lives.
     */
    private function inUse(?RunRecord $run, string $path): bool
    {
        return $run !== null && ($run->state !== RunRecord::DONE || $this->isRunOutput($path));
    }

    private function isRunOutput(string $path): bool
    {
        return str_ends_with($path, self::SKIPPED_ROWS_SUFFIX) || str_ends_with($path, self::FAILED_ROWS_SUFFIX);
    }

    /**
     * A later dry run makes the skipped rows younger than the upload they go with.
     *
     * @param bool $hasRun whether a run of the file still has its record, which offers the skipped rows
     */
    private function removeWithItsSkippedRows(string $path, bool $hasRun): void
    {
        $this->pimcoreDataImporterAdHocStorage->delete($path);
        $outputs = [
            self::SKIPPED_ROWS_SUFFIX,
            self::FAILED_ROWS_SUFFIX,
            self::CHECK_SUFFIX,
            self::CHECK_ROWS_SUFFIX,
            self::PARTIAL_SUFFIX,
        ];
        $isOutput = array_filter($outputs, static fn (string $suffix): bool => str_ends_with($path, $suffix)) !== [];
        if (!$hasRun && !$isOutput) {
            $this->pimcoreDataImporterAdHocStorage->delete(
                (string) preg_replace('/\.[^.\/]+$/', self::SKIPPED_ROWS_SUFFIX, $path)
            );
        }
    }

    private function lock(int $userId, string $fileId): LockInterface
    {
        $lock = $this->lockFactory->createLock('data_importer_ad_hoc_file_' . $userId . '_' . $fileId);
        $lock->acquire(true);

        return $lock;
    }

    private function path(int $userId, string $fileId, FileType $type): string
    {
        return $userId . '/' . $fileId . '.' . $type->value;
    }

    private function failedRowsPath(int $userId, string $fileId): string
    {
        return $userId . '/' . $fileId . self::FAILED_ROWS_SUFFIX;
    }

    private function checkPath(int $userId, string $fileId): string
    {
        return $userId . '/' . $fileId . self::CHECK_SUFFIX;
    }

    /**
     * Named by the check: a reader of a record finds that check's rows, or none.
     *
     * @throws UnreadableCheckException for a check id that names no check
     */
    private function checkRowsPath(int $userId, string $fileId, string $checkId): string
    {
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $checkId) !== 1) { // NOSONAR php:S5867 ASCII only: the id becomes part of a file name
            throw new UnreadableCheckException(sprintf('The check of file %s cannot be read.', $fileId));
        }

        return $userId . '/' . $fileId . '.' . $checkId . self::CHECK_ROWS_SUFFIX;
    }

    private function skippedRowsPath(int $userId, string $fileId): string
    {
        return $userId . '/' . $fileId . self::SKIPPED_ROWS_SUFFIX;
    }
}

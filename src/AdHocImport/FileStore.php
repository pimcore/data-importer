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

use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use LogicException;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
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
final class FileStore
{
    use TemporaryFileHelperTrait;

    // a dialog closed without its Cancel (browser closed, session ended) leaves its file behind
    private const int ABANDONED_AFTER_SECONDS = 86400;

    private const string SKIPPED_ROWS_SUFFIX = '.skipped.json';

    private const string FAILED_ROWS_SUFFIX = '.failed.json';

    private const string CHECK_SUFFIX = '.check.json';

    private const string CHECK_ROWS_SUFFIX = '.check.jsonl';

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
     * Makes this the file's check, replacing an earlier one: what that one still finds is dropped.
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
            $this->pimcoreDataImporterAdHocStorage->delete($this->checkRowsPath($userId, $fileId));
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
            static fn (CheckRecord $current): CheckRecord => $current->withJobRun($jobRunId)
        );
    }

    /**
     * Keeps a finished check with its rows, and the rows it would skip for download, unless a later check replaced it
     * or the upload is gone.
     *
     * @param string $rowsPath a local file of the rows, one JSON object per line
     * @param string $skippedPath a local file of the skipped rows, as readSkippedRows() gives them
     */
    public function finishCheck(
        int $userId,
        string $fileId,
        CheckRecord $done,
        string $rowsPath,
        string $skippedPath
    ): bool {
        return $this->replaceCheck(
            $userId,
            $fileId,
            $done->checkId,
            function (CheckRecord $current) use ($userId, $fileId, $done, $rowsPath, $skippedPath): CheckRecord {
                $this->writeLocal($this->checkRowsPath($userId, $fileId), $rowsPath);
                $this->writeLocal($this->skippedRowsPath($userId, $fileId), $skippedPath);

                // the fingerprint of what the check found, which can differ from what it was started with
                return new CheckRecord(
                    $current->checkId,
                    $done->fingerprint,
                    CheckState::Done,
                    $current->jobRunId,
                    summary: $done->summary ?? throw new LogicException('A finished check has a summary.')
                );
            }
        );
    }

    public function failCheck(int $userId, string $fileId, string $checkId, string $error): bool
    {
        return $this->replaceCheck(
            $userId,
            $fileId,
            $checkId,
            static fn (CheckRecord $current): CheckRecord => $current->failed($error)
        );
    }

    public function findCheck(int $userId, string $fileId): ?CheckRecord
    {
        $path = $this->checkPath($userId, $fileId);
        if (!Uuid::isValid($fileId) || !$this->pimcoreDataImporterAdHocStorage->fileExists($path)) {
            return null;
        }
        $data = json_decode($this->pimcoreDataImporterAdHocStorage->read($path), true);

        return is_array($data) ? CheckRecord::fromArray($data) : null;
    }

    /**
     * The rows of the file's finished check, in the order of the file.
     *
     * @return iterable<int, array<mixed>> each as DryRunRow::toArray() gave it
     */
    public function checkRows(int $userId, string $fileId): iterable
    {
        $path = $this->checkRowsPath($userId, $fileId);
        if (!Uuid::isValid($fileId) || !$this->pimcoreDataImporterAdHocStorage->fileExists($path)) {
            return;
        }
        $stream = $this->pimcoreDataImporterAdHocStorage->readStream($path);

        try {
            while (($line = fgets($stream)) !== false) {
                $row = json_decode($line, true);
                if (is_array($row)) {
                    yield $row;
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param callable(CheckRecord): CheckRecord $replace
     *
     * @return bool false if the check is no longer the file's, or the upload is gone
     */
    private function replaceCheck(int $userId, string $fileId, string $checkId, callable $replace): bool
    {
        $lock = $this->lock($userId, $fileId);

        try {
            $current = $this->findCheck($userId, $fileId);
            if ($current?->checkId !== $checkId || $this->findType($userId, $fileId) === null) {
                return false;
            }
            $this->writeCheck($userId, $fileId, $replace($current));

            return true;
        } finally {
            $lock->release();
        }
    }

    private function writeCheck(int $userId, string $fileId, CheckRecord $record): void
    {
        $this->pimcoreDataImporterAdHocStorage->write(
            $this->checkPath($userId, $fileId),
            json_encode($record->toArray(), JSON_THROW_ON_ERROR)
        );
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
        $this->pimcoreDataImporterAdHocStorage->delete($this->checkPath($userId, $fileId));
        $this->pimcoreDataImporterAdHocStorage->delete($this->checkRowsPath($userId, $fileId));
    }

    private function removeAbandoned(int $userId): void
    {
        $oldest = time() - self::ABANDONED_AFTER_SECONDS;

        /** @var list<StorageAttributes> $items */
        $items = $this->pimcoreDataImporterAdHocStorage->listContents((string)$userId)->toArray();
        foreach ($items as $item) {
            if ($item->isFile() && $item->lastModified() !== null && $item->lastModified() < $oldest
                && !$this->inUse($userId, $item->path())) {
                $this->removeWithItsSkippedRows($item->path());
            }
        }
    }

    /**
     * A run that has not ended still needs its files, however long it waits for a decision.
     */
    private function inUse(int $userId, string $path): bool
    {
        $fileId = strstr(basename($path), '.', true);
        $run = $fileId === false ? null : $this->runs?->find($userId, $fileId);

        return $run !== null && $run->state !== RunRecord::DONE;
    }

    /**
     * A later dry run makes the skipped rows younger than the upload they go with.
     */
    private function removeWithItsSkippedRows(string $path): void
    {
        $this->pimcoreDataImporterAdHocStorage->delete($path);
        $outputs = [self::SKIPPED_ROWS_SUFFIX, self::FAILED_ROWS_SUFFIX, self::CHECK_SUFFIX, self::CHECK_ROWS_SUFFIX];
        if (array_filter($outputs, static fn (string $suffix): bool => str_ends_with($path, $suffix)) === []) {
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

    private function checkRowsPath(int $userId, string $fileId): string
    {
        return $userId . '/' . $fileId . self::CHECK_ROWS_SUFFIX;
    }

    private function skippedRowsPath(int $userId, string $fileId): string
    {
        return $userId . '/' . $fileId . self::SKIPPED_ROWS_SUFFIX;
    }
}

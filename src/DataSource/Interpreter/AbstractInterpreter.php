<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter;

use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToWriteFile;
use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\DeltaChecker\DeltaChecker;
use Pimcore\Bundle\DataImporterBundle\Event\PreInterpretFileEvent;
use Pimcore\Bundle\DataImporterBundle\Event\PreQueueRowEvent;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidInputException;
use Pimcore\Bundle\DataImporterBundle\PimcoreDataImporterBundle;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportProcessingService;
use Pimcore\Bundle\DataImporterBundle\Queue\QueueService;
use Pimcore\Bundle\DataImporterBundle\Resolver\Resolver;
use Pimcore\Model\Tool\TmpStore;
use Pimcore\Tool\Admin;
use Pimcore\Tool\Storage;
use Psr\Log\LoggerAwareTrait;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
abstract class AbstractInterpreter implements InterpreterInterface
{
    use LoggerAwareTrait;

    protected string $configName;

    protected bool $doDeltaCheck;

    protected mixed $idDataIndex;

    protected string $executionType;

    protected bool $doCleanup;

    protected bool $doArchiveImportFile;

    protected Resolver $resolver;

    protected ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * @var string[]
     */
    protected array $identifierCache;

    /**
     * Set by an interpreter that could not read part of its source. The identifier cache is then
     * incomplete or carries identifiers the source does not hold, and cleanup cannot tell an
     * element that was removed from the source apart from one whose row was read wrongly.
     */
    private bool $sourceIncomplete = false;

    public function __construct(
        protected readonly DeltaChecker $deltaChecker,
        protected readonly QueueService $queueService,
        protected readonly ApplicationLogger $applicationLogger,
    ) {
    }

    public function getConfigName(): string
    {
        return $this->configName;
    }

    public function setConfigName(string $configName): void
    {
        $this->configName = $configName;
    }

    public function doDeltaCheck(): bool
    {
        return $this->doDeltaCheck;
    }

    public function setDoDeltaCheck(bool $doDeltaCheck): void
    {
        $this->doDeltaCheck = $doDeltaCheck;
    }

    /**
     * @return mixed
     */
    public function getIdDataIndex()
    {
        return $this->idDataIndex;
    }

    /**
     * @param mixed $idDataIndex
     */
    public function setIdDataIndex($idDataIndex): void
    {
        $this->idDataIndex = $idDataIndex;
    }

    public function getExecutionType(): string
    {
        return $this->executionType;
    }

    public function setExecutionType(string $executionType): void
    {
        $this->executionType = $executionType;
    }

    public function doCleanup(): bool
    {
        return $this->doCleanup;
    }

    public function setDoCleanup(bool $doCleanup): void
    {
        $this->doCleanup = $doCleanup;
    }

    public function doArchiveImportFile(): bool
    {
        return $this->doArchiveImportFile;
    }

    public function setDoArchiveImportFile(bool $doArchiveImportFile): void
    {
        $this->doArchiveImportFile = $doArchiveImportFile;
    }

    public function setResolver(Resolver $resolver): void
    {
        $this->resolver = $resolver;
    }

    public function setEventDispatcher(?EventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    public function interpretFile(string $path): bool
    {
        $success = false;
        $this->resetIdentifierCache();
        $this->sourceIncomplete = false;

        if ($this->eventDispatcher !== null) {
            $event = new PreInterpretFileEvent($this->configName, $this->executionType, $path);
            $this->eventDispatcher->dispatch($event);
            $path = $event->getPath();
        }

        if ($this->fileValid($path)) {
            $archiveLogMessage = 'Interpreted source file and created queue items.';
            $this->doInterpretFileAndCallProcessRow($path);
            $this->cleanupElements();
            $success = true;
        } else {
            $archiveLogMessage = 'Uploaded file not valid.';
            $message = 'Uploaded file not valid, not creating any queue items and doing any cleanup."';
            $this->applicationLogger->error($message, [
                'component' => PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . $this->configName
            ]);
        }

        if ($this->doArchiveImportFile) {
            $context = [
                'component' => PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . $this->configName,
            ];

            $archivedFilePath = $this->archiveImportFile($path);
            if ($archivedFilePath !== null) {
                $context['fileObject'] = $archivedFilePath;
            }

            $this->applicationLogger->info($archiveLogMessage, $context);
        }

        $this->updateExecutionPackageInformation();

        return $success;
    }

    abstract protected function doInterpretFileAndCallProcessRow(string $path): void;

    /**
     * Streams the import file into the application-log storage instead of loading it into
     * memory via FileObject (large source files would otherwise exhaust the memory limit).
     * Returns the storage path in the same format FileObject produces, so the log viewer
     * can resolve it, or null when archiving failed.
     */
    private function archiveImportFile(string $path): ?string
    {
        $storagePath = date('/Y/m/d/') . uniqid('fileobject_', true);

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            $this->logger->warning(sprintf('Could not open import file `%s` for archiving.', $path));

            return null;
        }

        try {
            Storage::get('application_log')->writeStream($storagePath, $stream);
        } catch (FilesystemException | UnableToWriteFile $exception) {
            $this->logger->warning(
                sprintf('Could not archive import file to `%s`: %s', $storagePath, $exception->getMessage())
            );

            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $storagePath;
    }

    protected function processImportRow(array $data)
    {
        foreach ($this->applyPreQueueRowEvent($data) as $row) {
            $this->addRowToQueue($row);
        }
    }

    /**
     * Lets PreQueueRowEvent listeners modify, skip, or fan out the row the interpreter
     * extracted. Without a dispatcher or listeners the row passes through unchanged.
     *
     * @return array<int, array> the rows to queue
     */
    private function applyPreQueueRowEvent(array $data): array
    {
        if ($this->eventDispatcher === null) {
            return [$data];
        }

        $event = new PreQueueRowEvent($this->configName, $this->executionType, $data);
        $this->eventDispatcher->dispatch($event);

        if ($event->isRowSkipped() && $event->shouldKeepSkippedRowInIdentifierCache()) {
            // Register the skipped row's identifier so an active cleanup strategy does not
            // treat its existing element as removed from the source.
            $this->addToIdentifierCache($event->getOriginalRow());
        }

        return $event->getRows();
    }

    private function addRowToQueue(array $data): void
    {
        $this->assertValidRowEncoding($data);

        $createQueueItem = true;

        $this->addToIdentifierCache($data);

        //check delta
        if ($this->doDeltaCheck) {
            $createQueueItem = $this->deltaChecker->hasChanged($this->configName, $this->idDataIndex, $data);
        }

        // If there is no user logged in, we use the system user (ID 0) as userOwner
        $userOwner = Admin::getCurrentUser()?->getId() ?? 0;

        //create queue item
        if ($createQueueItem) {
            $encodedData = json_encode($data);
            if ($encodedData === false) {
                // Backstop for data that mb_check_encoding() cannot reach (e.g. invalid bytes nested
                // deeper than the top-level columns). Fail loud instead of queueing an empty payload.
                throw new InvalidInputException(sprintf(
                    'Encoding error in `%s`: %s.%s',
                    $this->configName,
                    json_last_error_msg(),
                    json_last_error() === JSON_ERROR_UTF8 ? ' Please make sure the source file is UTF-8 encoded.' : ''
                ));
            }

            $this->logger->debug(sprintf('Adding item `%s` of `%s` to processing queue.', ($data[$this->idDataIndex] ?? null), $this->configName));
            $this->queueService->addItemToQueue(
                $this->configName,
                $this->executionType,
                ImportProcessingService::JOB_TYPE_PROCESS,
                $encodedData,
                $userOwner
            );
        } else {
            $message = sprintf("Import data of item `%s` of `%s` didn't change, not adding to queue.", ($data[$this->idDataIndex] ?? null), $this->configName);
            $this->logger->debug($message);
            $this->applicationLogger->debug($message, [
                'component' => PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . $this->configName,
            ]);
        }
    }

    /**
     * Detects character encoding problems (e.g. non-UTF-8 bytes) in a data row and fails loud
     * instead of silently dropping the row. This is detection only - no conversion is attempted,
     * as the importer cannot reliably guess the source encoding.
     *
     * @throws InvalidInputException
     */
    protected function assertValidRowEncoding(array $data): void
    {
        $this->assertRowEncoding($data, '`' . $this->configName . '`');
    }

    /**
     * @param string $source what the message names, e.g. the configuration or the row of a file
     *
     * @throws InvalidInputException
     */
    private function assertRowEncoding(array $data, string $source): void
    {
        $invalidColumns = [];
        $position = 0;
        foreach ($data as $key => $value) {
            if (is_string($key) && !mb_check_encoding($key, 'UTF-8')) {
                // header names become the keys and break json_encode() just like values do
                $invalidColumns[] = '#' . $position . ' (header)';
            } elseif (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                // Never put the raw invalid bytes into the message: the application logger persists
                // it into a utf8mb4 column and would fail on malformed UTF-8.
                $invalidColumns[] = is_string($key) ? $key : ('#' . $position);
            }
            ++$position;
        }

        if ($invalidColumns !== []) {
            throw new InvalidInputException(sprintf(
                'Encoding error in %s: invalid UTF-8 characters in column(s) %s. '
                . 'Please make sure the source file is UTF-8 encoded.',
                $source,
                implode(', ', $invalidColumns)
            ));
        }
    }

    /**
     * @throws InvalidInputException
     */
    protected function assertFileValid(string $path): void
    {
        // fileValid() lets the MIME type guesser throw for a missing file
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidInputException(sprintf('File `%s` cannot be read.', basename($path)));
        }
        if (!$this->fileValid($path)) {
            throw new InvalidInputException(sprintf('File `%s` is not valid for this file format.', basename($path)));
        }
    }

    /**
     * Passes the rows on with the encoding check an import runs before queueing them.
     *
     * @param iterable<int, array<int|string, mixed>> $rows
     * @param int $rowNumber 1-based row of the file the first of the rows comes from
     *
     * @return \Generator<int, array<int|string, mixed>>
     *
     * @throws InvalidInputException
     */
    protected function checkRowEncoding(iterable $rows, string $path, int $rowNumber): \Generator
    {
        foreach ($rows as $row) {
            $this->assertRowEncoding($row, $this->describeRow($path, $rowNumber));

            yield $row;
            ++$rowNumber;
        }
    }

    protected function describeRow(string $path, int $rowNumber): string
    {
        return sprintf('row %d of `%s`', $rowNumber, basename($path));
    }

    protected function resetIdentifierCache(): void
    {
        $this->identifierCache = [];
    }

    /**
     * Called by an interpreter for a source it could only read in part, so that the cleanup
     * below removes nothing. The interpreter names what it could not read in the import log.
     */
    protected function markSourceIncomplete(): void
    {
        $this->sourceIncomplete = true;
    }

    protected function addToIdentifierCache(array $data): void
    {
        if ($this->doCleanup) {
            $this->identifierCache[] = $this->resolver->extractIdentifierFromData($data);
        }
    }

    protected function cleanupElements(): void
    {
        if (!$this->doCleanup) {
            return;
        }

        if ($this->sourceIncomplete) {
            // An element missing from the identifier list would be deleted or unpublished here.
            // Parts of this source could not be read, so that absence is not evidence of removal.
            $this->applicationLogger->error(
                'Not cleaning up: parts of the source file could not be read, so an element missing from the '
                . 'imported identifiers cannot be told apart from one whose row was read incompletely. '
                . 'See the warnings of this run, fix the source file and import it again.',
                ['component' => PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . $this->configName]
            );

            return;
        }

        $existingElements = $this->resolver->loadFullIdentifierList();
        $elementsToCleanup = array_diff($existingElements, $this->identifierCache);

        foreach ($elementsToCleanup as $identifier) {
            if ($identifier === null) {
                continue;
            }
            $this->logger->debug(sprintf('Adding item `%s` of `%s` to cleanup queue.', $identifier, $this->configName));
            $this->queueService->addItemToQueue($this->configName, $this->executionType, ImportProcessingService::JOB_TYPE_CLEANUP, $identifier);
        }
    }

    protected function updateExecutionPackageInformation()
    {
        $totalItem = $this->queueService->getQueueItemCount($this->configName);
        $infoEntryId = ImportProcessingService::INFO_ENTRY_ID_PREFIX . $this->configName;
        TmpStore::delete($infoEntryId);
        TmpStore::add($infoEntryId, $totalItem);
    }
}

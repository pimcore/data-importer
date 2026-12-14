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

use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Model\User;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Throwable;

/**
 * Checks a file block by block, as a run would take its rows, and keeps the result as the file's check: the rows one
 * per line, the counts, and the rows it would skip for download. A block's objects leave memory before the next one.
 *
 * @internal
 */
final readonly class CheckRunner
{
    // small enough to report progress and stop soon after a cancel; the matcher's keys are all that grows
    private const int BLOCK_SIZE = 500;

    // a block can take minutes, matched by a field without an index: between its rows the worker tells it is at work,
    // this often at most, well within CheckProgress' limit and without a write per row
    private const int HEARTBEAT_SECONDS = 30;

    // what failed is logged; the user and the job run are not shown internals
    public const string UNEXPECTED = 'The check stopped unexpectedly.';

    public function __construct(
        private AdHocImportDryRunServiceInterface $dryRunService,
        private DryRunner $dryRunner,
        private FileStore $files,
        private WorkerMemory $memory,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param callable(int, int): bool $goOn told the rows checked and the rows of the file after each block; false
     *                                      stops the check, which then keeps nothing
     *
     * @return bool whether the result was kept: not for a check stopped, replaced by a later one, or of a file gone
     *
     * @throws UnrecoverableMessageHandlingException after the check was marked failed, with only what the user may
     *     read: the engine shows its message in the job run
     */
    public function run(
        User $user,
        string $fileId,
        string $checkId,
        AdHocImportDryRunParameters $parameters,
        callable $goOn
    ): bool {
        try {
            $claim = $this->files->claimCheck($user->getId(), $fileId, $checkId);
            if ($claim === CheckClaim::ClaimedBefore) {
                // its worker died, out of memory for one: checked again, it would die again
                throw new UnrecoverableMessageHandlingException(self::UNEXPECTED);
            }

            return $claim === CheckClaim::Claimed && $this->check($user, $fileId, $checkId, $parameters, $goOn);
        } catch (Throwable $throwable) { // NOSONAR php:S2221 whatever stopped it, the job run must not show internals
            $message = $this->userMessage($throwable);
            $this->logger->error(sprintf('Ad hoc import check of %s: %s', $fileId, $throwable->getMessage()));
            $this->fail($user, $fileId, $checkId, $message);

            // not chained: the engine shows the innermost message
            throw new UnrecoverableMessageHandlingException($message);
        }
    }

    /**
     * @param callable(int, int): bool $goOn
     */
    private function check(
        User $user,
        string $fileId,
        string $checkId,
        AdHocImportDryRunParameters $parameters,
        callable $goOn
    ): bool {
        $writer = null;
        $skipped = $this->temporaryPath();

        try {
            $blocks = $this->dryRunService->checkInBlocks($fileId, $parameters, $user, self::BLOCK_SIZE);
            $writer = new CheckResultWriter($this->temporaryPath(), $this->temporaryPath());
            $processed = 0;
            $heartbeat = $this->heartbeat($user->getId(), $fileId, $checkId);
            if (!$this->goesOn($user, $fileId, $checkId, $goOn, $processed, $blocks->total)) {
                return false;
            }
            foreach ($blocks->blocks as $block) {
                $writer->add($block, $this->dryRunner->run($block->dryRun, $heartbeat));
                $processed += count($block->rows);
                $this->memory->release();
                if (!$this->goesOn($user, $fileId, $checkId, $goOn, $processed, $blocks->total)) {
                    return false;
                }
            }
            $writer->writeSkippedRows($blocks->basis->columns, $skipped);

            return $this->files->finishCheck(
                $user->getId(),
                $fileId,
                CheckRecord::running($checkId, $blocks->fingerprint)->done($writer->summary($blocks->basis)),
                $writer->rowsPath,
                $skipped
            );
        } finally {
            $writer?->close();
            foreach ([$writer?->rowsPath, $writer?->skippedPath, $skipped] as $path) {
                if ($path !== null) {
                    @unlink($path);
                }
            }
        }
    }

    /**
     * A later check of the file, its deletion, or the check failed as stalled meanwhile stops this one as a cancel
     * does; a record that cannot be read stops it as a failure. Going on, it tells it got on.
     *
     * @param callable(int, int): bool $goOn
     */
    private function goesOn(
        User $user,
        string $fileId,
        string $checkId,
        callable $goOn,
        int $processed,
        int $total
    ): bool {
        return $this->files->checkMoved($user->getId(), $fileId, $checkId, $this->now())
            && $goOn($processed, $total);
    }

    /**
     * @return callable(): void tells the check got on, at most every HEARTBEAT_SECONDS
     */
    private function heartbeat(int $userId, string $fileId, string $checkId): callable
    {
        $last = $this->now();

        return function () use ($userId, $fileId, $checkId, &$last): void {
            $now = $this->now();
            if ($now - $last >= self::HEARTBEAT_SECONDS) {
                $last = $now;
                // a check replaced or failed meanwhile is told at the end of the block
                $this->files->checkMoved($userId, $fileId, $checkId, $now);
            }
        };
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function fail(User $user, string $fileId, string $checkId, string $message): void
    {
        try {
            $this->files->failCheck($user->getId(), $fileId, $checkId, $message);
        } catch (Throwable $throwable) { // NOSONAR php:S2221 the job run fails all the same, which the status reads
            $this->logger->error(sprintf('Ad hoc import check of %s: %s', $fileId, $throwable->getMessage()));
        }
    }

    /**
     * What the user is told: why the file or its mapping cannot be checked, as the request would have answered.
     */
    private function userMessage(Throwable $throwable): string
    {
        return $throwable instanceof HttpExceptionInterface && $throwable->getStatusCode() < 500
            ? $throwable->getMessage()
            : self::UNEXPECTED;
    }

    private function temporaryPath(): string
    {
        return (string) tempnam(sys_get_temp_dir(), 'ad-hoc-check-');
    }
}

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

use Exception;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Model\User;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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

    // what failed is in the job run's error log; the user is not shown internals
    private const string UNEXPECTED = 'The check stopped unexpectedly.';

    public function __construct(
        private AdHocImportDryRunServiceInterface $dryRunService,
        private DryRunner $dryRunner,
        private FileStore $files,
        private LongRunningHelper $longRunningHelper,
    ) {
    }

    /**
     * @param callable(int, int): bool $goOn told the rows checked and the rows of the file after each block; false
     *                                      stops the check, which then keeps nothing
     *
     * @return bool whether the result was kept: not for a check stopped, replaced by a later one, or of a file gone
     *
     * @throws Exception what stopped the check, after the check was marked failed
     */
    public function run(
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
            if (!$this->goesOn($user, $fileId, $checkId, $goOn, $processed, $blocks->total)) {
                return false;
            }
            foreach ($blocks->blocks as $block) {
                $writer->add($block, $this->dryRunner->run($block->dryRun));
                $processed += count($block->rows);
                $this->longRunningHelper->cleanUp();
                if (!$this->goesOn($user, $fileId, $checkId, $goOn, $processed, $blocks->total)) {
                    return false;
                }
            }
            $writer->writeSkippedRows($blocks->basis->columns, $skipped);

            return $this->files->finishCheck(
                $user->getId(),
                $fileId,
                new CheckRecord(
                    $checkId,
                    $blocks->fingerprint,
                    CheckState::Done,
                    summary: $writer->summary($blocks->basis)
                ),
                $writer->rowsPath,
                $skipped
            );
        } catch (Exception $exception) {
            $this->files->failCheck($user->getId(), $fileId, $checkId, $this->userMessage($exception));

            throw $exception;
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
     * A later check of the file, or its deletion, stops this one as a cancel does.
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
        return $this->files->findCheck($user->getId(), $fileId)?->checkId === $checkId && $goOn($processed, $total);
    }

    /**
     * What the user is told: why the file or its mapping cannot be checked, as the request would have answered.
     */
    private function userMessage(Exception $exception): string
    {
        return $exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500
            ? $exception->getMessage()
            : self::UNEXPECTED;
    }

    private function temporaryPath(): string
    {
        return (string) tempnam(sys_get_temp_dir(), 'ad-hoc-check-');
    }
}

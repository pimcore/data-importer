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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit;

use Codeception\Test\Unit;
use Doctrine\Persistence\ConnectionRegistry;
use Exception;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckBlocks;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckClaim;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\UnreadableCheckException;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileType;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidInputException;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Helper\LongRunningHelper;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * What a check keeps, and how a check in the background ends, without the engine and without a database.
 */
final class AdHocCheckTest extends Unit
{
    use AdHocCheckFiles;

    private const string CHECK_RECORD = '.check.json';

    private const string REFUSAL = 'Column sku is not in the file';

    private const string UNEXPECTED = 'The check stopped unexpectedly.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->storeFile();
    }

    protected function tearDown(): void
    {
        $this->removeFiles();
        parent::tearDown();
    }

    public function testTheRowsAreCountedPerErrorModeAcrossBlocksAndTheErrorRowsKeptWithTheirCells(): void
    {
        $writer = $this->writtenCheck();
        $summary = $writer->summary($this->plan([]));
        $skipped = $this->path();
        $writer->writeSkippedRows(['sku' => 'SKU', 'name' => 'Name'], $skipped);
        $writer->close();

        $this->assertSame(4, $summary->rowCount);
        $this->assertSame(2, $summary->withErrors);
        $this->assertSame(2, $summary->firstRowNumber);
        $counts = $summary->counts;
        $this->assertSame(['updated' => 1, 'created' => 1], $counts[AdHocImportDryRunServiceInterface::SKIP_ROWS]);
        $this->assertSame(
            ['updated' => 2, 'created' => 1],
            $counts[AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES]
        );
        $this->assertSame(2, $summary->imported(AdHocImportDryRunServiceInterface::SKIP_ROWS));
        $this->assertSame('SKU', $summary->matchColumn);

        $this->assertSame([
            ['columns' => ['SKU', 'Name']],
            ['row' => 4, 'values' => ['C', 'z'], 'error' => 'no match', 'importsWithoutInvalidValues' => false],
            ['row' => 5, 'values' => ['D', 'w'], 'error' => 'bad', 'importsWithoutInvalidValues' => true],
        ], $this->jsonLines($skipped), 'a line each, a cell by the index within its block');

        $lines = file($writer->rowsPath, FILE_IGNORE_NEW_LINES) ?: [];
        $this->assertCount(4, $lines);
        $this->assertEquals($this->results()[3], DryRunRow::fromArray(json_decode($lines[3], true)));
    }

    public function testTheRowsOfACheckAreNamedByItAndAReplacedCheckKeepsNothing(): void
    {
        $this->finishCheck();
        $rows = iterator_to_array($this->files->checkRows(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID));
        $this->assertSame([2, 3, 4, 5], array_column($rows, 'row'));
        $this->assertContains($this->fileId . '.' . self::CHECK_ID . '.check.jsonl', $this->stored());

        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-2', 'b'));
        $writer = $this->writtenCheck();
        $writer->close();

        $this->assertFalse($this->files->finishCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running(self::CHECK_ID, 'a')->done($writer->summary($this->plan([]))),
            $writer->rowsPath,
            $writer->rowsPath
        ));
        $this->assertFalse($this->files->failCheck(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID, 'late'));

        $current = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame('check-2', $current?->checkId);
        $this->assertSame(CheckState::Running, $current->state);
        $this->assertSame(
            [$this->fileId . self::CHECK_RECORD, $this->fileId . '.csv'],
            $this->stored(),
            'no rows left'
        );

        $this->expectException(UnreadableCheckException::class);
        $this->files->checkRows(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID);
    }

    public function testAStoredRowThatCannotBeReadIsNotSkipped(): void
    {
        $this->finishCheck();
        $rowsFile = $this->storage . '/' . AdHocRunFixtures::USER_ID . '/' . $this->fileId . '.' . self::CHECK_ID
            . '.check.jsonl';
        file_put_contents($rowsFile, "{\"row\":6\n", FILE_APPEND);

        $this->expectException(UnreadableCheckException::class);
        iterator_to_array($this->files->checkRows(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID));
    }

    public function testARecordIsReplacedWholeAndOneThatCannotBeReadIsNoCheck(): void
    {
        $this->finishCheck();
        $this->assertNotContains($this->fileId . '.check.json.partial', $this->stored(), 'moved in place');

        $record = $this->storage . '/' . AdHocRunFixtures::USER_ID . '/' . $this->fileId . self::CHECK_RECORD;
        file_put_contents($record, '{"che');

        $this->expectException(UnreadableCheckException::class);
        $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
    }

    public function testOnlyAFinishedCheckOffersItsSkippedRowsAndTheNextCheckDropsThem(): void
    {
        $this->finishCheck();
        $this->assertSame(
            [['columns' => ['SKU', 'Name']], 4, 5],
            $this->skippedRowNumbers(),
            'the columns first, a row per line'
        );

        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-2', 'b'));
        $this->assertNull($this->files->skippedRows(AdHocRunFixtures::USER_ID, $this->fileId));
        $this->assertNotContains($this->fileId . '.skipped.json', $this->stored());

        $this->files->storeSkippedRows(AdHocRunFixtures::USER_ID, $this->fileId, '{"columns":[]}');
        $this->assertNull(
            $this->files->skippedRows(AdHocRunFixtures::USER_ID, $this->fileId),
            'not for a check still going'
        );
        $this->files->failCheck(AdHocRunFixtures::USER_ID, $this->fileId, 'check-2', 'refused');
        $this->assertNotContains($this->fileId . '.skipped.json', $this->stored(), 'nor for one that failed');

        $this->files->storeSkippedRows(AdHocRunFixtures::USER_ID, $this->fileId, '{"columns":[]}');
        $this->files->deleteUpload(AdHocRunFixtures::USER_ID, $this->fileId, FileType::Csv);
        $this->assertNotNull(
            $this->files->skippedRows(AdHocRunFixtures::USER_ID, $this->fileId),
            'a run deletes its check and leaves the skipped rows for download'
        );
    }

    public function testDeletingTheFileDeletesItsCheck(): void
    {
        $this->finishCheck();

        $this->files->delete(AdHocRunFixtures::USER_ID, $this->fileId, FileType::Csv);

        $this->assertNull($this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId));
        $this->assertSame([], $this->stored());
        $this->assertFalse(
            $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-2', 'b'))
        );
    }

    public function testACheckThatCannotBeMadeIsFailedWithWhyAndTheJobRunTold(): void
    {
        $this->startCheck();

        $thrown = $this->failedRun($this->runner(new InvalidArgumentException(self::REFUSAL)));

        $this->assertSame(self::REFUSAL, $thrown->getMessage());
        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(CheckState::Failed, $check?->state);
        $this->assertSame(self::REFUSAL, $check->error);
    }

    public function testAnUnexpectedFailureIsShownNeitherToTheUserNorInTheJobRun(): void
    {
        $this->startCheck();

        $internal = new InvalidInputException('SQLSTATE[HY000] connection to db-7 refused');
        $thrown = $this->failedRun($this->runner($internal));

        $this->assertSame(self::UNEXPECTED, $thrown->getMessage());
        $this->assertNull($thrown->getPrevious(), 'the engine shows the innermost message');
        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(CheckState::Failed, $check?->state);
        $this->assertSame(self::UNEXPECTED, $check->error);
    }

    public function testACheckDeliveredAgainAfterItsWorkerDiedFailsInsteadOfDyingAgain(): void
    {
        $this->startCheck();
        $this->assertSame(
            CheckClaim::Claimed,
            $this->files->claimCheck(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID)
        );

        $thrown = $this->failedRun($this->runner($this->blocks([]), false));

        $this->assertSame(self::UNEXPECTED, $thrown->getMessage());
        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(CheckState::Failed, $check?->state);
        $this->assertSame(
            CheckClaim::Replaced,
            $this->files->claimCheck(AdHocRunFixtures::USER_ID, $this->fileId, 'check-2')
        );
    }

    public function testACancelledCheckKeepsNothing(): void
    {
        $this->startCheck();

        $kept = $this->runner($this->blocks([]))->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            self::CHECK_ID,
            $this->settings(),
            static fn (): bool => false
        );

        $this->assertFalse($kept);
        $this->assertSame(
            CheckState::Running,
            $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId)?->state,
            'the engine tells it was cancelled'
        );
    }

    public function testACheckStartedAgainMeanwhileKeepsOnlyTheLaterOne(): void
    {
        $this->startCheck();

        $kept = $this->runner($this->blocks([]))->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            self::CHECK_ID,
            $this->settings(),
            function (): bool {
                $this->files->startCheck(
                    AdHocRunFixtures::USER_ID,
                    $this->fileId,
                    CheckRecord::running('check-2', 'b')
                );

                return true;
            }
        );

        $this->assertFalse($kept);
        $this->assertSame('check-2', $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId)?->checkId);
    }

    public function testACheckFailedAsStalledMeanwhileStaysFailedWhenItsWorkerComesBack(): void
    {
        $this->startCheck();

        $kept = $this->runner($this->blocks([]))->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            self::CHECK_ID,
            $this->settings(),
            function (): bool {
                $taken = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
                $this->assertTrue($taken?->started);
                $this->assertEqualsWithDelta(time(), $taken->movedAt, 5, 'taking it tells it got on');
                $this->files->failCheck(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID, self::UNEXPECTED);

                return true;
            }
        );

        $this->assertFalse($kept);
        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame([CheckState::Failed, self::UNEXPECTED], [$check?->state, $check->error]);
        $this->assertSame(
            [$this->fileId . self::CHECK_RECORD, $this->fileId . '.csv'],
            $this->stored(),
            'no rows kept'
        );
    }

    public function testAFileWithoutRowsIsCheckedWithNothingToImport(): void
    {
        $this->startCheck();
        $progress = [];

        $kept = $this->runner($this->blocks([]))->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            self::CHECK_ID,
            $this->settings(),
            static function (int $processed, int $total) use (&$progress): bool {
                $progress[] = [$processed, $total];

                return true;
            }
        );

        $this->assertTrue($kept);
        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(CheckState::Done, $check?->state);
        $this->assertTrue($check->started);
        $this->assertSame(self::FINGERPRINT, $check->fingerprint, 'the fingerprint of what was found');
        $this->assertSame(0, $check->summary?->rowCount);
        $this->assertSame([[0, 0]], $progress);
        $this->assertSame([['columns' => ['SKU', 'Name']]], $this->skippedRowNumbers());
    }

    private function startCheck(): void
    {
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running(self::CHECK_ID, 'a'));
    }

    private function failedRun(CheckRunner $runner): UnrecoverableMessageHandlingException
    {
        try {
            $runner->run(
                AdHocRunFixtures::user(),
                $this->fileId,
                self::CHECK_ID,
                $this->settings(),
                static fn (): bool => true
            );
        } catch (UnrecoverableMessageHandlingException $exception) {
            return $exception;
        }

        $this->fail('the job run must fail');
    }

    /**
     * @return list<mixed> the columns line, then the number of each row
     */
    private function skippedRowNumbers(): array
    {
        $lines = iterator_to_array($this->files->skippedRows(AdHocRunFixtures::USER_ID, $this->fileId) ?? [], false);

        return [$lines[0] ?? null, ...array_column(array_slice($lines, 1), 'row')];
    }

    /**
     * @return list<array<mixed>>
     */
    private function jsonLines(string $path): array
    {
        return array_map(
            static fn (string $line): array => json_decode($line, true),
            file($path, FILE_IGNORE_NEW_LINES) ?: []
        );
    }

    /**
     * @param array<int, ImportPlan> $blocks
     */
    private function blocks(array $blocks): CheckBlocks
    {
        $plan = AdHocRunFixtures::plan([], [], rows: []);

        return new CheckBlocks($plan, 0, self::FINGERPRINT, (static fn () => yield from $blocks)());
    }

    private function runner(CheckBlocks|Exception $blocks, bool $checks = true): CheckRunner
    {
        $dryRun = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $checkInBlocks = $dryRun->expects($checks ? $this->once() : $this->never())->method('checkInBlocks');
        if ($blocks instanceof CheckBlocks) {
            $checkInBlocks->willReturn($blocks);
        } else {
            $checkInBlocks->willThrowException($blocks);
        }

        return new CheckRunner(
            $dryRun,
            new DryRunner(
                new MappingApplicationScope(),
                AdHocRunFixtures::dryRunMessages(),
                AdHocRunFixtures::rowRights()
            ),
            $this->files,
            new WorkerMemory(new LongRunningHelper($this->createStub(ConnectionRegistry::class))),
            new NullLogger(),
            new NativeClock()
        );
    }
}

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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckBlocks;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckHandler;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckFingerprint;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckResultWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckStatus;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckSummary;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileType;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportCheckService;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Helper\LongRunningHelper;
use RuntimeException;

/**
 * The background check without the engine and without a database: what it keeps, and when a run may start from it.
 */
final class AdHocCheckTest extends Unit
{
    private const string FINGERPRINT = 'fingerprint-1';

    private string $storage;

    private FileStore $files;

    private string $fileId;

    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/' . uniqid('ad-hoc-check-test-', true);
        mkdir($this->storage);
        $this->files = AdHocCsvFiles::store($this->storage);
        $source = $this->path();
        file_put_contents($source, "sku,name\nA,x\nB,y\nC,z\nD,w\n");
        $this->fileId = $this->files->store(AdHocRunFixtures::USER_ID, FileType::Csv, $source);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->storage);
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
        $counts = $summary->counts;
        $this->assertSame(['updated' => 1, 'created' => 1], $counts[AdHocImportDryRunServiceInterface::SKIP_ROWS]);
        $this->assertSame(
            ['updated' => 2, 'created' => 1],
            $counts[AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES]
        );
        $this->assertSame(2, $summary->imported(AdHocImportDryRunServiceInterface::SKIP_ROWS));
        $this->assertSame('SKU', $summary->matchColumn);

        $this->assertSame([
            'columns' => ['SKU', 'Name'],
            'rows' => [
                ['row' => 4, 'values' => ['C', 'z'], 'error' => 'no match', 'importsWithoutInvalidValues' => false],
                ['row' => 5, 'values' => ['D', 'w'], 'error' => 'bad', 'importsWithoutInvalidValues' => true],
            ],
        ], json_decode((string) file_get_contents($skipped), true), 'a cell by the index within its block');

        $lines = file($writer->rowsPath, FILE_IGNORE_NEW_LINES) ?: [];
        $this->assertCount(4, $lines);
        $this->assertEquals($this->results()[3], DryRunRow::fromArray(json_decode($lines[3], true)));
    }

    public function testARunStartsOnlyFromAFinishedCheckOfTheSameSettingsAndTakesItsRows(): void
    {
        $this->finishCheck();
        $service = $this->service(self::FINGERPRINT);

        $skip = $service->forRun(
            AdHocRunFixtures::user(),
            $this->fileId,
            $this->settings(),
            AdHocImportDryRunServiceInterface::SKIP_ROWS
        );
        $withoutInvalid = $service->forRun(
            AdHocRunFixtures::user(),
            $this->fileId,
            $this->settings(),
            AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES
        );

        $this->assertSame([0 => [], 1 => []], $skip->imported);
        $this->assertSame([0 => [], 1 => [], 3 => [1]], $withoutInvalid->imported, 'with the value it leaves out');
        $this->assertSame(4, $skip->summary->rowCount);
        $this->assertSame('/Products/New', $skip->summary->newObjectsFolder);

        $this->expectException(InvalidArgumentException::class);
        $this->service('other settings')->forRun(
            AdHocRunFixtures::user(),
            $this->fileId,
            $this->settings(),
            AdHocImportDryRunServiceInterface::SKIP_ROWS
        );
    }

    public function testARunDoesNotStartFromACheckStillGoing(): void
    {
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running('check-1', self::FINGERPRINT)
        );

        $this->expectException(InvalidArgumentException::class);
        $this->service(self::FINGERPRINT)->forRun(
            AdHocRunFixtures::user(),
            $this->fileId,
            $this->settings(),
            AdHocImportDryRunServiceInterface::SKIP_ROWS
        );
    }

    public function testACheckReplacedByALaterOneKeepsNothing(): void
    {
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-1', 'a'));
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-2', 'b'));
        $writer = $this->writtenCheck();
        $writer->close();

        $this->assertFalse($this->files->finishCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            new CheckRecord('check-1', 'a', CheckState::Done, summary: $writer->summary($this->plan([]))),
            $writer->rowsPath,
            $writer->rowsPath
        ));
        $this->assertFalse($this->files->failCheck(AdHocRunFixtures::USER_ID, $this->fileId, 'check-1', 'late'));

        $current = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame('check-2', $current?->checkId);
        $this->assertSame(CheckState::Running, $current->state);
        $this->assertSame([], iterator_to_array($this->files->checkRows(AdHocRunFixtures::USER_ID, $this->fileId)));
    }

    public function testDeletingTheFileDeletesItsCheck(): void
    {
        $this->finishCheck();

        $this->files->delete(AdHocRunFixtures::USER_ID, $this->fileId, FileType::Csv);

        $this->assertNull($this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId));
        $this->assertSame([], iterator_to_array($this->files->checkRows(AdHocRunFixtures::USER_ID, $this->fileId)));
        $this->assertFalse(
            $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-2', 'b'))
        );
    }

    public function testACheckThatCannotBeMadeIsFailedWithWhyAndStillThrows(): void
    {
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-1', 'a'));
        $refused = new InvalidArgumentException('Column sku is not in the file');

        try {
            $this->runner($refused)->run(
                AdHocRunFixtures::user(),
                $this->fileId,
                'check-1',
                $this->settings(),
                static fn (): bool => true
            );
            $this->fail('the refusal goes on to the job run');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($refused, $exception);
        }

        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(CheckState::Failed, $check?->state);
        $this->assertSame('Column sku is not in the file', $check->error);
    }

    public function testAnUnexpectedFailureIsNotShownToTheUser(): void
    {
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-1', 'a'));

        try {
            $this->runner(new RuntimeException('SQLSTATE[HY000] connection to db-7 refused'))->run(
                AdHocRunFixtures::user(),
                $this->fileId,
                'check-1',
                $this->settings(),
                static fn (): bool => true
            );
            $this->fail('the failure goes on to the job run');
        } catch (RuntimeException) {
        }

        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(CheckState::Failed, $check?->state);
        $this->assertSame('The check stopped unexpectedly.', $check->error);
    }

    public function testACancelledCheckKeepsNothing(): void
    {
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-1', 'a'));

        $kept = $this->runner($this->blocks([]))->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            'check-1',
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
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-1', 'a'));

        $kept = $this->runner($this->blocks([]))->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            'check-1',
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

    public function testAFileWithoutRowsIsCheckedWithNothingToImport(): void
    {
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-1', 'a'));
        $progress = [];

        $kept = $this->runner($this->blocks([]))->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            'check-1',
            $this->settings(),
            static function (int $processed, int $total) use (&$progress): bool {
                $progress[] = [$processed, $total];

                return true;
            }
        );

        $this->assertTrue($kept);
        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(CheckState::Done, $check?->state);
        $this->assertSame(self::FINGERPRINT, $check->fingerprint, 'the fingerprint of what was found');
        $this->assertSame(0, $check->summary?->rowCount);
        $this->assertSame([[0, 0]], $progress);
        $this->assertSame(
            ['columns' => ['SKU', 'Name'], 'rows' => []],
            json_decode((string) $this->files->readSkippedRows(AdHocRunFixtures::USER_ID, $this->fileId), true)
        );
    }

    public function testTheFingerprintTellsSettingsApartButNotTheOrderOfTheirKeys(): void
    {
        $parameters = ['folderId' => 3, 'columns' => [['a' => 1, 'b' => 2]]];
        $one = CheckFingerprint::of(7, 'file', $parameters, null);

        $this->assertSame(
            $one,
            CheckFingerprint::of(7, 'file', ['columns' => [['b' => 2, 'a' => 1]], 'folderId' => 3], null)
        );
        $this->assertNotSame($one, CheckFingerprint::of(8, 'file', $parameters, null));
        $this->assertNotSame(
            $one,
            CheckFingerprint::of(7, 'file', ['folderId' => 3, 'columns' => [['b' => 2], ['a' => 1]]], null),
            'the columns are a list'
        );
        $this->assertNotSame($one, CheckFingerprint::of(7, 'file', $parameters, ['mapping' => []]));
    }

    public function testStartingACheckCancelsTheOneGoingAndStartsAJobForTheUser(): void
    {
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running('check-1', 'a')->withJobRun(41)
        );
        $running = new JobRun(AdHocRunFixtures::USER_ID);
        $running->setState(JobRunStates::RUNNING);
        $started = $this->createMock(JobRun::class);
        $started->method('getId')->willReturn(42);

        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->once())->method('cancelJobRun')->with(41);
        $agent->expects($this->once())->method('startJobExecution')->willReturnCallback(
            function (Job $job, ?int $ownerId, string $context) use ($started): JobRun {
                $this->assertSame(AdHocRunFixtures::USER_ID, $ownerId);
                $this->assertSame($this->fileId, $job->getEnvironmentData()[CheckHandler::ENV_FILE] ?? null);
                $this->assertSame(
                    $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId)?->checkId,
                    $job->getEnvironmentData()[CheckHandler::ENV_CHECK] ?? null,
                    'the check is recorded before a worker can take the job'
                );

                return $started;
            }
        );
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        $jobRuns->method('getJobRunById')->willReturn($running);

        $response = $this->service(self::FINGERPRINT, $agent, $jobRuns)->start($this->fileId, $this->settings());

        $this->assertSame(42, $response->getJobRunId());
        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertNotSame('check-1', $check?->checkId);
        $this->assertSame(42, $check->jobRunId);
        $this->assertSame(self::FINGERPRINT, $check->fingerprint);
    }

    public function testTheStateOfACheckGoesByItsRecordAndItsUsersJobRun(): void
    {
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running('check-1', 'a')->withJobRun(41)
        );
        $jobRun = new JobRun(AdHocRunFixtures::USER_ID);
        $jobRun->setState(JobRunStates::RUNNING);
        $jobRun->setContext(['processedRows' => 500, 'totalRows' => 1200]);
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        $jobRuns->method('getJobRunById')->willReturn($jobRun);
        $service = $this->service(self::FINGERPRINT, jobRuns: $jobRuns);

        $running = $service->status($this->fileId);
        $this->assertSame(
            [CheckStatus::Running->value, 41, 500, 1200, null],
            [
                $running->getState(),
                $running->getJobRunId(),
                $running->getProcessedRows(),
                $running->getTotalRows(),
                $running->getError(),
            ]
        );

        $jobRun->setState(JobRunStates::CANCELLED);
        $this->assertSame(CheckStatus::Cancelled->value, $service->status($this->fileId)->getState());

        $jobRun->setState(JobRunStates::FAILED);
        $this->assertSame(CheckStatus::Failed->value, $service->status($this->fileId)->getState());

        $another = new JobRun(AdHocRunFixtures::USER_ID + 1);
        $another->setState(JobRunStates::CANCELLED);
        $othersRuns = $this->createMock(JobRunRepositoryInterface::class);
        $othersRuns->method('getJobRunById')->willReturn($another);
        $this->assertSame(
            CheckStatus::Failed->value,
            $this->service(self::FINGERPRINT, jobRuns: $othersRuns)->status($this->fileId)->getState(),
            'another user\'s job run tells nothing'
        );

        $this->files->failCheck(AdHocRunFixtures::USER_ID, $this->fileId, 'check-1', 'Column sku is not in the file');
        $failed = $service->status($this->fileId);
        $this->assertSame(
            [CheckStatus::Failed->value, 'Column sku is not in the file'],
            [$failed->getState(), $failed->getError()]
        );
    }

    public function testTheRowsOfAFinishedCheckArePagedAndFilteredToTheErrors(): void
    {
        $this->finishCheck();
        $service = $this->service(self::FINGERPRINT);

        $page = $service->rows($this->fileId, false, 2, 3);
        $this->assertSame(4, $page->getTotalItems());
        $this->assertSame([5], array_column($page->getItems(), 'row'));
        $this->assertArrayNotHasKey('leftOut', $page->getItems()[0]);

        $errors = $service->rows($this->fileId, true, 1, 100);
        $this->assertSame(2, $errors->getTotalItems());
        $this->assertSame([4, 5], array_column($errors->getItems(), 'row'));

        $summary = $service->summary($this->fileId);
        $this->assertSame(4, $summary->getRowCount());
        $this->assertSame(
            ['updated' => 1, 'created' => 1, 'imported' => 2, 'skipped' => 2],
            $summary->getCounts()[AdHocImportDryRunServiceInterface::SKIP_ROWS]
        );
    }

    private function writtenCheck(): CheckResultWriter
    {
        $writer = new CheckResultWriter($this->path(), $this->path());
        $rows = [
            ['sku' => 'A', 'name' => 'x'],
            ['sku' => 'B', 'name' => 'y'],
            ['sku' => 'C', 'name' => 'z'],
            ['sku' => 'D', 'name' => 'w'],
        ];
        $results = $this->results();
        $writer->add($this->plan(array_slice($rows, 0, 2)), array_slice($results, 0, 2));
        $writer->add($this->plan(array_slice($rows, 2)), array_slice($results, 2));

        return $writer;
    }

    /**
     * @return list<DryRunRow>
     */
    private function results(): array
    {
        return [
            new DryRunRow(2, 'A', DryRunRow::CREATE),
            new DryRunRow(3, 'B', DryRunRow::UPDATE),
            new DryRunRow(4, 'C', null, 'no match'),
            new DryRunRow(
                5,
                'D',
                DryRunRow::UPDATE,
                invalid: [['field' => 0, 'label' => 'Name', 'value' => 'w', 'message' => 'bad']],
                leftOut: [1]
            ),
        ];
    }

    private function finishCheck(): void
    {
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running('check-1', self::FINGERPRINT)
        );
        $writer = $this->writtenCheck();
        $skipped = $this->path();
        $writer->writeSkippedRows(['sku' => 'SKU', 'name' => 'Name'], $skipped);
        $writer->close();
        $this->assertTrue($this->files->finishCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            new CheckRecord(
                'check-1',
                self::FINGERPRINT,
                CheckState::Done,
                summary: $writer->summary($this->plan([]))
            ),
            $writer->rowsPath,
            $skipped
        ));
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function plan(array $rows): ImportPlan
    {
        $plan = AdHocRunFixtures::plan([], [], rows: $rows);

        return new ImportPlan(
            $plan->dryRun,
            $rows,
            $plan->firstRowNumber,
            $plan->columns,
            $plan->matchColumn,
            $plan->newObjectFolderId,
            $plan->configuration
        );
    }

    /**
     * @param list<ImportPlan> $blocks
     */
    private function blocks(array $blocks): CheckBlocks
    {
        return new CheckBlocks($this->plan([]), 0, self::FINGERPRINT, $blocks);
    }

    private function runner(CheckBlocks|\Exception $blocks): CheckRunner
    {
        $dryRun = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $checkInBlocks = $dryRun->method('checkInBlocks');
        if ($blocks instanceof CheckBlocks) {
            $checkInBlocks->willReturn($blocks);
        } else {
            $checkInBlocks->willThrowException($blocks);
        }

        return new CheckRunner(
            $dryRun,
            new DryRunner(new MappingApplicationScope(), AdHocRunFixtures::dryRunMessages()),
            $this->files,
            new LongRunningHelper($this->createStub(ConnectionRegistry::class))
        );
    }

    private function service(
        string $fingerprint,
        ?JobExecutionAgentInterface $agent = null,
        ?JobRunRepositoryInterface $jobRuns = null
    ): AdHocImportCheckService {
        $dryRun = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $dryRun->method('fingerprint')->willReturn($fingerprint);
        $security = $this->createStub(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn(AdHocRunFixtures::user());

        return new AdHocImportCheckService(
            $security,
            $dryRun,
            $this->files,
            $agent ?? $this->createMock(JobExecutionAgentInterface::class),
            $jobRuns ?? $this->createMock(JobRunRepositoryInterface::class)
        );
    }

    private function settings(): AdHocImportDryRunParameters
    {
        return new AdHocImportDryRunParameters(3, 'PROD', AdHocImportDryRunParameters::MATCH_BY_FIELD, 'sku', 'sku');
    }

    private function path(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ad-hoc-check-test-');
        $this->paths[] = $path;

        return $path;
    }
}

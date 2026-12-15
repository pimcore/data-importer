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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckHandler;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckJobs;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckProgress;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckStatus;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\StoredRows;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\UnreadableCheckException;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportCheckService;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobRunStates;
use Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;

/**
 * The check of a file as its user starts and reads it, and when a run may start from it; without the engine.
 */
final class AdHocCheckServiceTest extends Unit
{
    use AdHocCheckFiles;

    private const string REFUSAL = 'Column sku is not in the file';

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

        $this->assertSame([0 => [], 1 => []], iterator_to_array($skip->imported));
        $this->assertSame(2, $skip->total);
        $this->assertSame(
            [0 => [], 1 => [], 3 => [1]],
            iterator_to_array($withoutInvalid->imported),
            'by the row number each was stored with, with the value it leaves out'
        );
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
            CheckRecord::running(self::CHECK_ID, self::FINGERPRINT)
        );

        $this->expectException(InvalidArgumentException::class);
        $this->service(self::FINGERPRINT)->forRun(
            AdHocRunFixtures::user(),
            $this->fileId,
            $this->settings(),
            AdHocImportDryRunServiceInterface::SKIP_ROWS
        );
    }

    public function testStartingACheckCancelsTheOneGoingAndStartsAJobForTheUser(): void
    {
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running(self::CHECK_ID, 'a')->withJobRun(41)
        );
        $running = new JobRun(AdHocRunFixtures::USER_ID);
        $running->setState(JobRunStates::RUNNING);
        $started = $this->createMock(JobRun::class);
        $started->method('getId')->willReturn(42);

        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->once())->method('cancelJobRun')->with(41);
        $agent->expects($this->once())->method('startJobExecution')->willReturnCallback(
            function (Job $job, ?int $ownerId) use ($started): JobRun {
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
        $this->assertNotSame(self::CHECK_ID, $check?->checkId);
        $this->assertSame(42, $check->jobRunId);
        $this->assertSame(self::FINGERPRINT, $check->fingerprint);
    }

    public function testStartingACheckCancelsTheOneStillQueued(): void
    {
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running(self::CHECK_ID, 'a')->withJobRun(41)
        );
        $queued = new JobRun(AdHocRunFixtures::USER_ID);
        $queued->setState(JobRunStates::NOT_STARTED);
        $started = $this->createMock(JobRun::class);
        $started->method('getId')->willReturn(42);
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->expects($this->once())->method('cancelJobRun')->with(41);
        $agent->method('startJobExecution')->willReturn($started);
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        $jobRuns->method('getJobRunById')->willReturn($queued);

        $this->service(self::FINGERPRINT, $agent, $jobRuns)->start($this->fileId, $this->settings());
    }

    public function testACheckWhoseJobCannotStartFailsInsteadOfRunningForGood(): void
    {
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->method('startJobExecution')->willThrowException(new \RuntimeException('transport down'));
        $service = $this->service(self::FINGERPRINT, $agent);

        try {
            $service->start($this->fileId, $this->settings());
            $this->fail('the request reports the job that did not start');
        } catch (\RuntimeException $exception) {
            $this->assertSame('transport down', $exception->getMessage());
        }

        $status = $service->status($this->fileId);
        $this->assertSame(
            [CheckStatus::Failed->value, CheckRunner::UNEXPECTED],
            [$status->getState(), $status->getError()]
        );
    }

    public function testAJobItsCheckCannotTakeIsCancelled(): void
    {
        $started = $this->createMock(JobRun::class);
        $started->method('getId')->willReturn(42);
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->method('startJobExecution')->willReturnCallback(function () use ($started): JobRun {
            $record = $this->storage . '/' . AdHocRunFixtures::USER_ID . '/' . $this->fileId . '.check.json';
            file_put_contents($record, '{');

            return $started;
        });
        $agent->expects($this->once())->method('cancelJobRun')->with(42);
        $queued = new JobRun(AdHocRunFixtures::USER_ID);
        $queued->setState(JobRunStates::NOT_STARTED);
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        $jobRuns->method('getJobRunById')->willReturn($queued);

        $this->expectException(UnreadableCheckException::class);
        $this->service(self::FINGERPRINT, $agent, $jobRuns)->start($this->fileId, $this->settings());
    }

    public function testTheStateOfACheckGoesByItsRecordAndItsUsersJobRun(): void
    {
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running(self::CHECK_ID, 'a')->withJobRun(41)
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

        $this->files->failCheck(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID, self::REFUSAL);
        $failed = $service->status($this->fileId);
        $this->assertSame(
            [CheckStatus::Failed->value, self::REFUSAL],
            [$failed->getState(), $failed->getError()]
        );
    }

    public function testAJobRunFinishedWithoutAResultFailsTheCheckAndOneWithItIsDone(): void
    {
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running(self::CHECK_ID, self::FINGERPRINT)->withJobRun(41)
        );
        $jobRun = new JobRun(AdHocRunFixtures::USER_ID);
        $jobRun->setState(JobRunStates::FINISHED);
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        $jobRuns->method('getJobRunById')->willReturn($jobRun);
        $service = $this->service(self::FINGERPRINT, jobRuns: $jobRuns);

        $ended = $service->status($this->fileId);
        $this->assertSame(
            [CheckStatus::Failed->value, 41, 'The check ended without a result.'],
            [$ended->getState(), $ended->getJobRunId(), $ended->getError()],
            'not running for ever'
        );

        $this->finishCheck();
        $this->assertSame(CheckStatus::Done->value, $service->status($this->fileId)->getState());
    }

    public function testACheckWhoseWorkerStoppedGettingOnFailsAndItsWorkerCannotTakeThatBack(): void
    {
        $jobRun = new JobRun(AdHocRunFixtures::USER_ID);
        $jobRun->setState(JobRunStates::RUNNING);
        $jobRun->setContext(['processedRows' => 17000, 'totalRows' => 20000]);
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        $jobRuns->method('getJobRunById')->willReturn($jobRun);
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        // its job ends with it, not once its message comes back
        $agent->expects($this->once())->method('cancelJobRun')->with(41);
        $service = $this->service(self::FINGERPRINT, $agent, $jobRuns);
        $taken = CheckRecord::running(self::CHECK_ID, 'a')->withJobRun(41);

        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, $taken);
        $this->assertSame(CheckStatus::Running->value, $service->status($this->fileId)->getState(), 'not taken yet');
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, $taken->asStarted(time() - 299));
        $this->assertSame(CheckStatus::Running->value, $service->status($this->fileId)->getState(), 'got on lately');

        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, $taken->asStarted(time() - 300));
        $stalled = $service->status($this->fileId);

        $this->assertSame(
            [CheckStatus::Failed->value, 41, CheckRunner::UNEXPECTED],
            [$stalled->getState(), $stalled->getJobRunId(), $stalled->getError()]
        );
        $this->assertFalse(
            $this->files->checkMoved(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID, time()),
            'its worker, back late, stops at its next block'
        );
        $writer = $this->writtenCheck();
        $writer->close();
        $this->assertFalse($this->files->finishCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            $taken->done($writer->summary($this->plan([]))),
            $writer->rowsPath,
            $writer->rowsPath
        ));
        $this->assertFalse($this->files->failCheck(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID, 'late'));
        $this->assertSame(CheckRunner::UNEXPECTED, $service->status($this->fileId)->getError());
    }

    public function testAStalledCheckFailsEvenWhenItsJobCannotBeCancelled(): void
    {
        $jobRun = new JobRun(AdHocRunFixtures::USER_ID);
        $jobRun->setState(JobRunStates::RUNNING);
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        $jobRuns->method('getJobRunById')->willReturn($jobRun);
        $agent = $this->createMock(JobExecutionAgentInterface::class);
        $agent->method('cancelJobRun')->willThrowException(new \RuntimeException('database gone'));
        $taken = CheckRecord::running(self::CHECK_ID, 'a')->withJobRun(41)->asStarted(time() - 300);
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, $taken);

        $stalled = $this->service(self::FINGERPRINT, $agent, $jobRuns)->status($this->fileId);

        $this->assertSame(
            [CheckStatus::Failed->value, CheckRunner::UNEXPECTED],
            [$stalled->getState(), $stalled->getError()]
        );
    }

    public function testACheckTakenBeforeItsJobWasRecordedFailsOnceItsWorkerStops(): void
    {
        $service = $this->service(self::FINGERPRINT);
        $taken = CheckRecord::running(self::CHECK_ID, 'a');

        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, $taken->asStarted(time() - 299));
        $this->assertSame(CheckStatus::Running->value, $service->status($this->fileId)->getState(), 'got on lately');

        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, $taken->asStarted(time() - 300));
        $stalled = $service->status($this->fileId);

        $this->assertSame(
            [CheckStatus::Failed->value, CheckRunner::UNEXPECTED],
            [$stalled->getState(), $stalled->getError()]
        );
    }

    public function testAWorkerThatGetsOnWhileItsCheckIsFoundStalledKeepsItRunning(): void
    {
        $jobRun = new JobRun(AdHocRunFixtures::USER_ID);
        $jobRun->setState(JobRunStates::RUNNING);
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        // the status reads the record, then the job run: the worker's heartbeat lands in between
        $jobRuns->method('getJobRunById')->willReturnCallback(function () use ($jobRun): JobRun {
            $this->files->checkMoved(AdHocRunFixtures::USER_ID, $this->fileId, self::CHECK_ID, time());

            return $jobRun;
        });
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running(self::CHECK_ID, 'a')->withJobRun(41)->asStarted(time() - 300)
        );

        $status = $this->service(self::FINGERPRINT, jobRuns: $jobRuns)->status($this->fileId);

        $this->assertSame([CheckStatus::Running->value, null], [$status->getState(), $status->getError()]);
        $this->assertSame(
            CheckState::Running,
            $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId)?->state,
            'the worker at work goes on'
        );
    }

    public function testACheckReplacedWhileItIsFoundStalledReportsTheNewCheck(): void
    {
        $jobRun = new JobRun(AdHocRunFixtures::USER_ID);
        $jobRun->setState(JobRunStates::RUNNING);
        $jobRuns = $this->createMock(JobRunRepositoryInterface::class);
        $replaced = false;
        // the status reads the stalled record, then the job run: another tab starts a new check in between
        $jobRuns->method('getJobRunById')->willReturnCallback(function () use ($jobRun, &$replaced): JobRun {
            if (!$replaced) {
                $replaced = true;
                $this->files->startCheck(
                    AdHocRunFixtures::USER_ID,
                    $this->fileId,
                    CheckRecord::running('new-check', 'a')->withJobRun(42)
                );
            }

            return $jobRun;
        });
        $this->files->startCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running(self::CHECK_ID, 'a')->withJobRun(41)->asStarted(time() - 300)
        );

        $status = $this->service(self::FINGERPRINT, jobRuns: $jobRuns)->status($this->fileId);

        $this->assertSame(
            [CheckStatus::Running->value, 42, null],
            [$status->getState(), $status->getJobRunId(), $status->getError()]
        );
        $this->assertSame(
            CheckState::Running,
            $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId)?->state,
            'the new check goes on'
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

    private function service(
        string $fingerprint,
        ?JobExecutionAgentInterface $agent = null,
        ?JobRunRepositoryInterface $jobRuns = null
    ): AdHocImportCheckService {
        $dryRun = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $dryRun->method('fingerprint')->willReturn($fingerprint);
        $security = $this->createStub(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn(AdHocRunFixtures::user());

        $jobs = new CheckJobs(
            $agent ?? $this->createMock(JobExecutionAgentInterface::class),
            $jobRuns ?? $this->createMock(JobRunRepositoryInterface::class)
        );

        return new AdHocImportCheckService(
            $security,
            $dryRun,
            $this->files,
            $jobs,
            new CheckProgress($this->files, $jobs),
            new StoredRows($this->files)
        );
    }
}

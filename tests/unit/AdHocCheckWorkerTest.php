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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\ActingUser;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckHandler;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckMessage;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Extractor\JobRunExtractorInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Model\User;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/**
 * What a worker checks before it checks a file.
 */
final class AdHocCheckWorkerTest extends Unit
{
    private const string FILE_ID = '123e4567-e89b-12d3-a456-426614174000';

    public function testACheckStartedAgainByAnotherUserIsRefused(): void
    {
        $handler = $this->handler($this->jobRun(AdHocRunFixtures::USER_ID + 1), AdHocRunFixtures::user());

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->expectExceptionMessage('started by another user');
        $handler(new CheckMessage(9, 0));
    }

    public function testACheckOfAnInactiveUserIsRefused(): void
    {
        $user = AdHocRunFixtures::user();
        $user->setActive(false);
        $handler = $this->handler($this->jobRun(AdHocRunFixtures::USER_ID), $user);

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->expectExceptionMessage('gone or inactive');
        $handler(new CheckMessage(9, 0));
    }

    private function jobRun(int $ownerId): JobRun
    {
        $jobRun = $this->createMock(JobRun::class);
        $jobRun->method('getId')->willReturn(9);
        $jobRun->method('getOwnerId')->willReturn($ownerId);
        $step = new JobStep(CheckHandler::JOB_NAME, CheckMessage::class, '', []);
        $jobRun->method('getJob')->willReturn(new Job(CheckHandler::JOB_NAME, [$step], [], [
            CheckHandler::ENV_USER => AdHocRunFixtures::USER_ID,
            CheckHandler::ENV_FILE => self::FILE_ID,
            CheckHandler::ENV_CHECK => 'check-1',
            CheckHandler::ENV_PARAMETERS => [],
        ]));

        return $jobRun;
    }

    private function handler(JobRun $jobRun, User $user): CheckHandler
    {
        $dryRun = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $dryRun->expects($this->never())->method('checkInBlocks');
        $users = $this->createStub(UserResolverInterface::class);
        $users->method('getById')->willReturn($user);
        $runner = new CheckRunner(
            $dryRun,
            new DryRunner(
                new MappingApplicationScope(),
                AdHocRunFixtures::dryRunMessages(),
                AdHocRunFixtures::rowRights()
            ),
            AdHocCsvFiles::store(sys_get_temp_dir()),
            new WorkerMemory(new LongRunningHelper($this->createStub(ConnectionRegistry::class))),
            new NullLogger(),
            new NativeClock()
        );

        $handler = new CheckHandler($runner, $users, new ActingUser(new TokenStorage()));
        $extractor = $this->createStub(JobRunExtractorInterface::class);
        $extractor->method('getJobRun')->willReturn($jobRun);
        $handler->setJobRunExtractor($extractor);
        $agent = $this->createStub(JobExecutionAgentInterface::class);
        $agent->method('isRunning')->willReturn(true);
        $handler->setJobExecutionAgent($agent);

        return $handler;
    }
}

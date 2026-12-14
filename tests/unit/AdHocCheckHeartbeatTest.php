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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatch;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatcherInterface;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatchOutcome;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Helper\LongRunningHelper;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * A block slower than the limit a check may go without getting on: its worker tells it is at work between rows.
 */
final class AdHocCheckHeartbeatTest extends Unit
{
    use AdHocCheckFiles;

    private const int ROWS = 500;

    // the limit CheckProgress fails a check by
    private const int STALLED_AFTER_SECONDS = 300;

    private ?KernelInterface $previousKernel = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storeFile();
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running(self::CHECK_ID, 'a'));

        // a dry run collects garbage through the container
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn($this->longRunningHelper());
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $this->previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
        \Pimcore::setKernel($kernel);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
        $this->removeFiles();
        parent::tearDown();
    }

    public function testABlockOfASecondPerRowNeverLooksStalledAndIsNotWrittenPerRow(): void
    {
        $clock = new MockClock();
        $silent = [];
        $moved = [];
        $matcher = new class(function () use ($clock, &$silent, &$moved): void {
            $clock->sleep(1);
            $now = $clock->now()->getTimestamp();
            $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
            $silent[] = $check?->stalled($now, self::STALLED_AFTER_SECONDS);
            $moved[(string) $check?->movedAt] = true;
        }) implements RowMatcherInterface {
            /** @param \Closure(): void $row */
            public function __construct(
                private readonly \Closure $row,
            ) {
            }

            public function match(array $row, int $rowNumber): RowMatch
            {
                ($this->row)();

                return new RowMatch(RowMatchOutcome::InvalidValue, (string) ($row['sku'] ?? ''));
            }
        };

        $kept = $this->runner($matcher, $clock)->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            self::CHECK_ID,
            $this->settings(),
            static fn (): bool => true
        );

        $this->assertTrue($kept, 'the worker was not stopped');
        $this->assertSame(CheckState::Done, $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId)?->state);
        $this->assertNotContains(true, $silent, 'no row of the 500 seconds finds the check stalled');
        $this->assertLessThanOrEqual(18, count($moved), 'a write every 30 seconds, not one per row');
    }

    private function runner(RowMatcherInterface $matcher, MockClock $clock): CheckRunner
    {
        $rows = array_map(static fn (int $index): array => ['sku' => 'AO-' . $index], range(1, self::ROWS));
        $dryRun = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $dryRun->method('checkInBlocks')->willReturn(new CheckBlocks(
            $this->block($matcher, []),
            self::ROWS,
            'a',
            new \ArrayIterator([0 => $this->block($matcher, $rows)])
        ));

        return new CheckRunner(
            $dryRun,
            new DryRunner(
                new MappingApplicationScope(),
                AdHocRunFixtures::dryRunMessages(),
                AdHocRunFixtures::rowRights()
            ),
            $this->files,
            new WorkerMemory($this->longRunningHelper()),
            new NullLogger(),
            $clock
        );
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function block(RowMatcherInterface $matcher, array $rows): ImportPlan
    {
        return new ImportPlan(
            new DryRunPlan($rows, 2, $matcher, [], [], 'SKU', '/Products', '/Products/New', AdHocRunFixtures::user()),
            $rows,
            2,
            ['sku' => 'SKU'],
            'SKU',
            4,
            null
        );
    }

    private function longRunningHelper(): LongRunningHelper
    {
        $helper = new LongRunningHelper($this->createStub(ConnectionRegistry::class));
        $helper->setLogger(new NullLogger());

        return $helper;
    }
}

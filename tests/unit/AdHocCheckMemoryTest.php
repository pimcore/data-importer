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
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ConnectionRegistry;
use Generator;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckBlocks;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatch;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatcherInterface;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatchOutcome;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Helper\LongRunningHelper;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bridge\Doctrine\Middleware\Debug\Middleware;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * A check of a large file holds after each block what that block needs, not what the blocks before it looked up:
 * a debug kernel's profiler keeps every query until the message ends, and a check is one message.
 */
final class AdHocCheckMemoryTest extends Unit
{
    use AdHocCheckFiles;

    private const int BLOCK_SIZE = 500;

    private ?KernelInterface $previousKernel = null;

    private DebugDataHolder $queries;

    private Stopwatch $stopwatch;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The lookups go to an SQLite database.');
        }
        $this->storeFile();
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running(self::CHECK_ID, 'a'));

        // a dry run collects garbage through the container
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn($this->longRunningHelper());
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $this->previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
        \Pimcore::setKernel($kernel);

        $this->queries = new DebugDataHolder();
        $this->stopwatch = new Stopwatch(true);
        $this->connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            (new Configuration())->setMiddlewares([new Middleware($this->queries, $this->stopwatch)])
        );
        $this->connection->executeStatement('CREATE TABLE objects (id INTEGER, series TEXT)');
    }

    protected function tearDown(): void
    {
        if (isset($this->storage)) {
            (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
            $this->removeFiles();
        }
        parent::tearDown();
    }

    public function testAfterEachBlockNeitherTheProfilerNorTheRuntimeCacheHoldsWhatItLookedUp(): void
    {
        $held = [];

        $kept = $this->runner(1_500)->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            self::CHECK_ID,
            $this->settings(),
            function (int $processed) use (&$held): bool {
                if ($processed > 0) {
                    $held[$processed] = [
                        count($this->queries->getData()['default'] ?? []),
                        count($this->stopwatch->getSectionEvents('__root__')),
                        RuntimeCache::isRegistered('object_' . $processed),
                    ];
                }

                return true;
            }
        );

        $this->assertTrue($kept);
        $this->assertSame(
            [500 => [0, 0, false], 1000 => [0, 0, false], 1500 => [0, 0, false]],
            $held,
            'every row looked up and cached its object; none of it outlives its block'
        );
    }

    public function testTheMemoryOfALargeCheckStaysWhatItsFirstBlockTook(): void
    {
        $used = [];

        $this->runner(20_000)->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            self::CHECK_ID,
            $this->settings(),
            static function (int $processed) use (&$used): bool {
                $used[$processed] = memory_get_usage();

                return true;
            }
        );

        $growth = $used[20_000] - $used[self::BLOCK_SIZE];
        codecept_debug(sprintf(
            'after block 1: %.1f MB, after block 40: %.1f MB, peak %.1f MB',
            $used[self::BLOCK_SIZE] / 1048576,
            $used[20_000] / 1048576,
            memory_get_peak_usage() / 1048576
        ));
        // unbounded, the 19,500 lookups of the later blocks would keep about 30 MB
        $this->assertLessThan(2 * 1048576, $growth, 'the 39 blocks after the first add nothing that stays');
    }

    private function runner(int $rows): CheckRunner
    {
        $dryRun = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $dryRun->method('checkInBlocks')->willReturn(
            new CheckBlocks($this->block([], 0), $rows, 'a', $this->blocks($rows))
        );

        return new CheckRunner(
            $dryRun,
            new DryRunner(
                new MappingApplicationScope(),
                AdHocRunFixtures::dryRunMessages(),
                AdHocRunFixtures::rowRights()
            ),
            $this->files,
            new WorkerMemory($this->longRunningHelper(), $this->queries, $this->stopwatch),
            new NullLogger(),
            new NativeClock()
        );
    }

    /**
     * @return Generator<int, ImportPlan>
     */
    private function blocks(int $rows): Generator
    {
        for ($offset = 0; $offset < $rows; $offset += self::BLOCK_SIZE) {
            $block = [];
            for ($index = $offset + 1; $index <= min($rows, $offset + self::BLOCK_SIZE); ++$index) {
                $block[] = ['sku' => sprintf('AO-E%05d', $index)];
            }

            yield $offset => $this->block($block, $offset);
        }
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function block(array $rows, int $offset): ImportPlan
    {
        return new ImportPlan(
            new DryRunPlan(
                $rows,
                2 + $offset,
                $this->matcher(),
                [],
                [],
                'SKU',
                '/Products',
                '/Products/New',
                AdHocRunFixtures::user()
            ),
            $rows,
            2 + $offset,
            ['sku' => 'SKU'],
            'SKU',
            4,
            null
        );
    }

    /**
     * Looks every row up and caches what it found under the row's position, as loading an object would.
     */
    private function matcher(): RowMatcherInterface
    {
        return new class($this->connection) implements RowMatcherInterface {
            public function __construct(
                private readonly Connection $connection,
            ) {
            }

            public function match(array $row, int $rowNumber): RowMatch
            {
                $value = (string) ($row['sku'] ?? '');
                $this->connection->fetchFirstColumn('SELECT id FROM objects WHERE series = ?', [$value]);
                RuntimeCache::set('object_' . ($rowNumber - 1), str_repeat('o', 1024));

                return new RowMatch(RowMatchOutcome::InvalidValue, $value);
            }
        };
    }

    private function longRunningHelper(): LongRunningHelper
    {
        $helper = new LongRunningHelper($this->createStub(ConnectionRegistry::class));
        $helper->setLogger(new NullLogger());

        return $helper;
    }
}

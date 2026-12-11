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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckBlocks;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckState;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileType;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatch;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatcherInterface;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatchOutcome;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Pimcore\Bundle\DataImporterBundle\Tests\UnitTester;
use Pimcore\Helper\LongRunningHelper;
use RuntimeException;

/**
 * The background check over its blocks: a booted kernel, as the dry runner cleans up through it; no objects.
 */
final class AdHocCheckRunnerTest extends Unit
{
    private const array COLUMNS = ['sku' => 'SKU'];

    protected UnitTester $tester;

    private string $storage;

    private FileStore $files;

    private string $fileId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/' . uniqid('ad-hoc-check-runner-test-', true);
        mkdir($this->storage);
        $this->files = AdHocCsvFiles::store($this->storage);
        $source = (string) tempnam(sys_get_temp_dir(), 'ad-hoc-check-runner-test-');
        file_put_contents($source, "sku\nA\nB\nA\nC\nD\n");
        $this->fileId = $this->files->store(AdHocRunFixtures::USER_ID, FileType::Csv, $source);
        @unlink($source);
        $this->files->startCheck(AdHocRunFixtures::USER_ID, $this->fileId, CheckRecord::running('check-1', 'a'));
    }

    protected function tearDown(): void
    {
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

    public function testAValueABlockApartIsFoundTwiceAndProgressIsToldPerBlock(): void
    {
        $matcher = $this->matcher();
        $progress = [];

        $blocks = [[['sku' => 'A'], ['sku' => 'B']], [['sku' => 'A'], ['sku' => 'C']], [['sku' => 'D']]];
        $kept = $this->runner($this->blocks($matcher, $blocks))
            ->run(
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
        $this->assertSame([[0, 5], [2, 5], [4, 5], [5, 5]], $progress);
        $rows = iterator_to_array($this->files->checkRows(AdHocRunFixtures::USER_ID, $this->fileId), false);
        $this->assertSame([2, 3, 4, 5, 6], array_column($rows, 'row'), 'numbered on across blocks');
        $this->assertStringContainsString('"{{row}}":"2"', (string) $rows[2]['error'], 'row 4 repeats row 2');
        $check = $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(CheckState::Done, $check?->state);
        $this->assertSame(5, $check->summary?->rowCount);
        $this->assertSame(5, $check->summary->withErrors);
    }

    public function testACheckCancelledBetweenBlocksKeepsNothing(): void
    {
        $kept = $this->runner($this->blocks($this->matcher(), [[['sku' => 'A']], [['sku' => 'B']]]))->run(
            AdHocRunFixtures::user(),
            $this->fileId,
            'check-1',
            $this->settings(),
            static fn (int $processed): bool => $processed === 0
        );

        $this->assertFalse($kept);
        $this->assertSame([], iterator_to_array($this->files->checkRows(AdHocRunFixtures::USER_ID, $this->fileId)));
        $this->assertSame(
            CheckState::Running,
            $this->files->findCheck(AdHocRunFixtures::USER_ID, $this->fileId)?->state
        );
    }

    public function testAFileThatFailsInABlockFailsTheCheck(): void
    {
        $blocks = (function (): \Generator {
            yield 0 => $this->block($this->matcher(), [['sku' => 'A']], 0);

            throw new RuntimeException('the file went away');
        })();

        $runner = $this->runner(new CheckBlocks($this->block($this->matcher(), [], 0), 2, 'a', $blocks));

        try {
            $runner->run(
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
        $this->assertSame([], iterator_to_array($this->files->checkRows(AdHocRunFixtures::USER_ID, $this->fileId)));
    }

    /**
     * What a value finds: nothing to import, but a value an earlier row had is reported as that row's.
     */
    private function matcher(): RowMatcherInterface
    {
        return new class() implements RowMatcherInterface {
            /** @var array<string, int> */
            private array $rowByValue = [];

            public function match(array $row, int $rowNumber): RowMatch
            {
                $value = (string) ($row['sku'] ?? '');
                if (isset($this->rowByValue[$value])) {
                    return new RowMatch(
                        RowMatchOutcome::DuplicateInFile,
                        $value,
                        firstRow: $this->rowByValue[$value]
                    );
                }
                $this->rowByValue[$value] = $rowNumber;

                return new RowMatch(RowMatchOutcome::InvalidValue, $value);
            }
        };
    }

    /**
     * @param list<list<array<string, string>>> $blocks
     */
    private function blocks(RowMatcherInterface $matcher, array $blocks): CheckBlocks
    {
        $planned = [];
        $offset = 0;
        foreach ($blocks as $rows) {
            $planned[$offset] = $this->block($matcher, $rows, $offset);
            $offset += count($rows);
        }

        return new CheckBlocks($this->block($matcher, [], 0), $offset, 'a', $planned);
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function block(RowMatcherInterface $matcher, array $rows, int $offset): ImportPlan
    {
        return new ImportPlan(
            new DryRunPlan(
                $rows,
                2 + $offset,
                $matcher,
                [],
                [],
                'SKU',
                '/Products',
                '/Products/New',
                AdHocRunFixtures::user()
            ),
            $rows,
            2 + $offset,
            self::COLUMNS,
            'SKU',
            4,
            null
        );
    }

    private function runner(CheckBlocks $blocks): CheckRunner
    {
        $dryRun = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $dryRun->method('checkInBlocks')->willReturn($blocks);

        return new CheckRunner(
            $dryRun,
            new DryRunner(
                $this->tester->grabService(MappingApplicationScope::class),
                AdHocRunFixtures::dryRunMessages()
            ),
            $this->files,
            $this->tester->grabService(LongRunningHelper::class)
        );
    }

    private function settings(): AdHocImportDryRunParameters
    {
        return new AdHocImportDryRunParameters(3, 'PROD', AdHocImportDryRunParameters::MATCH_BY_FIELD, 'sku', 'sku');
    }
}

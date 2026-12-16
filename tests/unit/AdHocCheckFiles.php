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

use FilesystemIterator;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckResultWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileType;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * An uploaded file of four rows and the check of it, for the tests of the background check.
 */
trait AdHocCheckFiles
{
    private const string FINGERPRINT = 'fingerprint-1';

    private const string CHECK_ID = 'check-1';

    private string $storage;

    private FileStore $files;

    private string $fileId;

    /** @var list<string> */
    private array $paths = [];

    private function storeFile(): void
    {
        $this->storage = sys_get_temp_dir() . '/' . uniqid('ad-hoc-check-test-', true);
        mkdir($this->storage);
        $this->files = AdHocCsvFiles::store($this->storage);
        $source = $this->path();
        file_put_contents($source, "sku,name\nA,x\nB,y\nC,z\nD,w\n");
        $this->fileId = $this->files->store(AdHocRunFixtures::USER_ID, FileType::Csv, $source);
    }

    private function removeFiles(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->storage, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->storage);
    }

    /**
     * @return list<string> the names of the stored files
     */
    private function stored(): array
    {
        return array_map('basename', glob($this->storage . '/' . AdHocRunFixtures::USER_ID . '/*') ?: []);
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
        $writer->add($this->plan(array_slice($rows, 2), 2), array_slice($results, 2));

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
            CheckRecord::running(self::CHECK_ID, self::FINGERPRINT)
        );
        $writer = $this->writtenCheck();
        $skipped = $this->path();
        $writer->writeSkippedRows(['sku' => 'SKU', 'name' => 'Name'], $skipped);
        $writer->close();
        $this->assertTrue($this->files->finishCheck(
            AdHocRunFixtures::USER_ID,
            $this->fileId,
            CheckRecord::running(self::CHECK_ID, self::FINGERPRINT)->done($writer->summary($this->plan([]))),
            $writer->rowsPath,
            $skipped
        ));
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function plan(array $rows, int $offset = 0): ImportPlan
    {
        $plan = AdHocRunFixtures::plan([], [], rows: $rows);

        return new ImportPlan(
            $plan->dryRun,
            $rows,
            $plan->firstRowNumber + $offset,
            $plan->columns,
            $plan->matchColumn,
            $plan->newObjectFolderId,
            $plan->configuration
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

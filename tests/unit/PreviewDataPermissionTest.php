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

namespace Pimcore\Bundle\DataImporterBundle\Tests;

use Codeception\Test\Unit;
use League\Flysystem\FilesystemOperator;
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\InterpreterFactory;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\DataLoaderFactory;
use Pimcore\Bundle\DataImporterBundle\Hydrator\PreviewHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewEventApplier;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewService;
use Pimcore\Bundle\DataImporterBundle\Schema\ColumnHeadersResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\PreviewDataService;
use Pimcore\Bundle\DataImporterBundle\Settings\ConfigurationPreparationService;
use Pimcore\Bundle\DataImporterBundle\Tests\unit\PreviewConfigurationFixtureTrait;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The data preview runs the stored configuration for a user who may not update it.
 */
class PreviewDataPermissionTest extends Unit
{
    use PreviewConfigurationFixtureTrait;

    protected function _after(): void
    {
        $this->deleteStoredConfiguration();
    }

    /**
     * @param list<array<string, mixed>> $received the prepared configurations the hydrator gets
     */
    private function buildPreviewDataService(bool $update, array &$received): PreviewDataService
    {
        $hydrator = $this->createStub(PreviewHydratorInterface::class);
        $hydrator->method('loadAvailableColumnHeaders')->willReturnCallback(
            function (string $name, array $preparedConfig) use (&$received): array {
                $received[] = $preparedConfig;

                return [];
            }
        );
        $hydrator->method('hydrateColumnHeaders')->willReturn(new ColumnHeadersResponse([]));

        return new PreviewDataService(
            $hydrator,
            new PreviewService($this->createStub(FilesystemOperator::class)),
            $this->security(),
            new ConfigurationPreparationService(),
            new DataLoaderFactory([]),
            new InterpreterFactory([]),
            new EventDispatcher(),
            new PreviewEventApplier(new EventDispatcher()),
            $this->previewAccess($update),
        );
    }

    public function testReadOnlyUserColumnHeadersUseStoredConfiguration(): void
    {
        $this->storeConfiguration();
        $received = [];

        $this->buildPreviewDataService(false, $received)->loadColumnHeaders(
            $this->configName,
            ['interpreterConfig' => self::SUBMITTED_INTERPRETER]
        );

        $this->assertCount(1, $received);
        $this->assertSame(self::STORED_INTERPRETER, $received[0]['interpreterConfig']);
    }

    public function testUserWithUpdateColumnHeadersKeepSubmittedConfiguration(): void
    {
        $this->storeConfiguration();
        $received = [];

        $this->buildPreviewDataService(true, $received)->loadColumnHeaders(
            $this->configName,
            ['interpreterConfig' => self::SUBMITTED_INTERPRETER]
        );

        $this->assertCount(1, $received);
        $this->assertSame(self::SUBMITTED_INTERPRETER, $received[0]['interpreterConfig']);
    }
}

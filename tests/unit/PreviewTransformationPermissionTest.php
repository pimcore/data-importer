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
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Hydrator\TransformationHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfiguration;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfigurationFactory;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewEventApplier;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewService;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportProcessingService;
use Pimcore\Bundle\DataImporterBundle\Schema\TransformationResultPreviewsResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\TransformationService;
use Pimcore\Bundle\DataImporterBundle\Settings\ConfigurationPreparationService;
use Pimcore\Bundle\DataImporterBundle\Tests\unit\PreviewConfigurationFixtureTrait;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The transformation preview runs the stored configuration for a user who may not update it.
 */
class PreviewTransformationPermissionTest extends Unit
{
    use PreviewConfigurationFixtureTrait;

    protected function _after(): void
    {
        $this->deleteStoredConfiguration();
    }

    private function buildTransformationService(
        bool $update,
        TransformationHydratorInterface $hydrator
    ): TransformationService {
        $storage = $this->createStub(FilesystemOperator::class);
        $storage->method('fileExists')->willReturn(false);

        return new TransformationService(
            $hydrator,
            new PreviewService($storage),
            $this->security(),
            new ConfigurationPreparationService(),
            new InterpreterFactory([]),
            new MappingConfigurationFactory(new MappingConfiguration(), [], []),
            // an empty mapping has nothing to process
            (new ReflectionClass(ImportProcessingService::class))->newInstanceWithoutConstructor(),
            new EventDispatcher(),
            new PreviewEventApplier(new EventDispatcher()),
            $this->previewAccess($update),
        );
    }

    public function testReadOnlyUserPreviewUsesStoredConfiguration(): void
    {
        $this->storeConfiguration();
        $response = new TransformationResultPreviewsResponse([]);
        $hydrator = $this->createMock(TransformationHydratorInterface::class);
        $hydrator->expects($this->once())->method('hydrateResultPreviews')->with([])->willReturn($response);

        $result = $this->buildTransformationService(false, $hydrator)->loadTransformationResultPreviews(
            $this->configName,
            ['interpreterConfig' => self::SUBMITTED_INTERPRETER, 'mappingConfig' => self::SUBMITTED_MAPPING],
            0
        );

        $this->assertSame($response, $result);
    }

    public function testUserWithUpdateKeepsSubmittedConfiguration(): void
    {
        $this->storeConfiguration();
        $hydrator = $this->createMock(TransformationHydratorInterface::class);
        $hydrator->expects($this->never())->method('hydrateResultPreviews');

        $this->expectException(InvalidConfigurationException::class);
        $this->buildTransformationService(true, $hydrator)->loadTransformationResultPreviews(
            $this->configName,
            ['interpreterConfig' => self::SUBMITTED_INTERPRETER, 'mappingConfig' => self::SUBMITTED_MAPPING],
            0
        );
    }
}

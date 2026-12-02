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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\Hydrator\ConfigurationDetailHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\ConfigurationService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;
use Pimcore\Security\User\TokenStorageUserResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

class ConfigurationServiceWriteTargetTest extends Unit
{
    private ?KernelInterface $previousKernel = null;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
        $this->directory = sys_get_temp_dir() . '/' . uniqid('data-importer-write-target-', true);
        (new Filesystem())->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    public function testAnUpdateIsRefusedWhileTheWriteTargetIsDisabled(): void
    {
        $this->assertUpdateIsRefused('disabled', true);
    }

    public function testAnUpdateIsRefusedWhileTheSymfonyConfigTargetRunsWithoutDebug(): void
    {
        $this->assertUpdateIsRefused('symfony-config', false);
    }

    public function testAnUpdateOfAConfigurationFromAConfigFileIsRefusedWhileTheTargetIsTheSettingsStore(): void
    {
        $this->assertUpdateIsRefused('settings-store', true);
    }

    private function assertUpdateIsRefused(string $writeTarget, bool $debug): void
    {
        // the data access object caches loaded configurations per name for the whole run
        $name = uniqid('write-target-import-', false);
        $this->installKernel($name, $writeTarget, $debug);

        $hydrator = $this->createMock(ConfigurationDetailHydratorInterface::class);
        $hydrator->expects($this->never())->method('hydrate');

        try {
            (new ConfigurationService($hydrator))->saveConfiguration(
                $name,
                ['general' => ['name' => $name, 'type' => 'dataImporterDataObject', 'active' => true]],
                time()
            );
            static::fail('The update was not refused.');
        } catch (NotWriteableException $exception) {
            static::assertSame(
                sprintf('Cannot update configuration "%s" as it is not writeable.', $name),
                $exception->getMessage()
            );
        }

        static::assertFileDoesNotExist($this->directory . '/' . $name . '.yaml');
    }

    private function installKernel(string $name, string $writeTarget, bool $debug): void
    {
        $dataHub = [
            'config_location' => [
                'data_hub' => [
                    'write_target' => ['type' => $writeTarget, 'options' => ['directory' => $this->directory]],
                ],
            ],
            'configurations' => [
                $name => [
                    'general' => [
                        'name' => $name,
                        'type' => 'dataImporterDataObject',
                        'path' => '',
                        'modificationDate' => 1,
                    ],
                ],
            ],
        ];

        $resolver = $this->createStub(TokenStorageUserResolver::class);
        $resolver->method('getUser')->willReturn(null);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnMap([
            [TokenStorageUserResolver::class, ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $resolver],
            ['event_dispatcher', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, new EventDispatcher()],
        ]);
        $container->method('getParameter')->willReturnMap([['pimcore_data_hub', $dataHub]]);

        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $kernel->method('isDebug')->willReturn($debug);

        \Pimcore::setKernel($kernel);
    }
}

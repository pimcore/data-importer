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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\Controller\Studio\Config\GetController;
use Pimcore\Bundle\DataImporterBundle\Hydrator\ConfigurationDetailHydrator;
use Pimcore\Bundle\DataImporterBundle\Hydrator\PreviewHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Schema\ConfigurationDetail;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\ConfigurationService;
use Pimcore\Bundle\DataImporterBundle\Settings\ConfigurationPreparationService;
use Pimcore\Security\User\TokenStorageUserResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Serializer\SerializerInterface;

class GetControllerTest extends Unit
{
    private const string HTTP_ADDRESS = 'feed:stored-secret@feed.example.com/cars.json?token=stored-token';

    private const string SCHEMA = 'https://';

    private const string MASK = '********';

    private ?KernelInterface $previousKernel = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
        parent::tearDown();
    }

    public function testTheEditorReadsTheStoredLoaderSettings(): void
    {
        static::assertSame(
            ['schema' => self::SCHEMA, 'url' => self::HTTP_ADDRESS],
            $this->loaderSettings(['schema' => self::SCHEMA, 'url' => self::HTTP_ADDRESS], false)
        );
    }

    public function testAReadOnlyViewReadsAMaskForEveryCredentialThatIsSet(): void
    {
        static::assertSame(
            ['schema' => self::SCHEMA, 'url' => self::MASK],
            $this->loaderSettings(['schema' => self::SCHEMA, 'url' => self::HTTP_ADDRESS], true)
        );
        static::assertSame(
            ['host' => self::MASK, 'username' => self::MASK, 'password' => '', 'remotePath' => '/cars.csv'],
            $this->loaderSettings(
                ['host' => 'files.example.com', 'username' => 'feed', 'password' => '', 'remotePath' => '/cars.csv'],
                true
            )
        );
    }

    /**
     * @param array<string, string> $settings
     *
     * @return array<string, string> as the response carries them
     */
    private function loaderSettings(array $settings, bool $maskCredentials): array
    {
        // the data access object caches loaded configurations per name for the whole run
        $name = uniqid('read-import-', false);
        $this->installKernel($name, $settings);

        $sent = null;
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(static function (mixed $detail) use (&$sent): string {
            $sent = $detail;

            return '{}';
        });

        (new GetController($serializer, new ConfigurationService(new ConfigurationDetailHydrator(
            new ConfigurationPreparationService(),
            $this->createStub(PreviewHydratorInterface::class),
            new EventDispatcher(),
        ))))->getConfiguration($name, $maskCredentials);

        static::assertInstanceOf(ConfigurationDetail::class, $sent);

        return $sent->getConfiguration()['loaderConfig']['settings'];
    }

    /**
     * @param array<string, string> $settings
     */
    private function installKernel(string $name, array $settings): void
    {
        $resolver = $this->createStub(TokenStorageUserResolver::class);
        $resolver->method('getUser')->willReturn(null);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnMap([
            [TokenStorageUserResolver::class, ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $resolver],
            ['event_dispatcher', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, new EventDispatcher()],
        ]);
        $container->method('getParameter')->willReturnMap([['pimcore_data_hub', [
            'config_location' => ['data_hub' => ['write_target' => ['type' => 'disabled', 'options' => []]]],
            'configurations' => [$name => [
                'general' => [
                    'name' => $name,
                    'type' => 'dataImporterDataObject',
                    'path' => '',
                    'modificationDate' => 1,
                ],
                'loaderConfig' => ['type' => 'http', 'settings' => $settings],
            ]],
        ]]]);

        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        \Pimcore::setKernel($kernel);
    }
}

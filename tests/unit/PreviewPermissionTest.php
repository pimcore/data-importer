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
use Pimcore;
use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\InterpreterFactory;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\DataLoaderFactory;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Hydrator\PreviewHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Hydrator\TransformationHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceLookupInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceQuery;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfiguration;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfigurationFactory;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\ImportAsset;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadAsset;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadDataObject;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewAccess;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewEventApplier;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewScopeResolverInterface;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewService;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportProcessingService;
use Pimcore\Bundle\DataImporterBundle\Schema\ColumnHeadersResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\TransformationResultPreviewsResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\PreviewDataService;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\TransformationService;
use Pimcore\Bundle\DataImporterBundle\Settings\ConfigurationPreparationService;
use Pimcore\Bundle\DataImporterBundle\Tool\DataObjectLoader;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Text;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Tool\SettingsStore;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as UserProxy;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class PreviewPermissionTest extends Unit
{
    private string $configName = '';

    private ?Asset $asset = null;

    private ?User $user = null;

    private ?Folder $folder = null;

    protected function _after(): void
    {
        $this->tokenStorage()->setToken(null);
        if ($this->configName !== '') {
            SettingsStore::delete($this->configName, self::SETTINGS_STORE_SCOPE);
        }
        $this->asset?->delete();
        $this->folder?->delete();
        $this->user?->delete();
    }

    private function tokenStorage(): TokenStorageInterface
    {
        $resolver = Pimcore::getContainer()->get(TokenStorageUserResolver::class);
        $property = new ReflectionProperty(TokenStorageUserResolver::class, 'tokenStorage');

        return $property->getValue($resolver);
    }

    private function login(string $name): User
    {
        $user = new User();
        $user->setName($name . uniqid());
        $user->setParentId(0);
        $user->setAdmin(false);
        $user->setActive(true);
        $user->setPermissions(['plugin_datahub_config']);
        $user->save();
        $this->user = $user;

        $proxy = new UserProxy($user);
        $this->tokenStorage()->setToken(new UsernamePasswordToken($proxy, 'pimcore_admin', $proxy->getRoles()));

        return $user;
    }

    private const string SETTINGS_STORE_SCOPE = 'pimcore_data_hub';

    private const array STORED_INTERPRETER = ['type' => 'csv', 'settings' => ['delimiter' => ';']];

    private const array SUBMITTED_INTERPRETER = ['type' => 'json', 'settings' => []];

    /** an operator that does not exist: the factory fails on it, which shows the submitted mapping ran */
    private const array SUBMITTED_MAPPING = [
        ['dataSourceIndex' => ['sku'], 'transformationPipeline' => [['type' => 'no-such-operator']]],
    ];

    private function storeConfiguration(): void
    {
        $this->configName = uniqid('previewPermissionTest_');
        $now = time();
        SettingsStore::set(
            $this->configName,
            json_encode([
                'general' => [
                    'active' => true,
                    'type' => 'dataImporterDataObject',
                    'name' => $this->configName,
                    'path' => '',
                    'createDate' => $now,
                    'modificationDate' => $now,
                ],
                'interpreterConfig' => self::STORED_INTERPRETER,
                'mappingConfig' => [],
            ], JSON_THROW_ON_ERROR),
            SettingsStore::TYPE_STRING,
            self::SETTINGS_STORE_SCOPE
        );
    }

    private function previewAccess(bool $update): PreviewAccess
    {
        $stored = $this->createStub(Configuration::class);
        $stored->method('isAllowed')->willReturnCallback(
            static fn (string $permission): bool => $permission === 'read' || ($update && $permission === 'update')
        );
        $configurations = $this->createStub(StoredConfigurationsInterface::class);
        $configurations->method('find')->willReturn($stored);

        return new PreviewAccess(
            $configurations,
            $this->createStub(PreviewScopeResolverInterface::class),
            $this->security()
        );
    }

    private function security(): SecurityServiceInterface
    {
        $user = new User();
        $user->setId(22);
        $security = $this->createStub(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);

        return $security;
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

    private function createOperator(): LoadAsset
    {
        $operator = new LoadAsset(new ApplicationLogger());
        $operator->setSettings(['loadStrategy' => 'id']);

        return $operator;
    }

    private function createAsset(): Asset
    {
        $asset = new Text();
        $asset->setFilename('preview-permission-test-' . uniqid() . '.txt');
        $asset->setParentId(1);
        $asset->setData('content');
        $asset->save();
        $this->asset = $asset;

        return $asset;
    }

    public function testLoadAssetPreviewHidesAssetWithoutViewPermission(): void
    {
        $asset = $this->createAsset();
        $this->login('previewNoView');

        $this->assertNull($this->createOperator()->process((string)$asset->getId(), true));
        $this->assertSame([], $this->createOperator()->process([(string)$asset->getId()], true));
    }

    private function createExistingAssetOperator(): ImportAsset
    {
        $operator = new ImportAsset(new ApplicationLogger());
        $operator->setSettings(['parentFolder' => '', 'useExisting' => true]);

        return $operator;
    }

    public function testImportAssetPreviewHidesExistingAssetWithoutViewPermission(): void
    {
        $asset = $this->createAsset();
        $this->login('previewNoViewImport');
        $operator = $this->createExistingAssetOperator();

        $this->assertNull($operator->process('http://example.invalid/' . $asset->getKey(), true));
        $this->assertSame([], $operator->process(['http://example.invalid/' . $asset->getKey()], true));
    }

    public function testImportAssetUsesExistingAssetWithoutUserOutsidePreview(): void
    {
        $asset = $this->createAsset();
        $this->tokenStorage()->setToken(null);

        $result = $this->createExistingAssetOperator()->process('http://example.invalid/' . $asset->getKey(), false);

        $this->assertInstanceOf(Asset::class, $result);
        $this->assertSame($asset->getId(), $result->getId());
    }

    private function createLoadDataObjectOperator(): LoadDataObject
    {
        $operator = new LoadDataObject(new ApplicationLogger());
        $operator->setDataObjectLoader(new DataObjectLoader());
        $operator->setSettings(['loadStrategy' => 'id']);

        return $operator;
    }

    private function createFolder(): Folder
    {
        $folder = new Folder();
        $folder->setKey('preview-permission-test-' . uniqid());
        $folder->setParentId(1);
        $folder->save();
        $this->folder = $folder;

        return $folder;
    }

    public function testLoadDataObjectPreviewHidesObjectWithoutViewPermission(): void
    {
        $folder = $this->createFolder();
        $this->login('previewNoViewObject');

        $this->assertNull($this->createLoadDataObjectOperator()->process((string)$folder->getId(), true));
        $this->assertSame([], $this->createLoadDataObjectOperator()->process([(string)$folder->getId()], true));
    }

    public function testLoadDataObjectImportStillLoadsWithoutUser(): void
    {
        $folder = $this->createFolder();
        $this->tokenStorage()->setToken(null);

        $result = $this->createLoadDataObjectOperator()->process((string)$folder->getId(), false);

        $this->assertInstanceOf(Folder::class, $result);
        $this->assertSame($folder->getId(), $result->getId());
    }

    public function testLoadAssetImportStillLoadsWithoutUser(): void
    {
        $asset = $this->createAsset();
        $this->tokenStorage()->setToken(null);

        $result = $this->createOperator()->process((string)$asset->getId(), false);

        $this->assertInstanceOf(Asset::class, $result);
        $this->assertSame($asset->getId(), $result->getId());
    }

    /**
     * Runs $callback with $operator applied without saving, with a reference lookup that always returns $element.
     */
    private function withReferenceLookup(LoadAsset|LoadDataObject $operator, ElementInterface $element, callable $callback): mixed
    {
        $scope = new MappingApplicationScope();
        $operator->setMappingApplicationScope($scope);
        $lookup = new class($element) implements ReferenceLookupInterface {
            public function __construct(private readonly ElementInterface $element)
            {
            }

            public function find(ReferenceQuery $query): ?ElementInterface
            {
                return $this->element;
            }
        };

        return $scope->run($lookup, static fn () => $callback($operator));
    }

    public function testLoadAssetPreviewHidesReferencedAssetWithoutViewPermission(): void
    {
        $asset = $this->createAsset();
        $this->login('previewNoViewRef');

        $result = $this->withReferenceLookup(
            $this->createOperator(),
            $asset,
            static fn (LoadAsset $operator): array => $operator->process([(string)$asset->getId()], true)
        );

        $this->assertSame([], $result);
    }

    public function testLoadAssetPreviewKeepsUnsavedReferencedAsset(): void
    {
        $this->login('previewNoViewRefNew');
        $unsaved = new Text();
        $unsaved->setFilename('preview-permission-test-' . uniqid() . '.txt');
        $unsaved->setParentId(1);

        $result = $this->withReferenceLookup(
            $this->createOperator(),
            $unsaved,
            static fn (LoadAsset $operator): array => $operator->process(['1'], true)
        );

        $this->assertSame([$unsaved], $result);
    }

    public function testLoadDataObjectPreviewHidesReferencedObjectWithoutViewPermission(): void
    {
        $folder = $this->createFolder();
        $this->login('previewNoViewObjectRef');

        $result = $this->withReferenceLookup(
            $this->createLoadDataObjectOperator(),
            $folder,
            static fn (LoadDataObject $operator): array => $operator->process([(string)$folder->getId()], true)
        );

        $this->assertSame([], $result);
    }

    public function testLoadDataObjectImportKeepsReferencedObjectOutsidePreview(): void
    {
        $folder = $this->createFolder();
        $this->login('previewNoViewObjectRefImport');

        $result = $this->withReferenceLookup(
            $this->createLoadDataObjectOperator(),
            $folder,
            static fn (LoadDataObject $operator): array => $operator->process([(string)$folder->getId()], false)
        );

        $this->assertSame([$folder], $result);
    }
}

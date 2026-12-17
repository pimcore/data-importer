<?php

namespace Pimcore\Bundle\DataImporterBundle\Tests;

use Codeception\Test\Unit;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\InterpreterFactory;
use Pimcore\Bundle\DataImporterBundle\Hydrator\TransformationHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfigurationFactory;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\ImportAsset;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadAsset;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewService;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportProcessingService;
use Pimcore\Bundle\DataImporterBundle\Schema\TransformationResultPreviewsResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\TransformationService;
use Pimcore\Bundle\DataImporterBundle\Settings\ConfigurationPreparationService;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Log\ApplicationLogger;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadDataObject;
use Pimcore\Bundle\DataImporterBundle\Tool\DataObjectLoader;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Model\User;
use Pimcore\Model\Tool\SettingsStore;
use Pimcore\Security\User\User as UserProxy;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use ReflectionProperty;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class PreviewPermissionTest extends Unit
{
    private string $configName = '';

    private ?Configuration $configuration = null;

    private ?Asset $asset = null;

    private ?User $user = null;

    private ?Folder $folder = null;

    protected function _after(): void
    {
        $this->tokenStorage()->setToken(null);
        SettingsStore::delete($this->configName, "pimcore_data_hub");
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
        $user->setName($name);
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

    private function createConfiguration(string $userName, bool $update): void
    {
        $this->configName = "previewPermissionTest" . uniqid();
        $this->configuration = new Configuration('dataImporterDataObject', '', $this->configName, [
            'general' => ['name' => $this->configName, 'type' => 'dataImporterDataObject', 'path' => null],
            'permissions' => ['user' => [
                ['name' => $userName, 'read' => true, 'update' => $update, 'delete' => false],
            ]],
        ]);
        $this->configuration->setCreationDate(time());
        SettingsStore::set($this->configName, json_encode($this->configuration->getObjectVars()), SettingsStore::TYPE_STRING, "pimcore_data_hub");
    }

    /**
     */
    private function buildService(User $user, array &$received): TransformationService
    {
        $preparation = $this->createMock(ConfigurationPreparationService::class);
        $preparation->method('prepareConfiguration')->willReturnCallback(
            function ($name, $current = null) use (&$received) {
                $received[] = $current;

                return [
                    'interpreterConfig' => [],
                    'processingConfig' => [],
                    'mappingConfig' => [],
                ];
            }
        );

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);

        $mapping = $this->createMock(MappingConfigurationFactory::class);
        $mapping->method('loadMappingConfiguration')->willReturn([]);

        $hydrator = $this->createMock(TransformationHydratorInterface::class);
        $hydrator->method('hydrateResultPreviews')->willReturn(new TransformationResultPreviewsResponse([], []));

        $previews = $this->createMock(PreviewService::class);
        $previews->method('getLocalPreviewFile')->willReturn(null);

        return new TransformationService(
            $hydrator,
            $previews,
            $security,
            $preparation,
            $this->createMock(InterpreterFactory::class),
            $mapping,
            $this->createMock(ImportProcessingService::class),
            $this->createMock(EventDispatcherInterface::class)
        );
    }

    public function testReadOnlyUserPreviewUsesStoredConfiguration(): void
    {
        $user = $this->login('previewReader');
        $this->createConfiguration('previewReader', false);
        $received = [];
        $service = $this->buildService($user, $received);

        $service->loadTransformationResultPreviews($this->configName, ['mappingConfig' => [['label' => 'x']]], 0);

        $this->assertSame([null], $received);
    }

    public function testUserWithUpdateKeepsSubmittedConfiguration(): void
    {
        $user = $this->login('previewEditor');
        $this->createConfiguration('previewEditor', true);
        $received = [];
        $service = $this->buildService($user, $received);

        $submitted = ['mappingConfig' => [['label' => 'x']]];
        $service->loadTransformationResultPreviews($this->configName, $submitted, 0);

        $this->assertSame([$submitted], $received);
    }

    private function createOperator(): LoadAsset
    {
        $operator = new LoadAsset(Pimcore::getContainer()->get(ApplicationLogger::class));
        $operator->setSettings(['loadStrategy' => 'id']);

        return $operator;
    }

    private function createAsset(): Asset
    {
        $asset = new Asset\Text();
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
        $operator = new ImportAsset(Pimcore::getContainer()->get(ApplicationLogger::class));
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
        $operator = new LoadDataObject(Pimcore::getContainer()->get(ApplicationLogger::class));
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
}

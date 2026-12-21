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
use Pimcore;
use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceLookupInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceQuery;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadAsset;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadDataObject;
use Pimcore\Bundle\DataImporterBundle\Tool\DataObjectLoader;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Text;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as UserProxy;
use ReflectionProperty;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Elements a reference lookup returns to loadAsset and loadDataObject get the preview's view check, unless unsaved.
 */
class PreviewReferenceLookupPermissionTest extends Unit
{
    private ?Asset $asset = null;

    private ?Folder $folder = null;

    private ?User $user = null;

    protected function _after(): void
    {
        $this->tokenStorage()->setToken(null);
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

    private function login(string $name): void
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
    }

    private function newTextAsset(): Text
    {
        $asset = new Text();
        $asset->setFilename('preview-reference-test-' . uniqid() . '.txt');
        $asset->setParentId(1);
        $asset->setData('content');

        return $asset;
    }

    private function createAsset(): Asset
    {
        $asset = $this->newTextAsset();
        $asset->save();
        $this->asset = $asset;

        return $asset;
    }

    private function createFolder(): Folder
    {
        $folder = new Folder();
        $folder->setKey('preview-reference-test-' . uniqid());
        $folder->setParentId(1);
        $folder->save();
        $this->folder = $folder;

        return $folder;
    }

    private function loadAsset(): LoadAsset
    {
        $operator = new LoadAsset(new ApplicationLogger());
        $operator->setSettings(['loadStrategy' => 'id']);

        return $operator;
    }

    private function loadDataObject(): LoadDataObject
    {
        $operator = new LoadDataObject(new ApplicationLogger());
        $operator->setDataObjectLoader(new DataObjectLoader());
        $operator->setSettings(['loadStrategy' => 'id']);

        return $operator;
    }

    /**
     * Processes $key with $operator applied without saving, with a reference lookup that always returns $element.
     */
    private function processWithLookup(
        LoadAsset|LoadDataObject $operator,
        ElementInterface $element,
        string $key,
        bool $dryRun
    ): mixed {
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

        return $scope->run($lookup, static fn () => $operator->process([$key], $dryRun));
    }

    public function testLoadAssetPreviewHidesReferencedAssetWithoutViewPermission(): void
    {
        $asset = $this->createAsset();
        $this->login('previewNoViewRef');

        $this->assertSame([], $this->processWithLookup($this->loadAsset(), $asset, (string)$asset->getId(), true));
    }

    public function testLoadAssetPreviewKeepsUnsavedReferencedAsset(): void
    {
        $this->login('previewNoViewRefNew');
        $unsaved = $this->newTextAsset();

        $this->assertSame([$unsaved], $this->processWithLookup($this->loadAsset(), $unsaved, '1', true));
    }

    public function testLoadDataObjectPreviewHidesReferencedObjectWithoutViewPermission(): void
    {
        $folder = $this->createFolder();
        $this->login('previewNoViewObjectRef');

        $result = $this->processWithLookup($this->loadDataObject(), $folder, (string)$folder->getId(), true);

        $this->assertSame([], $result);
    }

    public function testLoadDataObjectImportKeepsReferencedObjectOutsidePreview(): void
    {
        $folder = $this->createFolder();
        $this->login('previewNoViewObjectRefImport');

        $result = $this->processWithLookup($this->loadDataObject(), $folder, (string)$folder->getId(), false);

        $this->assertSame([$folder], $result);
    }
}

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
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\ImportAsset;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadAsset;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadDataObject;
use Pimcore\Bundle\DataImporterBundle\Tool\DataObjectLoader;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Text;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as UserProxy;
use ReflectionProperty;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class PreviewPermissionTest extends Unit
{
    private ?Asset $asset = null;

    private ?User $user = null;

    private ?Folder $folder = null;

    /** only its file name is used: the operator finds the existing asset and fetches nothing */
    private const string EXISTING_ASSET_URL = 'https://example.invalid/';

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

        $this->assertNull($operator->process(self::EXISTING_ASSET_URL . $asset->getKey(), true));
        $this->assertSame([], $operator->process([self::EXISTING_ASSET_URL . $asset->getKey()], true));
    }

    public function testImportAssetUsesExistingAssetWithoutUserOutsidePreview(): void
    {
        $asset = $this->createAsset();
        $this->tokenStorage()->setToken(null);

        $result = $this->createExistingAssetOperator()->process(self::EXISTING_ASSET_URL . $asset->getKey(), false);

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
}

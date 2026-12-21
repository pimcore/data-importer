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

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewAccess;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewScopeResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Tool\SettingsStore;
use Pimcore\Model\User;

/**
 * A stored import configuration and the preview access for a user who may only read it, or also update it.
 */
trait PreviewConfigurationFixtureTrait
{
    private string $configName = '';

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

    private function deleteStoredConfiguration(): void
    {
        if ($this->configName !== '') {
            SettingsStore::delete($this->configName, self::SETTINGS_STORE_SCOPE);
        }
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
}

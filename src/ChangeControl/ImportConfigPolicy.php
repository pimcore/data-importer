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

namespace Pimcore\Bundle\DataImporterBundle\ChangeControl;

use function array_map;
use function is_array;
use function is_string;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigProposalPolicyInterface;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigStateNormalizerInterface;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationServiceInterface;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ProposedImportConfiguration;
use function time;

/**
 * Import configurations as a Data Hub proposal kind. propose_import_config refuses what it can
 * name before anything is recorded; the approval asks problems() again, since an amendment made
 * in the review never met those checks.
 *
 * @internal
 */
final readonly class ImportConfigPolicy implements ConfigProposalPolicyInterface, ConfigStateNormalizerInterface
{
    public const string CONFIG_TYPE = 'dataImporterDataObject';

    public const string SUBJECT_TYPE = 'data-importer-config';

    /** slot key => the stored sections it carries, in the order the editor shows them */
    public const array SLOTS = [
        'general' => ['general'],
        'dataSource' => ['loaderConfig', 'interpreterConfig'],
        'resolver' => ['resolverConfig'],
        'processing' => ['processingConfig'],
        'execution' => ['executionConfig'],
        'permissions' => ['permissions'],
    ];

    /**
     * loader settings that hold a credential or name the server it unlocks; the http loader's
     * address may carry either in its user info or query
     */
    public const array LOADER_CREDENTIALS = ['host', 'username', 'password', 'apiKey', 'url'];

    private const string LOADER_SETTINGS = 'loaderConfig.settings.';

    public function __construct(
        private ConfigurationServiceInterface $configurations,
        private ImportConfigCheck $check,
        private StoredConfigurationsInterface $stored,
    ) {
    }

    public function configType(): string
    {
        return self::CONFIG_TYPE;
    }

    public function subjectType(): string
    {
        return self::SUBJECT_TYPE;
    }

    public function noun(): string
    {
        return 'import configuration';
    }

    public function readToolName(): string
    {
        return 'get_import_config';
    }

    public function proposable(): array
    {
        return ProposedImportConfiguration::SECTIONS;
    }

    public function withheld(): array
    {
        return array_map(
            static fn (string $key): string => self::LOADER_SETTINGS . $key,
            self::LOADER_CREDENTIALS,
        );
    }

    public function withheldReason(): string
    {
        return 'Loader credentials (the SFTP host, username and password, the HTTP address, and the push '
            . 'API key) are changed by a person in the Data Importer editor.';
    }

    public function slots(): array
    {
        return self::SLOTS;
    }

    public function problems(array $state, bool $isNew): array
    {
        return $this->check->problems($state, $isNew ? null : $this->storedState($state));
    }

    public function summarize(array $configuration): array
    {
        return [];
    }

    public function save(string $name, array $configuration): void
    {
        // the stored modification date is the one the merge just read; passing now defeats
        // the editor's stale-write guard, which a reviewed merge has already answered
        $this->configurations->updateConfiguration($name, $configuration, time());
    }

    public function comparable(array $state): array
    {
        return MappingRowIds::dropped($state);
    }

    public function restored(array $approved, array $stored): array
    {
        return self::withoutForeignCredentials(MappingRowIds::restored($approved, $stored), $stored);
    }

    /**
     * A stored loader credential belongs to the loader type it was entered for: no proposal
     * carries one, so under a switched type every credential left is the previous loader's.
     *
     * @param array<string, mixed> $configuration with the withheld paths restored from storage
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    public static function withoutForeignCredentials(array $configuration, array $stored): array
    {
        $type = $configuration['loaderConfig']['type'] ?? null;
        if ($type === ($stored['loaderConfig']['type'] ?? null)
            || !is_array($configuration['loaderConfig']['settings'] ?? null)) {
            return $configuration;
        }

        foreach (self::LOADER_CREDENTIALS as $key) {
            unset($configuration['loaderConfig']['settings'][$key]);
        }

        return $configuration;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>|null
     */
    private function storedState(array $state): ?array
    {
        $name = $state['general']['name'] ?? null;

        $stored = is_string($name) ? $this->stored->find($name)?->getConfiguration() : null;

        // compared as the state is: a withheld credential never rides it, so it is no change
        return $stored === null ? null : ConfigDocument::readable($stored, $this);
    }
}

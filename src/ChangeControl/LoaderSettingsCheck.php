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
use function implode;
use function in_array;
use function is_array;
use function is_string;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\DataLoaderInterface;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\UnapprovedLoaderTarget;
use Psr\Container\ContainerInterface;
use function sprintf;

/**
 * Whether the loader a configuration names could run with the settings it carries, judged by
 * that loader's own setSettings, so the check follows each loader's rules instead of copying them.
 *
 * @internal
 */
final readonly class LoaderSettingsCheck
{
    /** its file can only be uploaded in the editor once the configuration exists */
    private const array SETTINGS_FILLED_AFTER_CREATE = ['upload'];

    private const string HTTP = 'http';

    /** stands in for a credential no proposal carries, so the loader judges the other settings */
    private const string WITHHELD_CREDENTIAL = 'withheld';

    /** a loader's own message names one setting; the agent needs the whole shape to fix it */
    private const array SETTINGS_SHAPES = [
        'http' => 'The "http" loader needs settings.schema ("https://" or "http://") and settings.url '
            . '(the address without its scheme, e.g. "example.com/feed.json").',
    ];

    /**
     * @param ContainerInterface $loaders loader type => loader
     * @param array<string, string> $doctrineConnections connection name => service id, as the editor offers them
     */
    public function __construct(
        private ContainerInterface $loaders,
        private array $doctrineConnections,
    ) {
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<string>
     */
    public function problems(array $state): array
    {
        $loaderConfig = $state['loaderConfig'] ?? null;
        $type = is_array($loaderConfig) ? ($loaderConfig['type'] ?? null) : null;

        // a missing type is the create check's to name
        if (!is_string($type) || $type === '' || in_array($type, self::SETTINGS_FILLED_AFTER_CREATE, true)) {
            return [];
        }

        // a review amendment never met the vocabulary the propose tool refuses an unknown type with
        if (!$this->loaders->has($type)) {
            return [sprintf('loaderConfig.type: "%s" is not a loader here.', $type)];
        }

        $loader = $this->loaders->get($type);
        if (!$loader instanceof DataLoaderInterface) {
            return [];
        }

        $settings = $loaderConfig['settings'] ?? [];
        // judged as proposed, before a withheld setting is stood in for
        $targetProblem = self::targetProblem($type, $settings);
        if ($targetProblem !== null) {
            return [$targetProblem];
        }

        // a person enters the credentials in the editor; their absence is not the proposal's to refuse
        if (is_array($settings)) {
            foreach (ImportConfigPolicy::LOADER_CREDENTIALS as $credential) {
                $settings[$credential] ??= self::WITHHELD_CREDENTIAL;
            }
        }
        $problem = SettingsRead::problem(
            'loaderConfig',
            sprintf('the "%s" loader', $type),
            static function () use ($loader, $settings): void {
                // loaders are shared services: never configure the one the importer uses
                (clone $loader)->setSettings(is_array($settings) ? $settings : []);
            },
        );

        if ($problem !== null) {
            return [$this->withShape($type, $problem)];
        }

        $connectionProblem = $type === 'sql' && is_array($settings) ? $this->connectionProblem($settings) : null;

        return $connectionProblem === null ? [] : [$connectionProblem];
    }

    private static function targetProblem(string $type, mixed $settings): ?string
    {
        return $type === self::HTTP && is_array($settings) ? UnapprovedLoaderTarget::httpProblem($settings) : null;
    }

    /**
     * the SQL loader resolves its connection only when an import runs
     *
     * @param array<mixed> $settings
     */
    private function connectionProblem(array $settings): ?string
    {
        $connection = $settings['connection'] ?? null;
        if (in_array($connection, $this->doctrineConnections, true)) {
            return null;
        }

        return sprintf(
            'loaderConfig: settings.connection %s is not a database connection here; use one of: %s.',
            is_string($connection) ? sprintf('"%s"', $connection) : 'of this type',
            implode(', ', array_map(static fn (string $id): string => sprintf('"%s"', $id), $this->doctrineConnections))
        );
    }

    private function withShape(string $type, string $problem): string
    {
        $shape = self::SETTINGS_SHAPES[$type] ?? null;

        return $shape === null ? $problem : $problem . ' ' . $shape;
    }
}

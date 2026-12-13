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

use function array_diff;
use function array_filter;
use function array_keys;
use function explode;
use function implode;
use function is_array;
use function is_string;
use function sprintf;
use function str_contains;

/**
 * The settings mistakes a component accepts without a word and the import then fails on: a key it
 * never reads, and a list where a resolver strategy takes one source column. Only the types this
 * bundle ships are judged, another package's type reads what this bundle cannot know.
 *
 * @internal
 */
final class ComponentSettingsCheck
{
    private const string COLUMN = 'dataSourceIndex';

    private const string PATH = 'path';

    /** location strategy type => the settings it reads; creating and updating offer the same */
    private const array LOCATION_STRATEGIES = [
        'findParent' => [
            self::COLUMN, 'findStrategy', 'fallbackPath', 'asVariant',
            'attributeDataObjectClassId', 'attributeName', 'attributeLanguage',
        ],
        'findOrCreateFolder' => [self::COLUMN, 'fallbackPath'],
        'staticPath' => [self::PATH],
        'noChange' => [],
        'doNotCreate' => [],
    ];

    /** where a document configures a component => its type => the settings that type reads */
    private const array READ = [
        'loaderConfig' => [
            'asset' => ['assetPath'],
            'upload' => ['uploadFilePath'],
            'http' => ['schema', 'url'],
            'sftp' => ['host', 'port', 'username', 'password', 'remotePath'],
            'push' => ['apiKey', 'ignoreNotEmptyQueue'],
            'sql' => ['connection', 'select', 'from', 'where', 'groupBy'],
        ],
        'interpreterConfig' => [
            'csv' => ['skipFirstRow', 'saveHeaderName', 'delimiter', 'enclosure', 'escape'],
            'json' => [self::PATH],
            'xlsx' => ['skipFirstRow', 'sheetName'],
            'xml' => ['xpath', 'schema'],
            'sql' => [self::PATH],
        ],
        'resolverConfig.loadingStrategy' => [
            'id' => [self::COLUMN],
            self::PATH => [self::COLUMN],
            'attribute' => [self::COLUMN, 'attributeName', 'language', 'includeUnpublished', self::PATH],
            'notLoad' => [],
        ],
        'resolverConfig.createLocationStrategy' => self::LOCATION_STRATEGIES,
        'resolverConfig.locationUpdateStrategy' => self::LOCATION_STRATEGIES,
        'resolverConfig.publishingStrategy' => [
            'attributeBased' => [self::COLUMN],
            'alwaysPublish' => [],
            'noChangePublishNew' => [],
            'noChangeUnpublishNew' => [],
        ],
    ];

    /** where a document configures a component => what the component is called */
    private const array NOUNS = [
        'loaderConfig' => 'loader',
        'interpreterConfig' => 'interpreter',
        'resolverConfig.loadingStrategy' => 'loading strategy',
        'resolverConfig.createLocationStrategy' => 'location strategy',
        'resolverConfig.locationUpdateStrategy' => 'location strategy',
        'resolverConfig.publishingStrategy' => 'publishing strategy',
    ];

    /**
     * @param array<string, mixed>      $state
     * @param array<string, mixed>|null $stored null for a create
     *
     * @return list<string>
     */
    public static function problems(array $state, ?array $stored): array
    {
        $problems = [];
        foreach (self::READ as $where => $types) {
            $component = self::at($state, $where);
            $before = self::at($stored ?? [], $where);
            $type = $component['type'] ?? null;
            $settings = $component['settings'] ?? null;
            // a component nobody touches is not the proposal's to refuse
            if (!is_string($type) || !isset($types[$type]) || !is_array($settings)
                || ($stored !== null && KeySorted::of($component) === KeySorted::of($before))) {
                continue;
            }

            $read = $types[$type];
            // a key the installation stores already stays: the fold keeps it, the agent cannot drop it. A switched
            // loader or interpreter (no dot: not a resolver strategy) starts from the proposed settings alone
            $switched = !str_contains($where, '.') && $type !== ($before['type'] ?? null);
            $stays = $switched ? [] : array_keys(self::at($before, 'settings'));
            // at approval the merge writes null for a setting the switch removed: that is no setting anyone sends
            $given = array_filter($settings, static fn (mixed $value): bool => $value !== null);
            $unread = array_diff(array_keys($given), $read, $stays);
            foreach ($unread as $key) {
                $problems[] = sprintf(
                    '%s.settings.%s: the "%s" %s does not read it. It reads%s.',
                    $where,
                    $key,
                    $type,
                    self::NOUNS[$where],
                    $read === [] ? ' no settings' : ': ' . implode(', ', $read),
                );
            }

            if (is_array($settings[self::COLUMN] ?? null)) {
                $problems[] = sprintf(
                    '%s.settings.%s must name one source column, not a list: send the column itself. '
                    . 'Only the dataSourceIndex of a mapping entry is a list.',
                    $where,
                    self::COLUMN,
                );
            }
        }

        return $problems;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private static function at(array $state, string $where): array
    {
        $node = $state;
        foreach (explode('.', $where) as $segment) {
            $node = is_array($node[$segment] ?? null) ? $node[$segment] : [];
        }

        return $node;
    }
}

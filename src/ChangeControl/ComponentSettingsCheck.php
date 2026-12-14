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
use function array_key_exists;
use function array_keys;
use function array_values;
use function explode;
use function implode;
use function in_array;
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

    /** what findParent reads for the attribute find strategy only */
    private const array ATTRIBUTE_SEARCH = ['attributeDataObjectClassId', 'attributeName', 'attributeLanguage'];

    /** location strategy type => the settings it reads; creating and updating offer the same */
    private const array LOCATION_STRATEGIES = [
        'findParent' => [self::COLUMN, 'findStrategy', 'fallbackPath', 'asVariant', ...self::ATTRIBUTE_SEARCH],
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

            // a key the installation stores already stays: the fold keeps it, the agent cannot drop it. A switched
            // loader or interpreter (no dot: not a resolver strategy) starts from the proposed settings alone
            $switched = !str_contains($where, '.') && $type !== ($before['type'] ?? null);
            $kept = self::at($before, 'settings');
            $read = self::readWith($settings, $types[$type]);
            foreach (self::unread($settings, $read, $kept, $switched) as $key) {
                $problems[] = sprintf(
                    '%s.settings.%s: the "%s" %s does not read it. It reads%s.',
                    $where,
                    $key,
                    $type,
                    self::NOUNS[$where],
                    $read === [] ? ' no settings' : ': ' . implode(', ', $read),
                );
            }

            // a list the strategy never looks at, kept from the one it replaces, breaks no row
            if (in_array(self::COLUMN, $read, true) && is_array($settings[self::COLUMN] ?? null)) {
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
     * @param array<string, mixed> $settings
     * @param list<string>         $read what the type reads at all
     *
     * @return list<string> what it reads with these settings
     */
    private static function readWith(array $settings, array $read): array
    {
        // only findParent has a find strategy
        if (!in_array('findStrategy', $read, true) || ($settings['findStrategy'] ?? null) === 'attribute') {
            return $read;
        }

        return array_values(array_diff($read, self::ATTRIBUTE_SEARCH));
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<string>         $read
     * @param array<string, mixed> $stored
     *
     * @return list<int|string>
     */
    private static function unread(array $settings, array $read, array $stored, bool $switched): array
    {
        $unread = [];
        foreach (array_diff(array_keys($settings), $read, $switched ? [] : array_keys($stored)) as $key) {
            // at approval the merge writes null for a stored setting the switch removed: nobody sends that one
            if ($settings[$key] !== null || !array_key_exists($key, $stored)) {
                $unread[] = $key;
            }
        }

        return $unread;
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

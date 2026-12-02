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

namespace Pimcore\Bundle\DataImporterBundle\Mcp\Tool;

use function array_diff;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use Pimcore\Bundle\DataImporterBundle\Settings\ConfigurationName;
use function range;
use function sprintf;

/**
 * What an agent hands propose_import_config, turned into the document a proposal can carry.
 *
 * Agents paraphrase a document rather than copy it: a section is left out, the mapping list
 * comes back wrapped or keyed by index, a key is invented. Each of those has one right reading,
 * and this is where it is decided — before anything reaches the change set.
 *
 * @internal
 */
final class ProposedImportConfiguration
{
    /** what an import configuration is made of; anything else means the document was invented */
    public const array SECTIONS = [
        'general', 'loaderConfig', 'interpreterConfig', 'resolverConfig',
        'processingConfig', 'mappingConfig', 'executionConfig', 'permissions',
    ];

    /**
     * What the Data Hub adds to every stored document around the sections: a copy of an
     * existing configuration carries them, and a create must not be refused for it.
     */
    private const array ENVELOPE = ['workspaces', 'schema'];

    /** the key a wrapped mapping list is handed back under */
    private const string MAPPING_WRAPPER = 'mappings';

    public const string FAMILY_LOADER = 'loader';

    public const string FAMILY_INTERPRETER = 'interpreter';

    public const string FAMILY_LOADING = 'loading strategy';

    public const string FAMILY_LOCATION = 'location strategy';

    public const string FAMILY_PUBLISHING = 'publishing strategy';

    public const string FAMILY_CLEANUP = 'cleanup strategy';

    public const string FAMILY_DATA_TARGET = 'data target';

    public const string FAMILY_OPERATOR = 'transformation';

    /** what a configuration cannot run without; the editor marks the same fields required */
    private const array REQUIRED_TO_CREATE = [
        'loaderConfig.type',
        'interpreterConfig.type',
        'resolverConfig.dataObjectClassId',
        'resolverConfig.loadingStrategy.type',
        'resolverConfig.createLocationStrategy.type',
        'resolverConfig.locationUpdateStrategy.type',
        'resolverConfig.publishingStrategy.type',
    ];

    /**
     * Settings the editor only shows — and the import only reads — while another one is on.
     * setting => the switch it depends on
     */
    private const array GATED = [
        'processingConfig.cleanup.strategy' => 'processingConfig.cleanup.doCleanup',
        'processingConfig.cleanup.doCleanup' => 'processingConfig.idDataIndex',
        'processingConfig.doDeltaCheck' => 'processingConfig.idDataIndex',
    ];

    /** The GATED settings that are switches themselves; a strategy is a choice that rests while its switch is off. */
    private const array SWITCHES = [
        'processingConfig.cleanup.doCleanup',
        'processingConfig.doDeltaCheck',
    ];

    /**
     * The switches that must not stay on without their GATED setting: delta check reads the id
     * column of every row; cleanup does not, but the editor hides its switch and strategy without
     * an id column, so an active delete or unpublish could no longer be seen or switched off.
     */
    private const array NEEDS_ITS_SETTING = [
        'processingConfig.cleanup.doCleanup',
        'processingConfig.doDeltaCheck',
    ];

    /**
     * Every field the document fixes the spelling of. A path outside this list is either one
     * the installation already stores or a key nobody can act on: the editor binds no field
     * to it and the import never reads it, so a proposal carrying it would review as a change
     * and apply as nothing.
     */
    private const array KNOWN_PATHS = [
        'general.active', 'general.description', 'general.group',
        'general.name', 'general.path', 'general.type',
        // the Data Hub's own bookkeeping: stripped before recording, but a document read
        // with get_import_config carries it, and a copy made for a create carries it too
        'general.modificationDate', 'general.createDate', 'general.creationDate', 'general.writeable',
        'loaderConfig.type',
        'interpreterConfig.type',
        'resolverConfig.dataObjectClassId',
        'resolverConfig.elementType',
        'resolverConfig.loadingStrategy.type',
        'resolverConfig.createLocationStrategy.type',
        'resolverConfig.locationUpdateStrategy.type',
        'resolverConfig.publishingStrategy.type',
        'processingConfig.executionType',
        'processingConfig.stopOnError',
        'processingConfig.idDataIndex',
        'processingConfig.doDeltaCheck',
        'processingConfig.doArchiveImportFile',
        'processingConfig.disableVersioning',
        'processingConfig.versionNote',
        'processingConfig.cleanup.doCleanup',
        'processingConfig.cleanup.strategy',
        'processingConfig.logging.disableInfoLogs',
        'processingConfig.logging.disableInfoFileObjects',
        'processingConfig.logging.disableErrorLogs',
        'processingConfig.logging.disableErrorFileObjects',
        'executionConfig.scheduleType',
        'executionConfig.cronDefinition',
        'executionConfig.scheduledAt',
    ];

    /** a node whose keys belong to the type it configures, not to the document */
    private const string OPEN_NODE = 'settings';

    /** sections made of a type and that type's settings */
    private const array SWITCHABLE = ['loaderConfig', 'interpreterConfig'];

    /** sections with no fixed leaves: a list checked whole, and an ACL the editor writes */
    private const array OPEN_SECTIONS = ['mappingConfig', 'permissions'];

    /** where a document names a type, and which family it must come from */
    private const array TYPED = [
        'loaderConfig.type' => self::FAMILY_LOADER,
        'interpreterConfig.type' => self::FAMILY_INTERPRETER,
        'resolverConfig.loadingStrategy.type' => self::FAMILY_LOADING,
        'resolverConfig.createLocationStrategy.type' => self::FAMILY_LOCATION,
        'resolverConfig.locationUpdateStrategy.type' => self::FAMILY_LOCATION,
        'resolverConfig.publishingStrategy.type' => self::FAMILY_PUBLISHING,
        'processingConfig.cleanup.strategy' => self::FAMILY_CLEANUP,
    ];

    /**
     * Top-level keys that are neither a section nor something the stored document already
     * carries — an installation may keep more than the editor shows, and that must not be
     * refused back.
     *
     * @param array<string, mixed> $proposed
     * @param array<string, mixed> $stored
     *
     * @return list<string>
     */
    public static function unknownSections(array $proposed, array $stored): array
    {
        return array_values(array_diff(array_keys($proposed), self::SECTIONS, self::ENVELOPE, array_keys($stored)));
    }

    /**
     * Sections sent as something other than an object. The subject's identity is written into
     * general before anything else reads it, so a null general would turn into one holding only
     * that identity, and a scalar or a list cannot hold it at all. An empty object decodes to an
     * empty list and passes here; withoutEmptySections() drops it. A value the stored document
     * already carries under that section is no change and passes.
     *
     * @param array<string, mixed> $proposed
     * @param array<string, mixed> $stored
     *
     * @return list<string>
     */
    public static function nonObjectSections(array $proposed, array $stored): array
    {
        $sections = [];
        foreach (self::SECTIONS as $section) {
            // a mapping list is a list, judged by mappingList()
            if ($section === 'mappingConfig' || !array_key_exists($section, $proposed)) {
                continue;
            }

            $value = $proposed[$section];
            $unchanged = array_key_exists($section, $stored) && $stored[$section] === $value;
            $isObject = is_array($value) && ($value === [] || !array_is_list($value));
            if (!$isObject && !$unchanged) {
                $sections[] = $section;
            }
        }

        return $sections;
    }

    /**
     * The proposal without the object sections sent empty: an empty section names no change, as
     * the Data Hub tools read it, and folded over the stored one it would replace it whole.
     *
     * @param array<string, mixed> $proposed
     *
     * @return array<string, mixed>
     */
    public static function withoutEmptySections(array $proposed): array
    {
        foreach (self::SECTIONS as $section) {
            // an empty mapping list removes every mapping
            if ($section !== 'mappingConfig' && ($proposed[$section] ?? null) === []) {
                unset($proposed[$section]);
            }
        }

        return $proposed;
    }

    /**
     * Every leaf the proposal invents: one the document does not name and the stored
     * configuration does not already carry.
     *
     * Only the sections whose shape is fixed are walked. A top-level key that is not a
     * section is unknownSections' to judge, so an installation that keeps more than the
     * editor shows still passes here.
     *
     * @param array<string, mixed> $proposed as the agent sent it, before it is folded —
     *                                       afterwards a stored leaf and a proposed one
     *                                       are no longer distinguishable
     * @param array<string, mixed> $stored
     *
     * @return list<string>
     */
    public static function unknownPaths(array $proposed, array $stored): array
    {
        $unknown = [];

        foreach (self::SECTIONS as $section) {
            $node = $proposed[$section] ?? null;
            if (in_array($section, self::OPEN_SECTIONS, true) || !is_array($node)) {
                continue;
            }

            self::collectUnknown($node, $stored, $section, $unknown);
        }

        return $unknown;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $stored
     * @param list<string>         $unknown
     */
    private static function collectUnknown(array $node, array $stored, string $prefix, array &$unknown): void
    {
        foreach ($node as $key => $value) {
            if ($key === self::OPEN_NODE) {
                continue;
            }

            $path = $prefix . '.' . $key;

            // a list is a value here; only objects carry further leaves to name
            if (is_array($value) && !array_is_list($value)) {
                self::collectUnknown($value, $stored, $path, $unknown);

                continue;
            }

            if (!in_array($path, self::KNOWN_PATHS, true) && !self::has($stored, $path)) {
                $unknown[] = $path;
            }
        }
    }

    /**
     * Whether the document carries the path at all — a stored null is still a field the
     * installation has, which `at()` cannot tell from a missing one.
     *
     * @param array<string, mixed> $state
     */
    private static function has(array $state, string $path): bool
    {
        $node = $state;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return false;
            }
            $node = $node[$segment];
        }

        return true;
    }

    /**
     * The proposal folded over the stored document, so a section the agent did not mention
     * keeps its value. Lists are replaced whole: merging them index by index would graft the
     * stored row's keys onto a row the agent rewrote, and leave a longer stored list's tail
     * behind a shorter proposed one. A section switched to another type starts from the
     * proposed settings alone: the previous type's settings mean nothing to the new one.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $proposed
     *
     * @return array<string, mixed>
     */
    public static function fold(array $stored, array $proposed): array
    {
        foreach (self::SWITCHABLE as $section) {
            $type = is_array($proposed[$section] ?? null) ? ($proposed[$section]['type'] ?? null) : null;
            $storedSection = $stored[$section] ?? null;
            if (is_string($type) && is_array($storedSection) && $type !== ($storedSection['type'] ?? null)) {
                unset($stored[$section][self::OPEN_NODE]);
            }
        }

        return self::overlay($stored, $proposed);
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $proposed
     *
     * @return array<string, mixed>
     */
    private static function overlay(array $stored, array $proposed): array
    {
        foreach ($proposed as $key => $value) {
            $current = $stored[$key] ?? null;
            $stored[$key] = is_array($value) && is_array($current) && !array_is_list($value) && !array_is_list($current)
                ? self::overlay($current, $value)
                : $value;
        }

        return $stored;
    }

    /**
     * The mapping list as a list. Agents hand it back wrapped in a key of its own or keyed by
     * index; both mean the same thing, and either would otherwise fold into the stored list as
     * a mixed array that no longer round-trips through the editor.
     *
     * @return list<mixed>|null null when it is not a mapping list at all
     */
    public static function mappingList(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        if (array_is_list($value)) {
            return $value;
        }

        if (array_keys($value) === [self::MAPPING_WRAPPER]) {
            return self::mappingList($value[self::MAPPING_WRAPPER]);
        }

        // keyed by index: the same list, spelt as an object
        return array_keys($value) === array_map(strval(...), range(0, count($value) - 1))
            ? array_values($value)
            : null;
    }

    /**
     * Every type the document names that this installation does not have, each with what it
     * could have been. A select in the editor can only hold one of its options; a proposal must
     * not be able to hold more.
     *
     * @param array<string, mixed>        $state
     * @param array<string, list<string>> $vocabulary family => accepted types
     *
     * @return list<string>
     */
    public static function unknownValues(array $state, array $vocabulary): array
    {
        $problems = [];

        foreach (self::TYPED as $path => $family) {
            $problem = self::typeProblem($path, self::at($state, $path), $family, $vocabulary);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        $mappings = $state['mappingConfig'] ?? [];

        return is_array($mappings)
            ? [...$problems, ...self::mappingProblems($mappings, $vocabulary)]
            : $problems;
    }

    /**
     * @param array<string, list<string>> $vocabulary
     *
     * @return list<string>
     */
    private static function mappingProblems(array $mappings, array $vocabulary): array
    {
        $problems = [];

        foreach ($mappings as $index => $row) {
            if (!is_array($row)) {
                continue;
            }

            $problems[] = self::typeProblem(
                sprintf('mappingConfig[%s].dataTarget.type', $index),
                $row['dataTarget']['type'] ?? null,
                self::FAMILY_DATA_TARGET,
                $vocabulary,
            );

            $pipeline = is_array($row['transformationPipeline'] ?? null) ? $row['transformationPipeline'] : [];
            foreach ($pipeline as $step => $operator) {
                $problems[] = self::typeProblem(
                    sprintf('mappingConfig[%s].transformationPipeline[%s].type', $index, $step),
                    is_array($operator) ? ($operator['type'] ?? null) : null,
                    self::FAMILY_OPERATOR,
                    $vocabulary,
                );
            }
        }

        return array_values(array_filter($problems, static fn (?string $p): bool => $p !== null));
    }

    /**
     * What to say about one typed leaf, or null when this installation accepts it. A family the
     * installation does not know cannot be judged, so it passes.
     *
     * @param array<string, list<string>> $vocabulary
     */
    private static function typeProblem(string $path, mixed $value, string $family, array $vocabulary): ?string
    {
        if ($value === null || $value === '' || !isset($vocabulary[$family])) {
            return null;
        }

        if (is_string($value) && in_array($value, $vocabulary[$family], true)) {
            return null;
        }

        return sprintf(
            '%s: "%s" is not a %s here; use one of %s',
            $path,
            is_string($value) ? $value : 'non-string',
            $family,
            implode(', ', $vocabulary[$family]),
        );
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function at(array $state, string $path): mixed
    {
        $node = $state;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($node) || !isset($node[$segment])) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    public static function isValidName(string $name): bool
    {
        return ConfigurationName::isValid($name);
    }

    /**
     * The fields a new configuration still lacks. An update inherits them from the stored
     * document; a create has nothing to inherit from, and a configuration without a loader,
     * a format or a target class is not one the importer can run.
     *
     * @param array<string, mixed> $state
     *
     * @return list<string>
     */
    public static function missingForCreate(array $state): array
    {
        $missing = [];
        foreach (self::REQUIRED_TO_CREATE as $path) {
            $value = self::at($state, $path);
            if ($value === null || $value === '') {
                $missing[] = $path;
            }
        }

        return $missing;
    }

    /**
     * The settings a proposal changes that cannot take effect, because the switch they sit
     * behind is off in the same document. The reviewer would see a change to a field the
     * editor does not even show, and the import would ignore it.
     *
     * The other way round, a switch the proposal turns off while a setting behind it stays on
     * leaves that setting hidden in the editor but still read by the import: delta check
     * without an id column queues no row at all, and a cleanup could not be switched off.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $state
     *
     * @return list<string>
     */
    public static function ineffectiveChanges(array $stored, array $state): array
    {
        $problems = [];
        foreach (self::GATED as $path => $switch) {
            $gateOff = self::isOffAt($switch, self::at($state, $switch));
            if (
                $gateOff
                && in_array($path, self::NEEDS_ITS_SETTING, true)
                && self::isOnSwitch($path, self::at($state, $path))
                && !self::isOffAt($switch, self::at($stored, $switch))
            ) {
                $problems[] = sprintf(
                    '%s needs %s; switch %s off in the same proposal, or keep %s',
                    $path,
                    $switch,
                    $path,
                    $switch,
                );

                continue;
            }

            $before = self::at($stored, $path);
            $after = self::at($state, $path);
            if ($before === $after || self::isOffAt($path, $after)) {
                continue;
            }
            if ($gateOff) {
                $problems[] = sprintf(
                    '%s has no effect while %s is off; switch it on in the same proposal, or leave %s as it is',
                    $path,
                    $switch,
                    $path,
                );
            }
        }

        return $problems;
    }

    /**
     * The switches a new configuration turns on without their id column: delta check would
     * never queue a row, cleanup would run hidden in the editor. A create is reviewed whole, so
     * only this is judged, not the inert values a copy carries.
     *
     * @param array<string, mixed> $state
     *
     * @return list<string>
     */
    public static function switchesWithoutTheirSetting(array $state): array
    {
        $problems = [];
        foreach (self::NEEDS_ITS_SETTING as $path) {
            $needed = self::GATED[$path];
            if (self::isOnSwitch($path, self::at($state, $path)) && self::isOff(self::at($state, $needed))) {
                $problems[] = sprintf('%s needs %s; set %s, or switch %s off', $path, $needed, $needed, $path);
            }
        }

        return $problems;
    }

    private static function isOff(mixed $value): bool
    {
        return $value === null || $value === '' || $value === false;
    }

    /** A switch is off as the importer reads it (`0` and `"0"` too); any other setting only when empty. */
    private static function isOffAt(string $path, mixed $value): bool
    {
        return in_array($path, self::SWITCHES, true) ? !self::isOnSwitch($path, $value) : self::isOff($value);
    }

    /** The importer reads a switch as on whenever it is truthy (`empty()`, a loose bool cast), not only `true`. */
    private static function isOnSwitch(string $path, mixed $value): bool
    {
        return in_array($path, self::SWITCHES, true) && is_scalar($value) && (bool) $value;
    }
}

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
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_scalar;
use function is_string;
use function sprintf;

/**
 * Whether the permissions section is an ACL the Data Hub reads as the review shows it.
 *
 * Configuration::isAllowed keys its entries on name: one entry for a name nobody has still
 * replaces the adapter permission every non-admin had, and a flag that is not a boolean is
 * granted for a user but denied for a role. Entries equal to a stored one are not judged.
 *
 * @internal
 */
final readonly class PermissionsCheck
{
    private const string SECTION = 'permissions';

    /** list => what an entry in it names */
    private const array LISTS = ['user' => 'user', 'role' => 'role'];

    private const array FLAGS = ['read', 'update', 'delete'];

    /** what the editor stores beside the flags */
    private const array ENTRY_KEYS = ['id', 'name', ...self::FLAGS];

    public function __construct(private ConfigPrincipalsInterface $principals)
    {
    }

    /**
     * @return list<string>
     */
    public function problems(mixed $permissions, mixed $stored): array
    {
        if ($permissions === null) {
            return [];
        }

        if (!is_array($permissions) || ($permissions !== [] && array_is_list($permissions))) {
            return [self::SECTION . ' must be an object with a user and a role list.'];
        }

        $problems = [];
        foreach (array_diff(array_keys($permissions), array_keys(self::LISTS)) as $key) {
            $problems[] = sprintf('%s.%s is not a permissions list; use user or role.', self::SECTION, $key);
        }

        foreach (self::LISTS as $list => $kind) {
            $storedEntries = is_array($stored) && is_array($stored[$list] ?? null) ? $stored[$list] : [];
            $problems = [...$problems, ...$this->listProblems($list, $kind, $permissions[$list] ?? [], $storedEntries)];
        }

        return $problems;
    }

    /**
     * @param array<mixed> $storedEntries
     *
     * @return list<string>
     */
    private function listProblems(string $list, string $kind, mixed $entries, array $storedEntries): array
    {
        $where = self::SECTION . '.' . $list;
        if (!is_array($entries) || !array_is_list($entries)) {
            return [sprintf('%s must be a list of entries.', $where)];
        }

        $untouched = array_map(KeySorted::of(...), $storedEntries);
        $problems = [];
        foreach ($entries as $index => $entry) {
            if (!in_array(KeySorted::of($entry), $untouched, true)) {
                $problems = [...$problems, ...$this->entryProblems(sprintf('%s[%d]', $where, $index), $kind, $entry)];
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function entryProblems(string $where, string $kind, mixed $entry): array
    {
        if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
            return [sprintf('%s must be an entry: an object with a name and read, update and delete flags.', $where)];
        }

        $problems = [];
        foreach (array_diff(array_keys($entry), self::ENTRY_KEYS) as $key) {
            $problems[] = sprintf('%s.%s is not a permission; use %s.', $where, $key, implode(', ', self::FLAGS));
        }

        $name = $entry['name'] ?? null;
        if (!is_string($name) || $name === '') {
            $problems[] = sprintf('%s.name is missing: every entry names a %s.', $where, $kind);
        } elseif (!($kind === 'user' ? $this->principals->hasUser($name) : $this->principals->hasRole($name))) {
            $problems[] = sprintf(
                '%s.name "%s" is not a %s here; take the name from list_config_principals.',
                $where,
                $name,
                $kind,
            );
        }

        foreach (self::FLAGS as $flag) {
            if (array_key_exists($flag, $entry) && !is_bool($entry[$flag])) {
                $problems[] = sprintf(
                    '%s.%s must be true or false, not %s.',
                    $where,
                    $flag,
                    $this->describe($entry[$flag]),
                );
            }
        }

        return $problems;
    }

    private function describe(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        return is_scalar($value) ? '"' . $value . '"' : 'a list or an object';
    }
}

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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun;

/**
 * What an import would do with one row of the file.
 *
 * @internal
 */
final readonly class DryRunRow
{
    public const string UPDATE = 'update';

    public const string CREATE = 'create';

    /**
     * @param int $row the row's number in the file, the header row counted
     * @param string|null $action UPDATE or CREATE; null if the row means no object, which skips it in any case
     * @param string|null $error why the row means no object
     * @param list<array{old: string|null, new: string|null}> $values per field shown, the value before and after
     * @param list<array{field: int|null, label: string, value: string, message: string}> $invalid the values that
     *     cannot go into their field, which is named by its position among those shown, null for one not shown
     * @param bool $blocked whether a save would refuse the row even without its invalid values
     * @param list<int> $leftOut the positions among the plan's writers of the fields the row cannot write
     */
    public function __construct(
        public int $row,
        public string $matchValue,
        public ?string $action,
        public ?string $error = null,
        public array $values = [],
        public array $invalid = [],
        public bool $blocked = false,
        public array $leftOut = [],
    ) {
    }

    /**
     * @param array<mixed> $data what toArray() gave, read back from storage
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['row'] ?? 0),
            (string) ($data['matchValue'] ?? ''),
            in_array($data['action'] ?? null, [self::UPDATE, self::CREATE], true) ? $data['action'] : null,
            is_string($data['error'] ?? null) ? $data['error'] : null,
            is_array($data['values'] ?? null) ? array_values($data['values']) : [],
            is_array($data['invalid'] ?? null) ? array_values($data['invalid']) : [],
            ($data['blocked'] ?? false) === true,
            is_array($data['leftOut'] ?? null) ? array_values(array_map(intval(...), $data['leftOut'])) : []
        );
    }

    /**
     * @return array{
     *     row: int,
     *     matchValue: string,
     *     action: string|null,
     *     error: string|null,
     *     values: list<array{old: string|null, new: string|null}>,
     *     invalid: list<array{field: int|null, label: string, value: string, message: string}>,
     *     blocked: bool,
     *     leftOut: list<int>
     * }
     */
    public function toArray(): array
    {
        return [
            'row' => $this->row,
            'matchValue' => $this->matchValue,
            'action' => $this->action,
            'error' => $this->error,
            'values' => $this->values,
            'invalid' => $this->invalid,
            'blocked' => $this->blocked,
            'leftOut' => $this->leftOut,
        ];
    }

    public function hasErrors(): bool
    {
        return $this->action === null || $this->invalid !== [];
    }

    /**
     * Whether "Import them without the invalid values" imports the row.
     */
    public function importsWithoutInvalidValues(): bool
    {
        return $this->action !== null && !$this->blocked;
    }
}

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

use Pimcore\Bundle\DataImporterBundle\AdHocImport\FieldAccess;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\LanguageRights;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\RowRights;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\StoreKey;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ValueText;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatch;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatchOutcome;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\TextMatchValue;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\ClassDefinition\Data\Datetime;
use Pimcore\Model\DataObject\ClassDefinition\Data\Multiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\User;
use Pimcore\Tool;

/**
 * Finds out what an import would do with every row of a file: which object it updates or creates, what changes and
 * which rows or values it cannot take. Saves nothing: the objects change in memory only, and a save tried meanwhile
 * fails.
 *
 * @internal
 *
 * @phpstan-import-type Refusal from StoreGroupCheck
 */
final readonly class DryRunner // NOSONAR php:S1200 one row's whole check: match, rights, writes, values
{
    // the objects a file changes in memory are dropped from the runtime cache now and then, so they stay few
    private const int ROWS_BETWEEN_CLEANUPS = 100;

    public function __construct(
        private MappingApplicationScope $scope,
        private DryRunMessages $messages,
        private RowRights $rights,
    ) {
    }

    /**
     * @param (callable(): void)|null $rowChecked told after each row, for a caller that shows it is still at work
     *
     * @return list<DryRunRow> in the order of the file
     */
    public function run(DryRunPlan $plan, ?callable $rowChecked = null): array
    {
        return $this->scope->run(null, function () use ($plan, $rowChecked): array {
            $storeCheck = $this->storeCheck($plan);
            $finalWriters = $this->finalWriters($plan->writers);
            $results = [];
            $index = 0;

            try {
                foreach ($plan->rows as $row) {
                    $results[] = $this->checkRow(
                        $plan,
                        $storeCheck,
                        $finalWriters,
                        $row,
                        $index,
                        $plan->firstRowNumber + $index
                    );
                    ++$index;
                    if ($rowChecked !== null) {
                        $rowChecked();
                    }
                    if ($index % self::ROWS_BETWEEN_CLEANUPS === 0) {
                        \Pimcore::collectGarbage();
                    }
                }
            } finally {
                \Pimcore::collectGarbage();
            }

            return $results;
        });
    }

    /**
     * @param list<FieldWriter> $writers
     *
     * @return array<int, true> the positions of the last writer of each field: a save sees only what that one leaves
     */
    private function finalWriters(array $writers): array
    {
        $lastOfField = [];
        foreach ($writers as $position => $writer) {
            $field = $writer->field();
            $lastOfField[json_encode([$field->key, $field->language, $field->storeKey?->id()])] = $position;
        }

        return array_fill_keys(array_values($lastOfField), true);
    }

    /**
     * A value the field refuses after its transformations is told as they made it, not as the file has it.
     *
     * @param array<int|string, mixed> $row
     */
    private function toldValue(
        FieldWriter $writer,
        ?ValueError $writeError,
        int $index,
        array $row,
        User $user
    ): ?string {
        return ($writeError === null ? $writer->writtenValue($index, $user) : null) ?? $writer->fileValue($row);
    }

    /**
     * @param array<int, true> $finalWriters
     * @param array<int|string, mixed> $row
     */
    private function checkRow(
        DryRunPlan $plan,
        StoreGroupCheck $storeCheck,
        array $finalWriters,
        array $row,
        int $index,
        int $rowNumber
    ): DryRunRow {
        $match = $plan->matcher->match($row, $rowNumber);
        $object = $match->element;
        if (!$object instanceof Concrete) {
            return $this->errorRow(
                $plan,
                $match,
                $row,
                $this->messages->rowError(
                    $match,
                    $plan->matchField,
                    $plan->targetFolder,
                    $plan->newObjectFolder,
                    $plan->user,
                    $plan->matchLanguage
                ),
                $rowNumber
            );
        }

        $isNew = $match->outcome === RowMatchOutcome::New;
        // a row the run would refuse is refused here: what an object the user may not see holds is not told
        $refusal = $this->rights->objectRefusal($object, $isNew, $plan, $plan->user, $match->matchValue);
        if ($refusal !== null) {
            return $this->errorRow($plan, $match, $row, $refusal, $rowNumber);
        }

        $shownAt = array_flip($plan->shown);
        $values = [];
        $invalid = [];
        $leftOut = [];
        $stores = $storeCheck->stores($object);
        // what the object holds in a language the user may not view is not told, before or after the row
        $viewable = LanguageRights::toView($object, $plan->user);
        foreach ($plan->writers as $position => $writer) {
            $field = $writer->field();
            $readable = $viewable->allows($field->language);
            $old = $this->shownValue($object, $field, $plan->user, $readable && !$isNew);
            $writeError = $writer->write($object, $index, $row);
            $error = $writeError ?? (isset($finalWriters[$position]) ? $this->validate($object, $field) : null);
            $told = $this->toldValue($writer, $writeError, $index, $row, $plan->user);
            if ($error !== null) {
                $leftOut[$position] = true;
                $value = $told ?? '';
                $invalid[] = [
                    'field' => $shownAt[$position] ?? null,
                    'label' => $field->label,
                    'value' => $value,
                    'message' => $this->messages->valueError($error, $field->label, $value, $plan->user),
                ];
            }
            $values[$position] = [
                'old' => $old,
                'new' => $error === null && $readable
                    ? $this->read($object, $field, $plan->user)
                    : $told,
            ];
        }

        $blocked = false;
        if ($object->isPublished()) {
            $refusals = $storeCheck->refusedWithout($object, $stores, $plan->writers, $leftOut, $index, $row);
            $blocked = $refusals['remaining'] !== [];
            array_push(
                $invalid,
                ...$this->refusedEntries(
                    $plan,
                    $storeCheck,
                    [...$refusals['lifted'], ...$refusals['remaining']],
                    $this->reportedStoreKeys($plan->writers, $leftOut),
                    $shownAt
                )
            );
            $leftOut = $refusals['leftOut'];
        }

        $this->forget($object);

        $refusal = $this->rights->languageRefusal($object, $isNew, $plan->writers, array_keys($leftOut), $plan->user);
        if ($refusal !== null) {
            return $this->errorRow($plan, $match, $row, $refusal, $rowNumber);
        }

        return new DryRunRow(
            $rowNumber,
            $match->matchValue,
            $isNew ? DryRunRow::CREATE : DryRunRow::UPDATE,
            null,
            array_map(static fn (int $position): array => $values[$position], $plan->shown),
            $invalid,
            $blocked,
            array_keys($leftOut)
        );
    }

    /**
     * @param list<FieldWriter> $writers
     * @param array<int, true> $leftOut the positions of the writers whose value was refused
     *
     * @return array<string, true> the store keys a column has already reported
     */
    private function reportedStoreKeys(array $writers, array $leftOut): array
    {
        $reported = [];
        foreach (array_keys($leftOut) as $position) {
            $field = $writers[$position]->field();
            if ($field->storeKey !== null) {
                $reported[$field->key . '/' . $field->storeKey->id()] = true;
            }
        }

        return $reported;
    }

    /**
     * What a row wrote stays in memory, so the next row that reads this object, as a parent or a reference, loads it
     * as it is saved.
     */
    private function forget(Concrete $object): void
    {
        if ($object->getId() !== null) {
            RuntimeCache::set(ElementService::getElementCacheTag('object', $object->getId()), null);
        }
    }

    /**
     * A row that means no object: it shows only what the file says.
     *
     * @param array<int|string, mixed> $row
     */
    private function errorRow(DryRunPlan $plan, RowMatch $match, array $row, string $error, int $rowNumber): DryRunRow
    {
        return new DryRunRow(
            $rowNumber,
            $match->matchValue,
            null,
            $error,
            array_map(
                static fn (int $position): array => [
                    'old' => null,
                    'new' => $plan->writers[$position]->fileValue($row),
                ],
                $plan->shown
            )
        );
    }

    /**
     * @param list<Refusal> $refusals
     * @param array<string, true> $reportedStoreKeys the store keys a column has already reported
     * @param array<int, int> $shownAt
     *
     * @return list<array{field: int|null, label: string, value: string, message: string}>
     */
    private function refusedEntries(
        DryRunPlan $plan,
        StoreGroupCheck $storeCheck,
        array $refusals,
        array $reportedStoreKeys,
        array $shownAt
    ): array {
        $entries = [];
        foreach ($refusals as $refused) {
            if (!$this->isReported($refused, $reportedStoreKeys)) {
                array_push($entries, ...$this->refusedEntriesOf($plan, $storeCheck, $refused, $shownAt));
            }
        }

        return $entries;
    }

    /**
     * @param array{field: string, key: StoreKey|null} $refused
     * @param array<string, true> $reportedStoreKeys the store keys a column has already reported
     */
    private function isReported(array $refused, array $reportedStoreKeys): bool
    {
        return $refused['key'] !== null && isset($reportedStoreKeys[$refused['field'] . '/' . $refused['key']->id()]);
    }

    /**
     * @param array{
     *     field: string,
     *     key: StoreKey|null,
     *     label: string,
     *     value: string,
     *     error: ValueError,
     *     languages: list<string>
     * } $refused
     * @param array<int, int> $shownAt
     *
     * @return list<array{field: int|null, label: string, value: string, message: string}> one per column it marks
     */
    private function refusedEntriesOf(
        DryRunPlan $plan,
        StoreGroupCheck $storeCheck,
        array $refused,
        array $shownAt
    ): array {
        $fields = array_map(
            static fn (int $position): ?int => $shownAt[$position] ?? null,
            array_keys($storeCheck->writersOf($plan->writers, $refused))
        );
        $message = $this->messages->valueError($refused['error'], $refused['label'], $refused['value'], $plan->user);

        return array_map(
            static fn (?int $field): array => [
                'field' => $field,
                'label' => $refused['label'],
                'value' => $refused['value'],
                'message' => $message,
            ],
            array_values(array_unique($fields === [] ? [null] : $fields))
        );
    }

    private function storeCheck(DryRunPlan $plan): StoreGroupCheck
    {
        $stores = [];
        foreach ($plan->writers as $writer) {
            $field = $writer->field();
            if ($field->storeKey !== null && $field->key !== null) {
                $stores[$field->key] = true;
            }
        }

        // only a classification store needs the system's languages
        return new StoreGroupCheck(
            array_keys($stores),
            $stores === [] ? [] : Tool::getValidLanguages(),
            StoreGroupKeys::of(...)
        );
    }

    /**
     * What the object holds now, if the user may be told.
     */
    private function shownValue(Concrete $object, ImportField $field, User $user, bool $told): ?string
    {
        return $told ? $this->read($object, $field, $user) : null;
    }

    private function read(Concrete $object, ImportField $field, User $user): ?string
    {
        if ($field->key === null) {
            return null;
        }

        $value = FieldAccess::read($object, $field->key, $field->language, $field->storeKey);

        return $value instanceof \DateTimeInterface
            && FieldAccess::definition($object->getClass(), $field->key, $field->storeKey) instanceof Datetime
            ? ValueText::ofDateTime($value)
            : ValueText::of($value, $user);
    }

    /**
     * What saving the object would refuse about the field's new value. Pimcore checks an unpublished object, as a new
     * one is, without its mandatory fields and lengths.
     */
    private function validate(Concrete $object, ImportField $field): ?ValueError
    {
        $definition = $field->key === null
            ? null
            : FieldAccess::definition($object->getClass(), $field->key, $field->storeKey);
        if ($definition === null) {
            return null;
        }

        $value = FieldAccess::read($object, $field->key, $field->language, $field->storeKey);
        if ($definition->isEmpty($value)) {
            // a store key's mark is its group's, and the group is checked once the row is written
            return $field->storeKey === null && $definition->getMandatory() && $object->isPublished()
                ? ValueError::Required
                : null;
        }

        if ($definition instanceof Select || $definition instanceof Multiselect) {
            return $this->areOptions($value, $definition) ? null : ValueError::NotAnOption;
        }

        try {
            $definition->checkValidity($value, !$object->isPublished(), ['object' => $object]);
        } catch (ValidationException) {
            return ValueError::Invalid;
        }

        return null;
    }

    /**
     * Not the field's checkValidity(), which looks at the options only if the field enforces them.
     */
    private function areOptions(mixed $value, Select|Multiselect $definition): bool
    {
        if ($definition instanceof Select) {
            return !is_string($value) || TextMatchValue::fits($value, $definition);
        }

        $options = $definition->getOptions();
        if (!is_array($value) || !$options || $definition->dynamicOptions || !$definition->useConfiguredOptions()) {
            return true;
        }

        $allowed = array_map(strval(...), array_column($options, 'value'));
        foreach ($value as $item) {
            if (!in_array((string) $item, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}

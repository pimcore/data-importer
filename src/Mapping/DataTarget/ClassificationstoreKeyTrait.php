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

namespace Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget;

use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScopeAwareTrait;
use Pimcore\Bundle\DataImporterBundle\PimcoreDataImporterBundle;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore as ClassificationstoreDefinition;
use Pimcore\Model\DataObject\Classificationstore as ClassificationstoreModel;
use Pimcore\Model\DataObject\Classificationstore\DefinitionCache;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig\Listing as GroupConfigListing;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig\Listing as KeyConfigListing;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation\Listing as KeyGroupRelationListing;
use Pimcore\Model\DataObject\Classificationstore\LocalizationResolver;
use Pimcore\Model\DataObject\Classificationstore\Service as ClassificationstoreService;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\MultiValue;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\DataObject\Exception\UnsupportedEngineFeatureException;
use Pimcore\Model\DataObject\Service as DataObjectService;
use Pimcore\Model\Element\ElementInterface;

/**
 * What the two classification store data targets share: resolving a key reference given as
 * identifiers or as an integer pair, and writing a value that may be qualified by a variant or be one
 * of several.
 *
 * @internal
 */
trait ClassificationstoreKeyTrait
{
    use MappingApplicationScopeAwareTrait;

    private const KEY_MESSAGE_PREFIX = 'Classification store key ';

    /**
     * The bucket a value with no language of its own sits in, which is what core reads a null language
     * as ({@see ClassificationstoreModel::getLocalizedKeyValue()}).
     */
    private const DEFAULT_LANGUAGE = 'default';

    private ?string $configName = null;

    /**
     * @var array<string, KeyGroupRelation|null> the key assignment per `<GROUP_ID>-<KEY_ID>`, held
     *                                           for the run so that one import row does not cost
     *                                           one query per value
     */
    private array $keyGroupRelations = [];

    /**
     * @var array<string, string|null> the `<GROUP_ID>-<KEY_ID>` an identifier reference resolved to,
     *                                 per store and reference
     */
    private array $identifierPairs = [];

    /**
     * @var array<string, bool> whether a key is localized in a field, per `<KEY_ID>-<FIELD_NAME>`, held for the run
     *                          so that one value does not cost one resolver call
     */
    private array $keyLocalization = [];

    /**
     * @var array<string, true> the `<KEY_ID>-<FIELD_NAME>` already warned about for lacking a language
     */
    private array $languageWarned = [];

    public function __construct(
        private readonly ApplicationLogger $applicationLogger,
        private readonly LocalizationResolver $localizationResolver
    ) {
    }

    public function setConfigName(string $configName): void
    {
        $this->configName = $configName;
    }

    private function logWarning(string $logMessage): void
    {
        if ($this->reportWarningIfAppliedWithoutSaving($logMessage)) {
            return;
        }

        $this->applicationLogger->warning($logMessage . ' ', [
            'component' => PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . $this->configName,
        ]);
    }

    /**
     * @throws InvalidConfigurationException
     */
    private function resolveStoreId(ElementInterface $element, string $fieldName): int
    {
        $definition = $element instanceof Concrete ? $element->getClass()->getFieldDefinition($fieldName) : null;
        if (!$definition instanceof ClassificationstoreDefinition) {
            throw new InvalidConfigurationException('Field ' . $fieldName . ' is not a classification store.');
        }

        return (int) $definition->getStoreId();
    }

    /**
     * The language a value of the key is written under: the configured one where the key is localized in the
     * field, none where it is not.
     *
     * @throws InvalidConfigurationException
     */
    private function resolveLanguage(
        ElementInterface $element,
        string $fieldName,
        int $keyId,
        ?string $language
    ): ?string {
        $definition = $element instanceof Concrete ? $element->getClass()->getFieldDefinition($fieldName) : null;
        if (!$definition instanceof ClassificationstoreDefinition) {
            throw new InvalidConfigurationException('Field ' . $fieldName . ' is not a classification store.');
        }

        $cacheKey = $keyId . '-' . $fieldName;
        $this->keyLocalization[$cacheKey] ??= $this->localizationResolver->isKeyLocalized($keyId, $definition);
        if (!$this->keyLocalization[$cacheKey]) {
            return null;
        }

        if ($language === null || $language === '') {
            if (!isset($this->languageWarned[$cacheKey])) {
                $this->languageWarned[$cacheKey] = true;
                $this->logWarning(
                    self::KEY_MESSAGE_PREFIX . $keyId . ' of field ' . $fieldName . ' is localized, but the '
                    . 'mapping entry carries no language; its value is written to the default bucket, not under a '
                    . 'language. Choose a language in the mapping entry.'
                );
            }

            return null;
        }

        return $language;
    }

    /**
     * Reads the assignments of every identifier reference not held yet with three statements, however many there are.
     *
     * @param ClassificationstoreKeyReference[] $references
     */
    private function preloadIdentifierReferences(array $references, int $storeId): void
    {
        $pending = [];
        foreach ($references as $reference) {
            $cacheKey = $this->identifierCacheKey($reference, $storeId);
            if ($reference->isIdentifier && !array_key_exists($cacheKey, $this->identifierPairs)) {
                $pending[] = $reference;
            }
        }

        if ($pending === []) {
            return;
        }

        $groupIds = $this->loadIdsByIdentifier(new GroupConfigListing(), array_column($pending, 'group'), $storeId);
        $keyIds = $this->loadIdsByIdentifier(new KeyConfigListing(), array_column($pending, 'key'), $storeId);

        // read in one go too: the store resolves the definition of every key it is handed a value for
        DefinitionCache::load(array_values($keyIds));

        $relations = [];
        if ($groupIds !== [] && $keyIds !== []) {
            $list = new KeyGroupRelationListing();
            $list->setCondition(
                '`groupId` IN (' . $this->placeholders($groupIds) . ') '
                . 'AND `keyId` IN (' . $this->placeholders($keyIds) . ')',
                [...array_values($groupIds), ...array_values($keyIds)]
            );
            foreach ($list->load() as $relation) {
                $relations[$relation->getGroupId() . '-' . $relation->getKeyId()] = $relation;
            }
        }

        foreach ($pending as $reference) {
            $pair = ($groupIds[$reference->group] ?? 0) . '-' . ($keyIds[$reference->key] ?? 0);
            $cacheKey = $this->identifierCacheKey($reference, $storeId);
            $this->identifierPairs[$cacheKey] = isset($relations[$pair]) ? $pair : null;
            if (isset($relations[$pair])) {
                $this->keyGroupRelations[$pair] = $relations[$pair];
            }
        }
    }

    /**
     * @param GroupConfigListing|KeyConfigListing $list
     * @param string[] $identifiers
     *
     * @return array<string, int> identifier => id
     */
    private function loadIdsByIdentifier($list, array $identifiers, int $storeId): array
    {
        $identifiers = array_values(array_unique($identifiers));
        $list->setCondition(
            '`identifier` IN (' . $this->placeholders($identifiers) . ') AND `storeId` = ?',
            [...$identifiers, $storeId]
        );

        $ids = [];
        foreach ($list->load() as $config) {
            $ids[(string) $config->getIdentifier()] = (int) $config->getId();
        }

        return $ids;
    }

    private function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private function identifierCacheKey(ClassificationstoreKeyReference $reference, int $storeId): string
    {
        return $storeId . ':' . $reference->reference;
    }

    /**
     * The assignment a reference names, null when the group does not hold the key.
     *
     * @throws InvalidConfigurationException
     */
    private function resolveRelation(
        ClassificationstoreKeyReference $reference,
        ElementInterface $element,
        string $fieldName
    ): ?KeyGroupRelation {
        if (!$reference->isIdentifier) {
            return $this->resolveKeyGroupRelation((int) $reference->group, (int) $reference->key);
        }

        $storeId = $this->resolveStoreId($element, $fieldName);
        $this->preloadIdentifierReferences([$reference], $storeId);
        $pair = $this->identifierPairs[$this->identifierCacheKey($reference, $storeId)];

        return $pair === null ? null : $this->keyGroupRelations[$pair];
    }

    private function resolveKeyGroupRelation(int $groupId, int $keyId): ?KeyGroupRelation
    {
        $cacheKey = $groupId . '-' . $keyId;
        if (!array_key_exists($cacheKey, $this->keyGroupRelations)) {
            $this->keyGroupRelations[$cacheKey] = KeyGroupRelation::getByGroupAndKeyId($groupId, $keyId);
        }

        return $this->keyGroupRelations[$cacheKey];
    }

    private function resolveDefinition(?KeyGroupRelation $relation): ?Data
    {
        return $relation instanceof KeyGroupRelation
            ? ClassificationstoreService::getFieldDefinitionFromKeyConfig($relation)
            : null;
    }

    /**
     * The definition of the VALUE a key holds, which for a wrapper is its delegate's and not its own:
     * the one boundary core resolves an inner type at ({@see ClassificationstoreService::getValueDefinition()}).
     * A wrapper naming no inner type answers itself.
     */
    private function resolveValueDefinition(?Data $definition): ?Data
    {
        return ClassificationstoreService::getValueDefinition($definition);
    }

    /**
     * An advanced relation key holds one metadata object per relation, while a pipeline produces
     * the plain elements - the same value a plain relation key takes, because no operator knows
     * about metadata columns. For a class attribute the choice is made by picking the
     * {@see ManyToManyRelation} data target, which wraps them; a classification store key has no
     * such second target, so the value is wrapped here. The metadata columns stay empty, exactly
     * as they do for a class attribute written that way.
     *
     * Without this a key of either advanced relation type is refused on save with
     * `Expected DataObject\Data\ObjectMetadata`, so the type could not be imported at all.
     *
     * Dispatched on the definition of the VALUE, not on the key's own: a `multiValue` key over an
     * advanced relation is a key type of its own - its type column reads `multiValue` and the picker
     * offers it on its delegate's type - and matching the wrapper left its elements unwrapped, which
     * is the same refusal on save.
     */
    private function wrapAdvancedRelations(mixed $value, ?Data $definition): mixed
    {
        if (!is_array($value) || $value === []) {
            return $value;
        }

        // the key's own name, which a wrapper carries and its delegate blob need not
        $fieldname = $definition?->getName();
        $valueDefinition = $this->resolveValueDefinition($definition);
        $wrap = match (true) {
            $valueDefinition instanceof AdvancedManyToManyObjectRelation => static fn (mixed $element): mixed
                => $element instanceof Concrete ? new ObjectMetadata($fieldname, [], $element) : $element,
            $valueDefinition instanceof AdvancedManyToManyRelation => static fn (mixed $element): mixed
                => $element instanceof ElementInterface ? new ElementMetadata($fieldname, [], $element) : $element,
            default => null,
        };

        return $wrap === null ? $value : array_map($wrap, $value);
    }

    /**
     * One value of a key through the setter of its own slot, or - where the entry names a variant - through the
     * qualified write, which replaces the value of the addressed variant.
     *
     * @throws InvalidConfigurationException
     */
    private function writeKeyValue(
        ClassificationstoreModel $classificationStore,
        ClassificationstoreKeySlot $slot,
        mixed $value,
        ?string $language
    ): void {
        $value = $this->wrapAdvancedRelations($value, $slot->definition);

        $variant = $slot->variant;
        if ($variant === null) {
            $classificationStore->setLocalizedKeyValue($slot->groupId, $slot->keyId, $value, $language);

            return;
        }

        if (!in_array($variant, $slot->declaration()?->getVariantNames() ?? [], true)) {
            throw new InvalidConfigurationException(
                self::KEY_MESSAGE_PREFIX . $slot->token . ' does not declare the variant `' . $variant . '`.'
            );
        }

        $entryLanguage = $language === '' ? null : $language;

        try {
            $classificationStore->setKeyValues(
                $slot->groupId,
                $slot->keyId,
                [new MultiValue($value, $entryLanguage, $variant, 0)]
            );
        } catch (UnsupportedEngineFeatureException) {
            $this->logWarning($this->engineWarning($slot->token, $variant));
            $classificationStore->setLocalizedKeyValue($slot->groupId, $slot->keyId, $value, $language);
        }
    }

    /**
     * Whether the slot {@see self::writeKeyValue()} would address already holds a value - the key's own
     * language where the key is localized, the named variant where the entry names one, and the default
     * bucket otherwise. No other slot is consulted: neither the fallback language, nor the default
     * language of a localized key, nor another variant of the same key.
     *
     * Only asked where `writeIfTargetIsNotEmpty` is off, so an entry that does not carry the setting
     * costs no read at all.
     *
     * Read with unpublished elements shown, as {@see Direct::checkAssignData()} reads the current value
     * of a class attribute and as
     * {@see \Pimcore\Bundle\DataImporterBundle\AdHocImport\FieldAccess::read()} reads a store key: a
     * relation key whose elements are all unpublished holds them, whatever the context the import runs
     * in hides, and the entry asked for that value to be kept.
     *
     * Read with inherited values counting where the object's class allows inheritance and not read where
     * it does not, which is the split
     * {@see \Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\StoreGroupCheck::savedValue()} makes for
     * the same question. Pinned here rather than per read, because both slots the question is asked of
     * answer it from the ambient flag and neither may answer it from the request the import happens to
     * run in: the unqualified read walks the chain in
     * {@see ClassificationstoreModel::getLocalizedKeyValue()}, the qualified one in
     * {@see ClassificationstoreModel::getQualifiedItems()}, and the flag defaults to off - so a variant
     * left to it would judge an inherited value 'holds nothing' on a class that does inherit, and would
     * reach the parent's value inside a request that has switched inheritance on for a class that does
     * not.
     *
     * @throws \Exception
     */
    private function keyHoldsAValue(
        ElementInterface $element,
        ClassificationstoreModel $classificationStore,
        ClassificationstoreKeySlot $slot,
        ?string $language
    ): bool {
        $hideUnpublished = DataObject::getHideUnpublished();
        DataObject::setHideUnpublished(false);

        try {
            return DataObjectService::useInheritedValues(
                $element instanceof Concrete && $element->getClass()->getAllowInherit(),
                fn (): bool => $this->slotHoldsAValue($classificationStore, $slot, $language)
            );
        } finally {
            DataObject::setHideUnpublished($hideUnpublished);
        }
    }

    /**
     * The question itself, {@see self::keyHoldsAValue()} being the read context it is asked in.
     *
     * @throws \Exception
     */
    private function slotHoldsAValue(
        ClassificationstoreModel $classificationStore,
        ClassificationstoreKeySlot $slot,
        ?string $language
    ): bool {
        if ($slot->variant !== null) {
            try {
                $values = $classificationStore->getKeyValues(
                    $slot->groupId,
                    $slot->keyId,
                    $language,
                    $slot->variant
                );

                // the empty list an untouched variant answers with holds nothing, and reaches no
                // predicate; a variant that holds anything holds it at the one position the write
                // addresses, which is the only position `getKeyValues()` answers with
                return $values !== [] && !$this->isEmptyKeyValue(reset($values), $slot);
            } catch (UnsupportedEngineFeatureException) {
                // the engine cannot address the variant, so the write degrades to the unqualified slot
                // ({@see self::writeKeyValue()}) and the question is asked of the slot it degrades to
            }
        }

        $value = $this->unqualifiedKeyValue($classificationStore, $slot, $language);

        return !$this->isEmptyKeyValue($value, $slot);
    }

    /**
     * The value the unqualified slot holds: the one the write addresses, with the fallback language and
     * the default language both suppressed, as
     * {@see \Pimcore\Bundle\DataImporterBundle\AdHocImport\FieldAccess::read()} reads a store key.
     * Inheritance is the read context {@see self::keyHoldsAValue()} pins, not this getter's own business.
     *
     * One getter answers it for both an inheriting and a non-inheriting class: reading the items of a
     * non-inheriting class instead would answer a different question of the same stored value, because
     * the items carry a relation key as the stored descriptor until something resolves it, while the
     * getter resolves it into its elements - so the same key would be judged held on one class and empty
     * on another.
     *
     * One consequence of reading the way a reader reads: a `calculatedValue` key is judged on its computed
     * value, as it is for `Direct`, which reads the current value of a class attribute through the plain
     * getter as well.
     *
     * @throws \Exception
     */
    private function unqualifiedKeyValue(
        ClassificationstoreModel $classificationStore,
        ClassificationstoreKeySlot $slot,
        ?string $language
    ): mixed {
        $language = ($language === null || $language === '') ? self::DEFAULT_LANGUAGE : $language;

        return $classificationStore->getLocalizedKeyValue(
            $slot->groupId,
            $slot->keyId,
            $language,
            true,
            true
        );
    }

    /**
     * Whether a value the slot holds counts as no value: asked of the definition of the VALUE the key
     * holds where one resolves, as {@see Direct::checkAssignData()} asks the field definition, and of the
     * falsiness test the two targets share where none does - the advanced relation case, where
     * {@see self::resolveDefinition()} answers null.
     */
    private function isEmptyKeyValue(mixed $value, ClassificationstoreKeySlot $slot): bool
    {
        $definition = $this->resolveValueDefinition($slot->definition);

        return $definition instanceof Data ? $definition->isEmpty($value) : $this->isEmptySourceValue($value);
    }

    private function engineWarning(string $token, string $variant): string
    {
        return self::KEY_MESSAGE_PREFIX . $token . ': the variant `' . $variant . '` cannot be stored, '
            . 'the engine of the store has to be flipped to one that holds variants. '
            . 'The value was written as the default variant.';
    }
}

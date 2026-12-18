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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit\ClassificationStore;

use Codeception\Test\Unit;
use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\Classificationstore;
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\ClassificationstoreBatch;
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\DataTargetInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfigurationFactory;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ClassificationStoreFixture;
use Pimcore\Model\DataObject\ClassDefinition\Data\MultiValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\QuantityValue as QuantityValueDefinition;
use Pimcore\Model\DataObject\Classificationstore as ClassificationstoreModel;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\QuantityValue;
use Pimcore\Model\DataObject\Service as DataObjectService;
use Pimcore\Tests\Support\Util\TestHelper;
use Pimcore\Tool;

/**
 * `writeIfTargetIsNotEmpty` on both classification store data targets: `Direct`'s polarity - the write
 * is skipped only where the setting is off and the key already holds a value - decided per key of a
 * batch entry, and asked of the slot the write itself addresses and of no other.
 */
class ClassificationStoreTargetNotEmptyTest extends Unit
{
    private const STORE = 'diTargetStore';

    private const GROUP = 'diTargetGroup';

    private const CLASS_NAME = 'DiCsTargetClass';

    private const CLASS_NAME_INHERIT = 'DiCsTargetInheritClass';

    private const KEY_INPUT = 'diTargetInput';

    private const KEY_OTHER = 'diTargetOther';

    private const KEY_QUANTITY = 'diTargetQuantity';

    private const KEY_VARIANT = 'diTargetVariant';

    private const TYPE_INPUT = 'input';

    private const VARIANT_METRIC = 'metric';

    private const VARIANT_IMPERIAL = 'imperial';

    private const SETTING = 'writeIfTargetIsNotEmpty';

    private const MARKER = 'writeIfTargetIsNotEmptyConfigured';

    private const SOURCE_MARKER = 'writeIfSourceIsEmptyConfigured';

    private const SOURCE_SETTING = 'writeIfSourceIsEmpty';

    private const TARGET_SINGLE = 'classificationstore';

    private const TARGET_BATCH = 'classificationstoreBatch';

    private const TARGETS = [self::TARGET_SINGLE, self::TARGET_BATCH];

    private const PRESET = 'preset';

    private const IMPORTED = 'imported';

    private const DEFAULT_LANGUAGE = 'default';

    /**
     * @var \Pimcore\Bundle\DataImporterBundle\Tests\UnitTester
     */
    protected $tester;

    private int $groupId;

    /**
     * @var array<string, int>
     */
    private array $keyIds = [];

    private string $language;

    private ?string $otherLanguage = null;

    protected function _before(): void
    {
        $fixture = new ClassificationStoreFixture();
        // an engine that holds variants, so that the variant slots of AC12 can be addressed at all
        $store = $fixture->store(self::STORE, 'document');
        $group = $fixture->group($store->getId(), self::GROUP);

        $variant = new MultiValue();
        $variant->setName(self::KEY_VARIANT);
        $variant->setDelegateDatatype(self::TYPE_INPUT);
        $variant->setVariants([self::VARIANT_METRIC, self::VARIANT_IMPERIAL]);

        $quantity = new QuantityValueDefinition();
        $quantity->setName(self::KEY_QUANTITY);

        $keys = [
            self::KEY_INPUT => [self::TYPE_INPUT, null],
            self::KEY_OTHER => [self::TYPE_INPUT, null],
            self::KEY_QUANTITY => ['quantityValue', $quantity],
            self::KEY_VARIANT => ['multiValue', $variant],
        ];

        $sorter = 1;
        foreach ($keys as $name => [$type, $definition]) {
            $key = $fixture->key($store->getId(), $name, $type, $definition);
            $fixture->relate($group->getId(), $key->getId(), $sorter++);
            $this->keyIds[$name] = $key->getId();
        }

        $fixture->classDefinition(self::CLASS_NAME, $store->getId());
        $fixture->classDefinition(self::CLASS_NAME_INHERIT, $store->getId(), true);

        $this->groupId = $group->getId();
        $languages = Tool::getValidLanguages();
        $this->language = (string)($languages[0] ?? 'en');
        $this->otherLanguage = isset($languages[1]) ? (string)$languages[1] : null;
    }

    protected function _after(): void
    {
        TestHelper::cleanUp();
    }

    /**
     * AC1. `Direct`'s polarity, which is what the switch's own tooltip reads: off keeps a held value,
     * on - and absent - writes whatever the key holds.
     */
    public function testADisabledEntryLeavesAHeldKeyAndWritesAnUnheldOne(): void
    {
        $element = $this->heldElement();
        $this->singleKeyTarget($this->decided(false))->assignData($element, self::IMPORTED);
        static::assertSame(self::PRESET, $this->keyValue($element), 'a held key is left alone');

        $element = $this->element();
        $this->singleKeyTarget($this->decided(false))->assignData($element, self::IMPORTED);
        static::assertSame(self::IMPORTED, $this->keyValue($element), 'a key holding nothing is written');

        foreach (['enabled' => $this->decided(true), 'absent' => []] as $label => $settings) {
            $element = $this->heldElement();
            $this->singleKeyTarget($settings)->assignData($element, self::IMPORTED);
            static::assertSame(self::IMPORTED, $this->keyValue($element), 'held key, ' . $label);

            $element = $this->element();
            $this->singleKeyTarget($settings)->assignData($element, self::IMPORTED);
            static::assertSame(self::IMPORTED, $this->keyValue($element), 'unheld key, ' . $label);
        }
    }

    /**
     * AC2. The decision is per key of one entry, so a key that is skipped does not take the keys beside
     * it with it - and the element still saves.
     */
    public function testOneMixedBatchEntrySkipsOnlyTheKeysThatAlreadyHoldAValue(): void
    {
        $element = $this->element();
        $this->preset($element, self::KEY_INPUT, self::PRESET);

        $this->batchTarget($this->decided(false))->assignData($element, [
            $this->token(self::KEY_INPUT) => self::IMPORTED,
            $this->token(self::KEY_OTHER) => self::IMPORTED,
        ]);

        static::assertSame(self::PRESET, $this->keyValue($element, self::KEY_INPUT), 'the held key');
        static::assertSame(self::IMPORTED, $this->keyValue($element, self::KEY_OTHER), 'the key beside it');

        $element->save();
        $reloaded = $this->reload($element);

        static::assertSame(self::PRESET, $this->keyValue($reloaded, self::KEY_INPUT), 'the held key, saved');
        static::assertSame(self::IMPORTED, $this->keyValue($reloaded, self::KEY_OTHER), 'the other key, saved');
    }

    /**
     * AC3. One source value, one key, identical write settings on both entries - including the source
     * option's marker - and the same decision out of both targets.
     */
    public function testBothTargetsAgreeOnTheSameKeyAndSettings(): void
    {
        $settings = $this->decided(false) + [
            self::SOURCE_MARKER => true,
            self::SOURCE_SETTING => true,
        ];

        foreach (['a held key' => true, 'a key holding nothing' => false] as $label => $held) {
            $stored = [];
            foreach (self::TARGETS as $target) {
                $element = $held ? $this->heldElement() : $this->element();
                $this->dataTarget($target, $settings)->assignData($element, $this->sourceValue($target));
                $stored[$target] = $this->keyValue($element);
            }

            static::assertSame($stored[self::TARGET_SINGLE], $stored[self::TARGET_BATCH], $label);
            static::assertSame($held ? self::PRESET : self::IMPORTED, $stored[self::TARGET_SINGLE], $label);
        }
    }

    /**
     * AC4. Held is asked of the key's own field definition, so a stored quantity counts as a value and a
     * quantity holding neither amount nor unit counts as none - exactly as a string and `''` do.
     *
     * Over both classes, because one getter answers the question for both: the same stored value must be
     * judged the same whether or not the object's class allows inheritance.
     */
    public function testAnObjectValuedKeyIsJudgedHeldAsAScalarOneIs(): void
    {
        $quantity = new QuantityValue(5.0, null);
        $imported = new QuantityValue(7.0, null);

        $cases = [
            'input holding a string' => [self::KEY_INPUT, self::PRESET, self::IMPORTED, true],
            'input holding nothing' => [self::KEY_INPUT, '', self::IMPORTED, false],
            'quantityValue holding a quantity' => [self::KEY_QUANTITY, $quantity, $imported, true],
            'quantityValue holding nothing' => [self::KEY_QUANTITY, new QuantityValue(null, null), $imported, false],
        ];

        foreach ([self::CLASS_NAME, self::CLASS_NAME_INHERIT] as $className) {
            foreach ($cases as $label => [$keyName, $stored, $value, $isHeld]) {
                $element = $this->element($className);
                $this->preset($element, $keyName, $stored);
                $this->singleKeyTarget($this->decided(false), $keyName)->assignData($element, $value);

                static::assertSame(
                    $isHeld ? $stored : $value,
                    $this->keyValue($element, $keyName),
                    $label . ' on ' . $className
                );
            }
        }
    }

    /**
     * AC5. An entry that stores no value for the setting imports as it did before the setting existed.
     */
    public function testAnEntryStoringNoTargetSettingImportsAsBefore(): void
    {
        foreach (self::TARGETS as $target) {
            $element = $this->heldElement();
            $this->dataTarget($target, [])->assignData($element, $this->sourceValue($target));

            static::assertSame(self::IMPORTED, $this->keyValue($element), $target);
        }
    }

    /**
     * AC5, the other shape an existing entry comes in: a stored `writeIfTargetIsNotEmpty` that no
     * control of these two targets ever wrote. Every mapping item is created carrying one
     * (`mapping-factory.ts`), `Direct`'s own switch writes `false` into it, and a change of the target
     * type to either classification store target carries that `false` across - so honouring the stored
     * value alone would make such an entry stop writing held keys on upgrade. The marker is what
     * decides, and with it the same entry skips.
     */
    public function testAStoredSettingWithoutItsMarkerImportsAsBefore(): void
    {
        foreach (self::TARGETS as $target) {
            $element = $this->heldElement();
            $this->dataTarget($target, [self::SETTING => false])
                ->assignData($element, $this->sourceValue($target));

            static::assertSame(self::IMPORTED, $this->keyValue($element), $target . ', not decided');

            $element = $this->heldElement();
            $this->dataTarget($target, $this->decided(false))
                ->assignData($element, $this->sourceValue($target));

            static::assertSame(self::PRESET, $this->keyValue($element), $target . ', decided');
        }
    }

    /**
     * AC12. The read-back addresses the entry's own language: neither the default bucket nor another
     * language - not even the fallback language of the one the entry names - makes the key count as held.
     */
    public function testAValueInAnotherLanguageDoesNotMakeALocalizedKeyHeld(): void
    {
        $field = ClassificationStoreFixture::FIELD_LOCALIZED;

        $element = $this->element();
        $this->preset($element, self::KEY_INPUT, self::PRESET, $field);
        $this->singleKeyTarget($this->decided(false), self::KEY_INPUT, $field, $this->language)
            ->assignData($element, self::IMPORTED);

        static::assertSame(
            self::IMPORTED,
            $this->keyValue($element, self::KEY_INPUT, $field, $this->language),
            'the default bucket does not hold the language the entry names'
        );
        static::assertSame(
            self::PRESET,
            $this->keyValue($element, self::KEY_INPUT, $field),
            'and the default bucket is left as it was'
        );

        if ($this->otherLanguage === null) {
            return;
        }

        $element = $this->element();
        $this->preset($element, self::KEY_INPUT, self::PRESET, $field, $this->language);
        $this->singleKeyTarget($this->decided(false), self::KEY_INPUT, $field, $this->otherLanguage)
            ->assignData($element, self::IMPORTED);

        static::assertSame(
            self::IMPORTED,
            $this->keyValue($element, self::KEY_INPUT, $field, $this->otherLanguage),
            'another language does not hold this one, whatever the fallback chain says'
        );
        static::assertSame(
            self::PRESET,
            $this->keyValue($element, self::KEY_INPUT, $field, $this->language),
            'and the other language is left as it was'
        );
    }

    /**
     * AC12. The other half of the same rule: a key the field does not localize is judged on the default
     * bucket the write addresses, and a value held under a language does not count.
     */
    public function testALanguagesValueDoesNotMakeANonLocalizedKeyHeld(): void
    {
        $element = $this->element();
        $this->preset(
            $element,
            self::KEY_INPUT,
            self::PRESET,
            ClassificationStoreFixture::FIELD_NON_LOCALIZED,
            $this->language
        );

        $this->singleKeyTarget($this->decided(false))->assignData($element, self::IMPORTED);

        static::assertSame(self::IMPORTED, $this->keyValue($element), 'the default bucket is written');
        static::assertSame(
            self::PRESET,
            $this->keyValue($element, self::KEY_INPUT, ClassificationStoreFixture::FIELD_NON_LOCALIZED, $this->language),
            'the language keeps its own value'
        );
    }

    /**
     * AC12. Where the entry names a variant, the value held under that variant decides and the key's
     * other variants do not.
     */
    public function testAValueUnderAnotherVariantDoesNotMakeTheNamedVariantHeld(): void
    {
        $element = $this->element();
        $this->singleKeyTarget([], self::KEY_VARIANT, null, null, '#' . self::VARIANT_METRIC)
            ->assignData($element, self::PRESET);

        $this->singleKeyTarget($this->decided(false), self::KEY_VARIANT, null, null, '#' . self::VARIANT_IMPERIAL)
            ->assignData($element, self::IMPORTED);

        static::assertSame([self::IMPORTED], $this->variantValues(self::VARIANT_IMPERIAL, $element));
        static::assertSame([self::PRESET], $this->variantValues(self::VARIANT_METRIC, $element), 'untouched');
    }

    /**
     * AC12. The empty list `getKeyValues()` answers for a variant nothing was ever written to is "holds
     * nothing" and reaches no emptiness predicate; once that variant holds a value, the same entry skips.
     */
    public function testAVariantHoldingNothingCountsAsHoldingNothing(): void
    {
        $element = $this->element();
        $entry = $this->singleKeyTarget($this->decided(false), self::KEY_VARIANT, null, null, '#' . self::VARIANT_METRIC);

        $entry->assignData($element, self::IMPORTED);
        static::assertSame([self::IMPORTED], $this->variantValues(self::VARIANT_METRIC, $element), 'written');

        $entry->assignData($element, self::PRESET);
        static::assertSame([self::IMPORTED], $this->variantValues(self::VARIANT_METRIC, $element), 'then skipped');
    }

    /**
     * AC12. Where the object's class allows inheritance an inherited value counts as held, as it does for
     * the same question in the ad-hoc dry run and for `Direct`, which reads through the plain getter.
     */
    public function testAnInheritedValueCountsAsHeldWhereTheClassAllowsInheritance(): void
    {
        $parent = $this->element(self::CLASS_NAME_INHERIT);
        $this->singleKeyTarget([])->assignData($parent, self::PRESET);
        $parent->save();

        foreach ([[false, self::PRESET, null], [true, self::IMPORTED, self::IMPORTED]] as [$write, $read, $own]) {
            $child = $this->element(self::CLASS_NAME_INHERIT);
            $child->setParent($parent);

            $this->singleKeyTarget($this->decided($write))->assignData($child, self::IMPORTED);

            // the child's OWN slot, with inheritance suppressed: a skipped write leaves it unset, and
            // reading it through the inheriting getter would answer the parent's value either way
            static::assertSame(
                $own,
                DataObjectService::useInheritedValues(false, fn (): mixed => $this->keyValue($child)),
                'writeIfTargetIsNotEmpty ' . var_export($write, true)
            );
            static::assertSame(
                $read,
                $this->classificationStore($child)->getLocalizedKeyValue($this->groupId, $this->keyIds[self::KEY_INPUT]),
                'what the child reads for the key, writeIfTargetIsNotEmpty ' . var_export($write, true)
            );
        }
    }

    /**
     * AC12. The same of the variant slot the entry names, which states no exception to the inheritance
     * rule: the qualified read walks the ancestors only while the ambient flag is on
     * ({@see ClassificationstoreModel::getQualifiedItems()}) and it is off in an ordinary import, so the
     * decision has to pin it from the class as the unqualified read does.
     */
    public function testAnInheritedVariantValueCountsAsHeldWhereTheClassAllowsInheritance(): void
    {
        $parent = $this->element(self::CLASS_NAME_INHERIT);
        $this->singleKeyTarget([], self::KEY_VARIANT, null, null, '#' . self::VARIANT_METRIC)
            ->assignData($parent, self::PRESET);
        $parent->save();

        foreach ([[false, [self::PRESET], []], [true, [self::IMPORTED], [self::IMPORTED]]] as [$write, $read, $own]) {
            $child = $this->element(self::CLASS_NAME_INHERIT);
            $child->setParent($parent);

            $this->singleKeyTarget($this->decided($write), self::KEY_VARIANT, null, null, '#' . self::VARIANT_METRIC)
                ->assignData($child, self::IMPORTED);

            // the child's OWN variant slot, with inheritance suppressed: a skipped write leaves it empty,
            // and reading it with inheritance on would answer the parent's value either way
            static::assertSame(
                $own,
                DataObjectService::useInheritedValues(
                    false,
                    fn (): array => $this->variantValues(self::VARIANT_METRIC, $child)
                ),
                'the child\'s own variant slot, writeIfTargetIsNotEmpty ' . var_export($write, true)
            );
            static::assertSame(
                $read,
                DataObjectService::useInheritedValues(
                    true,
                    fn (): array => $this->variantValues(self::VARIANT_METRIC, $child)
                ),
                'what the child reads for the variant, writeIfTargetIsNotEmpty ' . var_export($write, true)
            );
        }
    }

    /**
     * The settings of an entry the control has been decided for: the switch's position and the marker
     * that puts it in force. A stored value without the marker is not in force, which
     * {@see self::testAStoredSettingWithoutItsMarkerImportsAsBefore()} covers.
     *
     * @return array<string, mixed>
     */
    private function decided(bool $write): array
    {
        return [self::MARKER => true, self::SETTING => $write];
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function singleKeyTarget(
        array $settings,
        string $keyName = self::KEY_INPUT,
        ?string $field = null,
        ?string $language = null,
        string $variant = ''
    ): Classificationstore {
        $target = new Classificationstore(
            $this->createMock(ApplicationLogger::class),
            (new ClassificationStoreFixture())->localizationResolver()
        );
        $target->setSettings($settings + [
            'fieldName' => $field ?? ClassificationStoreFixture::FIELD_NON_LOCALIZED,
            'keyId' => $this->token($keyName) . $variant,
            'language' => $language,
        ]);

        return $target;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function batchTarget(array $settings): ClassificationstoreBatch
    {
        $target = new ClassificationstoreBatch(
            $this->createMock(ApplicationLogger::class),
            (new ClassificationStoreFixture())->localizationResolver(),
            (new ClassificationStoreFixture())->engineSupport()
        );
        $target->setSettings($settings + ['fieldName' => ClassificationStoreFixture::FIELD_NON_LOCALIZED]);

        return $target;
    }

    /**
     * The target as the shipped factory builds it for a stored mapping entry, rather than by hand.
     *
     * @param array<string, mixed> $settings
     */
    private function dataTarget(string $target, array $settings): DataTargetInterface
    {
        /** @var MappingConfigurationFactory $factory */
        $factory = $this->tester->grabService(MappingConfigurationFactory::class);

        $settings += ['fieldName' => ClassificationStoreFixture::FIELD_NON_LOCALIZED];
        if ($target === self::TARGET_SINGLE) {
            $settings['keyId'] = $this->token(self::KEY_INPUT);
        }

        return $factory->loadMappingConfigurationItem('target-not-empty', [
            'label' => $target,
            'transformationPipeline' => [],
            'dataTarget' => ['type' => $target, 'settings' => $settings],
        ])->getDataTarget();
    }

    /**
     * @return mixed the one source value that target type takes for the key under test
     */
    private function sourceValue(string $target)
    {
        return $target === self::TARGET_BATCH
            ? [$this->token(self::KEY_INPUT) => self::IMPORTED]
            : self::IMPORTED;
    }

    private function token(string $keyName): string
    {
        return $this->groupId . '-' . $this->keyIds[$keyName];
    }

    /**
     * Unsaved, so that a test which saves spends exactly one save on the element:
     * {@see ClassificationStoreFixture::newObject()} states why a second one cannot be reached in CI.
     */
    private function element(string $className = self::CLASS_NAME): Concrete
    {
        return (new ClassificationStoreFixture())->newObject($className, uniqid('cs-target-', false));
    }

    private function heldElement(): Concrete
    {
        $element = $this->element();
        $this->preset($element, self::KEY_INPUT, self::PRESET);

        return $element;
    }

    /**
     * @param mixed $value
     */
    private function preset(
        Concrete $element,
        string $keyName,
        $value,
        ?string $field = null,
        ?string $language = null
    ): void {
        $this->classificationStore($element, $field)
            ->setLocalizedKeyValue($this->groupId, $this->keyIds[$keyName], $value, $language);
    }

    private function reload(Concrete $element): Concrete
    {
        $reloaded = Concrete::getById((int)$element->getId(), ['force' => true]);
        static::assertInstanceOf(Concrete::class, $reloaded);

        return $reloaded;
    }

    private function classificationStore(Concrete $element, ?string $field = null): ClassificationstoreModel
    {
        $getter = 'get' . ucfirst($field ?? ClassificationStoreFixture::FIELD_NON_LOCALIZED);
        $store = $element->$getter();
        static::assertInstanceOf(ClassificationstoreModel::class, $store);

        return $store;
    }

    /**
     * The value as the data target assigned it, read off the store's own item map rather than through
     * `getLocalizedKeyValue()`, for the reason
     * {@see ClassificationStoreEmptyValueTest::keyValue()} states: that accessor runs the key's own
     * `isEmpty()` over the value, which an `input` key cannot be handed every stored shape of.
     *
     * @return mixed
     */
    private function keyValue(
        Concrete $element,
        string $keyName = self::KEY_INPUT,
        ?string $field = null,
        ?string $language = null
    ) {
        $items = $this->classificationStore($element, $field)->getItems();

        return $items[$this->groupId][$this->keyIds[$keyName]][$language ?? self::DEFAULT_LANGUAGE] ?? null;
    }

    /**
     * @return array<int, mixed>
     */
    private function variantValues(string $variant, Concrete $element): array
    {
        return $this->classificationStore($element)
            ->getKeyValues($this->groupId, $this->keyIds[self::KEY_VARIANT], null, $variant);
    }
}

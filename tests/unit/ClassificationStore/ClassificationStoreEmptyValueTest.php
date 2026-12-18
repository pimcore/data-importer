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
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidInputException;
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\Classificationstore;
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\ClassificationstoreBatch;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ClassificationStoreFixture;
use Pimcore\Model\DataObject\Classificationstore as ClassificationstoreModel;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ExternalImage;
use Pimcore\Model\DataObject\Data\Geobounds;
use Pimcore\Model\DataObject\Data\GeoCoordinates;
use Pimcore\Model\DataObject\Data\Hotspotimage;
use Pimcore\Model\DataObject\Data\ImageGallery;
use Pimcore\Model\DataObject\Data\InputQuantityValue;
use Pimcore\Model\DataObject\Data\NumericRange;
use Pimcore\Model\DataObject\Data\QuantityValue;
use Pimcore\Model\DataObject\Data\QuantityValueRange;
use Pimcore\Model\DataObject\Data\RgbaColor;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * `writeIfSourceIsEmpty` on both classification store data targets: in force behind the opt-in
 * marker, today's behaviour without it, and a configuration carrying no `language` at all - plus
 * the key references each target refuses, which the filter does not get to swallow.
 */
class ClassificationStoreEmptyValueTest extends Unit
{
    private const STORE = 'diEmptyStore';

    private const GROUP = 'diEmptyGroup';

    private const KEY = 'diEmptyInput';

    private const CLASS_NAME = 'DiCsEmptyClass';

    private const MARKER = 'writeIfSourceIsEmptyConfigured';

    private const PRESET = 'preset';

    private const IMPORTED = 'imported';

    private const SINGLE_TARGET = 'single key target';

    private const BATCH_TARGET = 'batch target';

    /**
     * The seven values the shared empty test treats as empty. `0` among them is the known wart,
     * accepted as the migration-safe choice.
     *
     * @var array<string, mixed>
     */
    private const EMPTY_VALUES = [
        'null' => null,
        'false' => false,
        'int zero' => 0,
        'float zero' => 0.0,
        'string zero' => '0',
        'empty string' => '',
        'empty array' => [],
    ];

    private int $groupId;

    private int $keyId;

    protected function _before(): void
    {
        $fixture = new ClassificationStoreFixture();
        $store = $fixture->store(self::STORE);
        $group = $fixture->group($store->getId(), self::GROUP);
        $key = $fixture->key($store->getId(), self::KEY, 'input');
        $fixture->relate($group->getId(), $key->getId());
        $fixture->classDefinition(self::CLASS_NAME, $store->getId());

        $this->groupId = $group->getId();
        $this->keyId = $key->getId();
    }

    protected function _after(): void
    {
        TestHelper::cleanUp();
    }

    public function testMarkedEntryDoesNotWriteAnEmptyValueWhenTheSettingIsOff(): void
    {
        foreach (self::EMPTY_VALUES as $label => $value) {
            $single = $this->singleKeyTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
            $element = $this->objectWithPresetValue();
            $single->assignData($element, $value);
            static::assertSame(self::PRESET, $this->keyValue($element), self::SINGLE_TARGET . ', ' . $label);

            $batch = $this->batchTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
            $element = $this->objectWithPresetValue();
            $batch->assignData($element, [$this->batchKey() => $value]);
            static::assertSame(self::PRESET, $this->keyValue($element), self::BATCH_TARGET . ', ' . $label);
        }
    }

    public function testMarkedEntryWritesAnEmptyValueWhenTheSettingIsOn(): void
    {
        foreach (self::EMPTY_VALUES as $label => $value) {
            $single = $this->singleKeyTarget([self::MARKER => true]);
            $element = $this->objectWithPresetValue();
            $single->assignData($element, $value);
            static::assertNotSame(self::PRESET, $this->keyValue($element), self::SINGLE_TARGET . ', ' . $label);

            $batch = $this->batchTarget([self::MARKER => true]);
            $element = $this->objectWithPresetValue();
            $batch->assignData($element, [$this->batchKey() => $value]);
            static::assertNotSame(self::PRESET, $this->keyValue($element), self::BATCH_TARGET . ', ' . $label);
        }
    }

    /**
     * A value object whose contents are absent is as empty as the blank cell it was built from.
     * Every clause of the shared empty test was a strict identity against a scalar, so every
     * object answered "not empty" and a blank cell overwrote stored data.
     */
    public function testMarkedEntryDoesNotWriteAnObjectHoldingNothingWhenTheSettingIsOff(): void
    {
        foreach ($this->objectsHoldingNothing() as $label => $make) {
            $single = $this->singleKeyTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
            $element = $this->objectWithPresetValue();
            $single->assignData($element, $make());
            static::assertSame(self::PRESET, $this->keyValue($element), self::SINGLE_TARGET . ', ' . $label);

            $batch = $this->batchTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
            $element = $this->objectWithPresetValue();
            $batch->assignData($element, [$this->batchKey() => $make()]);
            static::assertSame(self::PRESET, $this->keyValue($element), self::BATCH_TARGET . ', ' . $label);
        }
    }

    /**
     * The other side of that test, and the reason it is decided per model class rather than
     * through the key's own `isEmpty()`: an object that holds something is still written, a
     * measured `0` and an opaque black among them.
     */
    public function testMarkedEntryWritesAnObjectHoldingSomethingWhenTheSettingIsOff(): void
    {
        foreach ($this->objectsHoldingSomething() as $label => $make) {
            $single = $this->singleKeyTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
            $element = $this->objectWithPresetValue();
            $single->assignData($element, $make());
            static::assertNotSame(self::PRESET, $this->keyValue($element), self::SINGLE_TARGET . ', ' . $label);

            $batch = $this->batchTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
            $element = $this->objectWithPresetValue();
            $batch->assignData($element, [$this->batchKey() => $make()]);
            static::assertNotSame(self::PRESET, $this->keyValue($element), self::BATCH_TARGET . ', ' . $label);
        }
    }

    /**
     * Both targets ask the same question of an array: it holds nothing when every member holds
     * nothing, which is the rule the batch target's own filter has always applied to the members
     * of an entry. The shared test called an array empty only when it was literally `[]`, so a
     * `['', '']` - the pair shape a two-column mapping produces - overwrote stored data.
     */
    public function testBothTargetsReadAnArrayOfEmptyMembersAsEmpty(): void
    {
        $single = $this->singleKeyTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
        $element = $this->objectWithPresetValue();
        $single->assignData($element, ['', '']);
        static::assertSame(self::PRESET, $this->keyValue($element), self::SINGLE_TARGET);

        $batch = $this->batchTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
        $element = $this->objectWithPresetValue();
        $batch->assignData($element, [$this->batchKey() => ['', '']]);
        static::assertSame(self::PRESET, $this->keyValue($element), self::BATCH_TARGET);
    }

    /**
     * One member that holds something makes the array a value, in both targets. Without this the
     * test above would be satisfied by calling every array empty.
     */
    public function testBothTargetsWriteAnArrayWithOneMemberThatHoldsSomething(): void
    {
        $single = $this->singleKeyTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
        $element = $this->objectWithPresetValue();
        $single->assignData($element, ['a', '']);
        static::assertSame(['a', ''], $this->keyValue($element), self::SINGLE_TARGET);

        $batch = $this->batchTarget([self::MARKER => true, 'writeIfSourceIsEmpty' => false]);
        $element = $this->objectWithPresetValue();
        $batch->assignData($element, [$this->batchKey() => ['a', '']]);
        static::assertSame(['a', ''], $this->keyValue($element), self::BATCH_TARGET);
    }

    public function testMarkedEntryWritesANonEmptyValueWhateverTheSettingSays(): void
    {
        foreach ([true, false] as $writeIfSourceIsEmpty) {
            $single = $this->singleKeyTarget([
                self::MARKER => true,
                'writeIfSourceIsEmpty' => $writeIfSourceIsEmpty,
            ]);
            $element = $this->objectWithPresetValue();
            $single->assignData($element, self::IMPORTED);
            static::assertSame(self::IMPORTED, $this->keyValue($element));

            $batch = $this->batchTarget([
                self::MARKER => true,
                'writeIfSourceIsEmpty' => $writeIfSourceIsEmpty,
            ]);
            $element = $this->objectWithPresetValue();
            $batch->assignData($element, [$this->batchKey() => self::IMPORTED]);
            static::assertSame(self::IMPORTED, $this->keyValue($element));
        }
    }

    public function testUnmarkedBatchEntryDropsEveryEmptyValueWhateverTheStoredSettingSays(): void
    {
        foreach ([true, false] as $writeIfSourceIsEmpty) {
            foreach (self::EMPTY_VALUES as $label => $value) {
                $batch = $this->batchTarget(['writeIfSourceIsEmpty' => $writeIfSourceIsEmpty]);
                $element = $this->objectWithPresetValue();
                $batch->assignData($element, [$this->batchKey() => $value]);

                static::assertSame(
                    self::PRESET,
                    $this->keyValue($element),
                    sprintf('stored writeIfSourceIsEmpty %s, %s', var_export($writeIfSourceIsEmpty, true), $label)
                );
            }
        }
    }

    public function testUnmarkedBatchEntryDoesNotActivateTheGroupForAnAllEmptyEntry(): void
    {
        foreach ([true, false] as $writeIfSourceIsEmpty) {
            $batch = $this->batchTarget(['writeIfSourceIsEmpty' => $writeIfSourceIsEmpty]);
            $element = $this->object();
            $batch->assignData($element, [$this->batchKey() => '']);

            static::assertArrayNotHasKey(
                $this->groupId,
                $this->classificationStore($element)->getActiveGroups(),
                'stored writeIfSourceIsEmpty ' . var_export($writeIfSourceIsEmpty, true)
            );
        }
    }

    public function testUnmarkedSingleKeyEntryWritesEveryValueWhateverTheStoredSettingSays(): void
    {
        foreach ([true, false] as $writeIfSourceIsEmpty) {
            $single = $this->singleKeyTarget(['writeIfSourceIsEmpty' => $writeIfSourceIsEmpty]);
            $element = $this->objectWithPresetValue();
            $single->assignData($element, '');

            static::assertNotSame(
                self::PRESET,
                $this->keyValue($element),
                'stored writeIfSourceIsEmpty ' . var_export($writeIfSourceIsEmpty, true)
            );
        }
    }

    public function testBothTargetsAcceptAConfigurationCarryingNoLanguage(): void
    {
        $single = new Classificationstore(
            $this->createMock(ApplicationLogger::class),
            (new ClassificationStoreFixture())->localizationResolver()
        );
        $single->setSettings([
            'fieldName' => ClassificationStoreFixture::FIELD_NON_LOCALIZED,
            'keyId' => $this->batchKey(),
        ]);
        $element = $this->object();
        $single->assignData($element, self::IMPORTED);
        static::assertSame(self::IMPORTED, $this->keyValue($element));

        $batch = new ClassificationstoreBatch(
            $this->createMock(ApplicationLogger::class),
            (new ClassificationStoreFixture())->localizationResolver(),
            (new ClassificationStoreFixture())->engineSupport()
        );
        $batch->setSettings(['fieldName' => ClassificationStoreFixture::FIELD_NON_LOCALIZED]);
        $element = $this->object();
        $batch->assignData($element, [$this->batchKey() => self::IMPORTED]);
        static::assertSame(self::IMPORTED, $this->keyValue($element));
    }

    /**
     * The empty-value filter removes entries of the row; it does not excuse them. A token that is
     * no key reference is the entry's error whatever value it carries, and the entry fails before
     * the valid token beside it is written.
     */
    public function testAMalformedBatchTokenFailsTheEntryEvenWhenItsOwnValueIsEmpty(): void
    {
        $batch = $this->batchTarget(['writeIfSourceIsEmpty' => false]);
        $element = $this->objectWithPresetValue();

        try {
            $batch->assignData($element, [$this->batchKey() => self::IMPORTED, 'malformed-token' => '']);
            static::fail('the malformed token was not reported');
        } catch (InvalidInputException $exception) {
            static::assertStringContainsString('malformed-token', $exception->getMessage());
        }

        static::assertSame(self::PRESET, $this->keyValue($element), 'nothing is written by a failing entry');
    }

    /**
     * `1-2-3` is not an integer pair. Reading its first two parts would silently address group 1
     * key 2, and this target resolves the reference at configuration time, where nothing else
     * re-checks it.
     */
    public function testTheSingleKeyTargetRefusesAReferenceThatIsNotTwoHalves(): void
    {
        $single = new Classificationstore(
            $this->createMock(ApplicationLogger::class),
            (new ClassificationStoreFixture())->localizationResolver()
        );

        $this->expectException(InvalidConfigurationException::class);
        $single->setSettings([
            'fieldName' => ClassificationStoreFixture::FIELD_NON_LOCALIZED,
            'keyId' => '1-2-3',
        ]);
    }

    /**
     * Value objects whose contents are absent, each the shape an operator builds for a key of that
     * type. Built per case rather than held in a constant, so that one target cannot hand the next
     * an object it has bound to an owner.
     *
     * @return array<string, callable(): object>
     */
    private function objectsHoldingNothing(): array
    {
        return [
            'quantity value with no quantity' => static fn (): QuantityValue => new QuantityValue(null, null),
            'input quantity value with no value' => static fn (): InputQuantityValue
                => new InputQuantityValue(null, null),
            'input quantity value with a blank value' => static fn (): InputQuantityValue
                => new InputQuantityValue('', null),
            'quantity value range with neither bound' => static fn (): QuantityValueRange
                => new QuantityValueRange(null, null, null),
            'image gallery with no items' => static fn (): ImageGallery => new ImageGallery([]),
            'hotspot image with no image' => static fn (): Hotspotimage => new Hotspotimage(),
            'external image with no url' => static fn (): ExternalImage => new ExternalImage(''),
            'geo coordinates with neither coordinate' => static fn (): GeoCoordinates => new GeoCoordinates(),
            'geobounds whose corners carry no coordinates' => static fn (): Geobounds => new Geobounds(
                new GeoCoordinates(),
                new GeoCoordinates()
            ),
            'numeric range with neither bound' => static fn (): NumericRange => new NumericRange(null, null),
        ];
    }

    /**
     * The controls: value objects that hold something and are written.
     *
     * `0` is among them twice, which is the one place this test departs from the scalar set above:
     * a quantity of zero and a coordinate of zero are measurements. The opaque black is the scope
     * limit of the object test - core reads a colour built from nothing as `0, 0, 0, 255`, which is
     * exactly what importing `#000000` produces, so nothing after the operator can tell a blank
     * cell from a black one and the colour is written.
     *
     * @return array<string, callable(): object>
     */
    private function objectsHoldingSomething(): array
    {
        return [
            'quantity value of a measured zero' => static fn (): QuantityValue => new QuantityValue(0.0, null),
            'quantity value of 12.5' => static fn (): QuantityValue => new QuantityValue(12.5, null),
            'input quantity value of a non-numeric reading' => static fn (): InputQuantityValue
                => new InputQuantityValue('seven-ish', null),
            'quantity value range with a zero lower bound' => static fn (): QuantityValueRange
                => new QuantityValueRange(0, null, null),
            'external image with a url' => static fn (): ExternalImage
                => new ExternalImage('https://example.com/image.png'),
            'geo coordinates at zero' => static fn (): GeoCoordinates => new GeoCoordinates(0.0, 0.0),
            'numeric range with a zero lower bound' => static fn (): NumericRange => new NumericRange(0.0, null),
            'colour built from nothing, which is opaque black' => static fn (): RgbaColor => new RgbaColor(),
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function singleKeyTarget(array $settings): Classificationstore
    {
        $target = new Classificationstore(
            $this->createMock(ApplicationLogger::class),
            (new ClassificationStoreFixture())->localizationResolver()
        );
        $target->setSettings($settings + [
            'fieldName' => ClassificationStoreFixture::FIELD_NON_LOCALIZED,
            'keyId' => $this->batchKey(),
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

    private function batchKey(): string
    {
        return $this->groupId . '-' . $this->keyId;
    }

    private function object(): Concrete
    {
        return (new ClassificationStoreFixture())->object(self::CLASS_NAME, uniqid('cs-empty-', false));
    }

    private function objectWithPresetValue(): Concrete
    {
        $element = $this->object();
        $this->classificationStore($element)->setLocalizedKeyValue($this->groupId, $this->keyId, self::PRESET);

        return $element;
    }

    private function classificationStore(Concrete $element): ClassificationstoreModel
    {
        $getter = 'get' . ucfirst(ClassificationStoreFixture::FIELD_NON_LOCALIZED);

        return $element->$getter();
    }

    /**
     * The value as the data target assigned it, read off the store's own item map.
     *
     * Deliberately not through `getLocalizedKeyValue()`: that accessor runs the key's field
     * definition `isEmpty()` over the value before returning it
     * (`models/DataObject/Classificationstore.php:352`), and the `isEmpty()` an `input` key
     * inherits is `strlen((string) $data) < 1`
     * (`models/DataObject/ClassDefinition/Data/Extension/Text.php:30`), which cannot be handed the
     * empty-array member of the shared empty test — it raises "Array to string conversion" inside
     * core. The item map is the flattened shape `getItems()` publishes, and what the target wrote
     * into it is what these assertions are about.
     *
     * @return mixed
     */
    private function keyValue(Concrete $element)
    {
        $items = $this->classificationStore($element)->getItems();

        return $items[$this->groupId][$this->keyId]['default'] ?? null;
    }
}

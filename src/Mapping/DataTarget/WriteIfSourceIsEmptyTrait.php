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

use Pimcore\Model\DataObject\Data\AbstractQuantityValue;
use Pimcore\Model\DataObject\Data\ExternalImage;
use Pimcore\Model\DataObject\Data\Geobounds;
use Pimcore\Model\DataObject\Data\GeoCoordinates;
use Pimcore\Model\DataObject\Data\Hotspotimage;
use Pimcore\Model\DataObject\Data\ImageGallery;
use Pimcore\Model\DataObject\Data\NumericRange;

/**
 * The `writeIfSourceIsEmpty` setting of the classification store data targets.
 *
 * The setting is only in force on a mapping entry that carries the opt-in marker. Without it the
 * stored value is ignored and the target keeps the behaviour it had before the setting reached it,
 * so an entry authored before this version does not change what it imports.
 *
 * @internal
 */
trait WriteIfSourceIsEmptyTrait
{
    private const SETTING_MARKER = 'writeIfSourceIsEmptyConfigured';

    private const SETTING_WRITE_IF_SOURCE_IS_EMPTY = 'writeIfSourceIsEmpty';

    private bool $writeIfSourceIsEmpty = true;

    /**
     * @param array $settings
     * @param bool $legacyDefault what an entry without the marker does, which is what this target
     *                            did before the setting reached it
     *
     * @return void
     */
    private function setWriteIfSourceIsEmptySettings(array $settings, bool $legacyDefault): void
    {
        if (!($settings[self::SETTING_MARKER] ?? false)) {
            $this->writeIfSourceIsEmpty = $legacyDefault;

            return;
        }

        $this->writeIfSourceIsEmpty = (bool) ($settings[self::SETTING_WRITE_IF_SOURCE_IS_EMPTY] ?? true);
    }

    /**
     * The empty test both classification store targets share: PHP falsiness, which is the set the
     * batch target's own `array_filter()` has always dropped. `0` counting as empty is a known
     * wart, kept because it is the migration-safe choice.
     *
     * An ARRAY holds nothing when every member holds nothing, which is the rule the batch target's
     * {@see self::filterEmptySourceValues()} has always applied to the members of an entry: without
     * it the two ends of this trait answered the same question by different rules, and a value
     * arriving as `['', '']` - the pair shape a two-column mapping produces - was no more empty
     * than a filled one.
     *
     * An OBJECT holds nothing when the value it wraps is absent, {@see self::isEmptyObjectValue()}.
     * Every clause of the scalar test below is a strict identity against a scalar, so without that
     * branch no object was ever empty, whatever it held, and a blank source cell overwrote a
     * stored object value.
     *
     * @param mixed $value
     *
     * @return bool
     */
    private function isEmptySourceValue($value): bool
    {
        if (is_object($value)) {
            return $this->isEmptyObjectValue($value);
        }

        if (is_array($value)) {
            return $this->filterEmptySourceValues($value) === [];
        }

        return $value === null
            || $value === false
            || $value === 0
            || $value === 0.0
            || $value === ''
            || $value === '0';
    }

    /**
     * Whether a value object wraps nothing, asked per model class of the accessor that says what
     * the object holds. An object of a class not named here is not empty, which is what every
     * object was before this test - among them `RgbaColor`, on purpose: core reads the four
     * arguments of a colour built from nothing as `0, 0, 0, 255`
     * (`models/DataObject/Data/RgbaColor.php`, `setR()` to `setA()`), so the object an operator
     * manufactures from a blank cell is the opaque black an import of `#000000` produces, and
     * nothing after the operator can tell the two apart. The same holds for a `quantityValue`,
     * {@see self::isEmptyQuantity()}.
     *
     * Deliberately not the key's own `$fieldDefinition->isEmpty()`: measured over the 60 key types
     * a classification store key can take, that reads 27 of them differently from this test,
     * regresses 8 - it calls a plain URL in an `externalImage` empty, drops a measured `0.0` from a
     * `quantityValue` and silently skips `'abc'` in a `numeric` - and raises
     * `Array to string conversion` on the empty array of this test's own set for the 8 text types
     * (`input`, `textarea`, `wysiwyg`, `email`, `firstname`, `lastname`, `encryptedField`,
     * `multiValue`) that this test handles correctly today.
     */
    private function isEmptyObjectValue(object $value): bool
    {
        return match (true) {
            $value instanceof AbstractQuantityValue => $this->isEmptyQuantity($value->getValue()),
            $value instanceof ImageGallery => $this->filterEmptySourceValues($value->getItems()) === [],
            $value instanceof Hotspotimage => $value->getImage() === null,
            $value instanceof ExternalImage => ($value->getUrl() ?? '') === '',
            $value instanceof GeoCoordinates => $value->getLatitude() === null && $value->getLongitude() === null,
            $value instanceof Geobounds => $this->isEmptySourceValue($value->getNorthEast())
                && $this->isEmptySourceValue($value->getSouthWest()),
            $value instanceof NumericRange => $value->getMinimum() === null && $value->getMaximum() === null,
            default => false,
        };
    }

    /**
     * Whether a quantity value carries no quantity at all. A `QuantityValueRange` answers
     * `[minimum, maximum]` here and carries none when neither bound is given.
     *
     * This is the quantity value operators' own empty test and NOT the one above: a quantity of `0`
     * is a measurement and is written. A blank source cell reaches this target as
     * `QuantityValue(0.0, unit)`, because the operator casts the cell with `floatval()`, and that
     * object cannot be told apart from a measured zero - so calling it empty here would silently
     * drop real zero measurements. The cast is the operator's own defect, reported as
     * https://github.com/pimcore/platform-version/issues/1026, and it is not addressed here.
     *
     * Named `isEmptyQuantity` rather than `isEmptyValue`: `ClassificationstoreBatch` uses this
     * trait beside {@see \Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Factory\QuantityValueUnitSourceTrait},
     * which declares `isEmptyValue()`, and two traits of one class declaring one method name is a
     * fatal collision.
     */
    private function isEmptyQuantity(mixed $quantity): bool
    {
        if (is_array($quantity)) {
            foreach ($quantity as $bound) {
                if (!$this->isEmptyQuantity($bound)) {
                    return false;
                }
            }

            return true;
        }

        return $quantity === null || $quantity === '';
    }

    /**
     * @param array $data
     *
     * @return array
     */
    private function filterEmptySourceValues(array $data): array
    {
        return array_filter($data, fn ($value): bool => !$this->isEmptySourceValue($value));
    }
}

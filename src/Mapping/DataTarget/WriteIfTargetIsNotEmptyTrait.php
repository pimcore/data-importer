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

/**
 * The `writeIfTargetIsNotEmpty` setting of the classification store data targets, with `Direct`'s
 * polarity: the write is skipped only when the setting is `false` and the key already holds a value.
 *
 * The setting is only in force on a mapping entry that carries the opt-in marker, as
 * {@see WriteIfSourceIsEmptyTrait} does for the sibling setting. Without it both targets write
 * whatever the key holds, which is what they did before the setting reached them.
 *
 * The stored value alone cannot stand for that decision: every mapping item is created carrying a
 * `writeIfTargetIsNotEmpty`, `Direct`'s own switch writes `false` into it, and before the setting
 * reached these targets a change of the target type carried that `false` across unchanged. So an entry
 * stored then can hold a `false` that no control of these two targets ever wrote, and honouring it
 * would silently stop such an entry from writing keys that already hold a value. Selecting either
 * target now stores the marker and the effective value together, so the marker guards only those
 * already-stored entries.
 *
 * @internal
 */
trait WriteIfTargetIsNotEmptyTrait
{
    private const SETTING_TARGET_MARKER = 'writeIfTargetIsNotEmptyConfigured';

    private const SETTING_WRITE_IF_TARGET_IS_NOT_EMPTY = 'writeIfTargetIsNotEmpty';

    private bool $writeIfTargetIsNotEmpty = true;

    /**
     * @param array $settings
     *
     * @return void
     */
    private function setWriteIfTargetIsNotEmptySettings(array $settings): void
    {
        if (!($settings[self::SETTING_TARGET_MARKER] ?? false)) {
            // what both targets did before the setting reached them
            $this->writeIfTargetIsNotEmpty = true;

            return;
        }

        $this->writeIfTargetIsNotEmpty = (bool) ($settings[self::SETTING_WRITE_IF_TARGET_IS_NOT_EMPTY] ?? true);
    }
}

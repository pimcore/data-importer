/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { type DataTargetConfig } from '../../../types'

type DataTargetSettings = DataTargetConfig['settings']

/**
 * Marker telling the backend that `writeIfSourceIsEmpty` has been decided for this mapping entry
 * and is therefore in force. Without it both classification store targets keep the behaviour they
 * had before the setting reached them, so an entry authored before this version does not change
 * what it imports.
 */
export const WRITE_IF_SOURCE_IS_EMPTY_CONFIGURED = 'writeIfSourceIsEmptyConfigured'

/** What a classification store target without the marker does with an empty source value. */
export const LEGACY_WRITE_IF_SOURCE_IS_EMPTY = {
  classificationstore: true,
  classificationstoreBatch: false
} as const

export type ClassificationStoreTargetId = keyof typeof LEGACY_WRITE_IF_SOURCE_IS_EMPTY

/**
 * What the target actually does today, which is what the control has to show: while the marker is
 * absent the stored value is not in force, so showing it would state the opposite of the truth on
 * a batch entry that is in fact dropping empty values.
 */
export const resolveWriteIfSourceIsEmpty = (
  settings: DataTargetSettings,
  target: ClassificationStoreTargetId
): boolean => {
  if (settings?.[WRITE_IF_SOURCE_IS_EMPTY_CONFIGURED] !== true) {
    return LEGACY_WRITE_IF_SOURCE_IS_EMPTY[target]
  }

  return settings?.writeIfSourceIsEmpty ?? true
}

/**
 * The settings a change of the control writes: the new value plus the marker, so that changing it
 * takes effect on an entry authored before this version.
 */
export const withWriteIfSourceIsEmpty = (
  settings: DataTargetSettings,
  writeIfSourceIsEmpty: boolean
): DataTargetSettings => ({
  ...settings,
  [WRITE_IF_SOURCE_IS_EMPTY_CONFIGURED]: true,
  writeIfSourceIsEmpty
})

/**
 * Marker telling the backend that `writeIfTargetIsNotEmpty` has been decided for this mapping entry
 * and is therefore in force on these two targets. Without it they write whatever the key holds, as
 * they did before the setting reached them.
 *
 * The stored value alone cannot stand for that decision: every mapping item is created carrying a
 * `writeIfTargetIsNotEmpty` (`mapping-factory.ts`), `Direct`'s own switch writes `false` into it, and
 * before this version a change of the target type to either classification store target carried that
 * `false` across - so an entry stored then can hold a `false` no control of these two targets ever
 * wrote. From this version `defaultWriteSettings()` below normalises it, so the marker protects only
 * the entries already stored.
 */
export const WRITE_IF_TARGET_IS_NOT_EMPTY_CONFIGURED = 'writeIfTargetIsNotEmptyConfigured'

/**
 * What the `Write If Target Is Not Empty` control shows: what the target actually does, which while
 * the marker is absent is to write a held key whatever the stored value says.
 */
export const resolveWriteIfTargetIsNotEmpty = (settings: DataTargetSettings): boolean => {
  if (settings?.[WRITE_IF_TARGET_IS_NOT_EMPTY_CONFIGURED] !== true) {
    return true
  }

  return settings?.writeIfTargetIsNotEmpty ?? true
}

/**
 * The settings a change of that control writes: that one key and its own marker, so that changing it
 * takes effect on an entry authored before this version. In particular neither `writeIfSourceIsEmpty`
 * nor its marker, which would put the entry under the other option with no control touched to say so.
 */
export const withWriteIfTargetIsNotEmpty = (
  settings: DataTargetSettings,
  writeIfTargetIsNotEmpty: boolean
): DataTargetSettings => ({
  ...settings,
  [WRITE_IF_TARGET_IS_NOT_EMPTY_CONFIGURED]: true,
  writeIfTargetIsNotEmpty
})

/**
 * The marker and the effective value a target-type change stores for both options, so that selecting
 * either classification store target puts the entry under both controls at the value the panel shows.
 * A `false` carried across from another target is therefore normalised to what the import does rather
 * than kept as a stale, inert value, and no entry authored from here on can store one.
 */
export const defaultWriteSettings = (
  settings: DataTargetSettings,
  target: ClassificationStoreTargetId
): DataTargetSettings => withWriteIfTargetIsNotEmpty(
  withWriteIfSourceIsEmpty(settings, resolveWriteIfSourceIsEmpty(settings, target)),
  resolveWriteIfTargetIsNotEmpty(settings)
)

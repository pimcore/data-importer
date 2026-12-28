/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import type React from 'react'
import { injectable } from '@pimcore/studio-ui-bundle/app'
import { DynamicTypeAbstract } from '@pimcore/studio-ui-bundle/modules/element'
import { type DataTargetConfig } from '../../../types'
import { type TFunction } from 'i18next'

export interface DynamicTypeDataTargetRenderProps {
  classId?: string
  classFieldOptions: Array<{ value: string, label: string }>
  isLocalized: boolean
  transformationResultType?: string
  settings: DataTargetConfig['settings']
  onChange: (settings: DataTargetConfig['settings']) => void
}

@injectable()
export abstract class DynamicTypeDataTargetAbstract extends DynamicTypeAbstract {
  /** Unique identifier, e.g. 'direct', or 'classificationstore' */
  abstract readonly id: string

  /** Human-readable label shown in the UI */
  abstract readonly label: string

  /** Specifies whether given type is supported by data target */
  abstract supportsType (type?: string): boolean

  /** Translated message displayed when target is used on an unsupported type */
  getTypeErrorMessage (t: TFunction): string | undefined {
    return undefined
  }

  /** Default settings to apply when selecting target */
  getDefaultSettings (currentSettings: DataTargetConfig['settings']): DataTargetConfig['settings'] {
    return currentSettings
  }

  /**
   * Destination shown in the mapping list for targets that do not write to a class field.
   * A string replaces the class field select; an empty string marks the destination as missing, to be
   * set in the target's own settings. Called on every render of every mapping, so keep it cheap.
   */
  getDestinationLabel (settings: DataTargetConfig['settings']): string | undefined {
    return undefined
  }

  /**
   * Whether settings.fieldName holds a class field compatible with the transformation result type.
   * Return false when the target keeps something else there, so the mapping modal does not reset it.
   */
  usesClassFieldName (): boolean {
    return true
  }

  /** Render the settings form for this data target type */
  abstract renderSettings (props: DynamicTypeDataTargetRenderProps): React.ReactNode
}

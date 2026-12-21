/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

/**
 * All transformer types that have no configurable settings.
 * They are grouped here to avoid creating one tiny file per type.
 */

import React from 'react'
import { injectable } from '@pimcore/studio-ui-bundle/app'
import { Text } from '@pimcore/studio-ui-bundle/components'
import { DynamicTypeTransformerAbstract, type TransformerGroup } from './dynamic-type-transformer-abstract'
import { useTransformerTypeStyles } from './transformer-type.styles'

const NoSettingsContent = (): React.JSX.Element => {
  const { styles } = useTransformerTypeStyles()
  return (
    <Text
      className={ styles.noSettings }
      type="secondary"
    >No additional settings</Text>
  )
}

function makeNoSettings (id: string, label: string, group: TransformerGroup): new () => DynamicTypeTransformerAbstract {
  @injectable()
  class NoSettingsType extends DynamicTypeTransformerAbstract {
    readonly id = id
    readonly label = label
    readonly group = group

    renderSettings (): React.JSX.Element | null {
      return <NoSettingsContent />
    }
  }
  return NoSettingsType
}

// dataManipulation
export const DynamicTypeTransformerFlattenArray = makeNoSettings('flattenArray', 'data-importer.mapping.advanced-modal.transformer.type.flattenArray', 'dataManipulation')
export const DynamicTypeTransformerReduceArrayKeyValuePairs = makeNoSettings('reduceArrayKeyValuePairs', 'data-importer.mapping.advanced-modal.transformer.type.reduceArrayKeyValuePairs', 'dataManipulation')
export const DynamicTypeTransformerHtmlDecode = makeNoSettings('htmlDecode', 'data-importer.mapping.advanced-modal.transformer.type.htmlDecode', 'dataManipulation')

// dataTypes
export const DynamicTypeTransformerBoolean = makeNoSettings('boolean', 'data-importer.mapping.advanced-modal.transformer.type.boolean', 'dataTypes')
export const DynamicTypeTransformerAsArray = makeNoSettings('asArray', 'data-importer.mapping.advanced-modal.transformer.type.asArray', 'dataTypes')
export const DynamicTypeTransformerAsColor = makeNoSettings('asColor', 'data-importer.mapping.advanced-modal.transformer.type.asColor', 'dataTypes')
export const DynamicTypeTransformerAsCountries = makeNoSettings('asCountries', 'data-importer.mapping.advanced-modal.transformer.type.asCountries', 'dataTypes')
export const DynamicTypeTransformerGallery = makeNoSettings('gallery', 'data-importer.mapping.advanced-modal.transformer.type.gallery', 'dataTypes')
export const DynamicTypeTransformerImageAdvanced = makeNoSettings('imageAdvanced', 'data-importer.mapping.advanced-modal.transformer.type.imageAdvanced', 'dataTypes')
export const DynamicTypeTransformerAsGeobounds = makeNoSettings('asGeobounds', 'data-importer.mapping.advanced-modal.transformer.type.asGeobounds', 'dataTypes')
export const DynamicTypeTransformerAsGeopoint = makeNoSettings('asGeopoint', 'data-importer.mapping.advanced-modal.transformer.type.asGeopoint', 'dataTypes')
export const DynamicTypeTransformerAsGeopolygon = makeNoSettings('asGeopolygon', 'data-importer.mapping.advanced-modal.transformer.type.asGeopolygon', 'dataTypes')
export const DynamicTypeTransformerAsGeopolyline = makeNoSettings('asGeopolyline', 'data-importer.mapping.advanced-modal.transformer.type.asGeopolyline', 'dataTypes')
export const DynamicTypeTransformerAsNumericRange = makeNoSettings('asNumericRange', 'data-importer.mapping.advanced-modal.transformer.type.asNumericRange', 'dataTypes')
export const DynamicTypeTransformerAsExternalImage = makeNoSettings('asExternalImage', 'data-importer.mapping.advanced-modal.transformer.type.asExternalImage', 'dataTypes')

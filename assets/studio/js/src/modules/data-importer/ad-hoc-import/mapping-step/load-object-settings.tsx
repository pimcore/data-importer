/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React, { useEffect } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Flex, Form, Segmented, Select } from '@pimcore/studio-ui-bundle/components'
import { useBundleDataImporterAdHocImportLoadByFieldOptionsQuery } from '../../data-importer-api-slice-enhanced'
import { type TransformationStep } from './mapping-state'

const PREFIX = 'data-importer.ad-hoc-import.transformations.load'
const SELECT_WIDTH = 200
const BY_FIELD = 'attribute'
const STRATEGIES = ['id', 'path', BY_FIELD]
// the object's key, which no field of the class holds
const KEY_FIELD = 'key'

// the class and field the column goes into
export interface LoadTarget {
  classId: string
  field: string
}

// a load by a field finds nothing until its field is chosen; the server refuses to import such a step
export const loadFieldMissing = ({ type, settings }: TransformationStep): boolean =>
  type === 'loadDataObject' && settings.loadStrategy === BY_FIELD && (settings.attributeName ?? '') === ''

export interface LoadObjectSettingsProps {
  settings: Record<string, string>
  // tells the fields of one step from those of another
  id: string
  target?: LoadTarget
  onChange: (settings: Record<string, string>) => void
}

export const LoadObjectSettings = ({ settings, id, target, onChange }: LoadObjectSettingsProps): React.JSX.Element => {
  const { t } = useTranslation()
  const { data } = useBundleDataImporterAdHocImportLoadByFieldOptionsQuery(
    target ?? { classId: '', field: '' },
    { skip: target === undefined }
  )
  const classes = data?.classes ?? []
  const languages = data?.languages ?? []
  const byField = settings.loadStrategy === BY_FIELD
  const classId = settings.attributeDataObjectClassId ?? ''
  const fields = classes.find(({ id: candidate }) => candidate === classId)?.fields ?? []
  const field = fields.find(({ key }) => key === settings.attributeName)
  // a field that takes objects of no class the user may see finds none by a field
  const noClasses = target === undefined || (data !== undefined && classes.length === 0)

  // the first class until another is chosen, once the classes are known
  useEffect(() => {
    if (byField && classId === '' && classes.length > 0) {
      onChange({ ...settings, attributeDataObjectClassId: classes[0].id })
    }
  }, [byField, classId, classes])

  // another strategy takes none of the settings of a load by a field
  const changeStrategy = (strategy: string): void => {
    onChange(strategy === BY_FIELD
      ? { loadStrategy: strategy, attributeDataObjectClassId: classes[0]?.id ?? '', attributeName: '', attributeLanguage: '' }
      : { loadStrategy: strategy })
  }

  const changeField = (key: string): void => {
    const localized = fields.find((candidate) => candidate.key === key)?.localized === true
    const language = settings.attributeLanguage ?? ''
    // a localized field is matched in a language: the first until another is chosen
    const kept = language === '' ? languages[0] ?? '' : language
    onChange({ ...settings, attributeName: key, attributeLanguage: localized ? kept : '' })
  }

  const select = (name: string, value: string, options: Array<{ value: string, label: string }>, change: (value: string) => void): React.JSX.Element => (
    <Form.Item
      htmlFor={ `${id}-${name}` }
      label={ t(`${PREFIX}.${name}`) }
    >
      <Select
        aria-label={ t(`${PREFIX}.${name}`) }
        id={ `${id}-${name}` }
        onChange={ change }
        options={ options }
        style={ { width: SELECT_WIDTH } }
        value={ value === '' ? undefined : value }
      />
    </Form.Item>
  )

  return (
    <Flex vertical>
      <Form.Item label={ t(`${PREFIX}.strategy`) }>
        <Segmented
          onChange={ (value) => { changeStrategy(String(value)) } }
          options={ STRATEGIES.map((strategy) => ({
            value: strategy,
            label: t(`${PREFIX}.strategy.${strategy}`),
            disabled: strategy === BY_FIELD && !byField && noClasses
          })) }
          value={ settings.loadStrategy ?? 'id' }
        />
      </Form.Item>
      { byField && select(
        'class',
        classId,
        classes.map((option) => ({ value: option.id, label: option.name })),
        (value) => { onChange({ ...settings, attributeDataObjectClassId: value, attributeName: '', attributeLanguage: '' }) }
      ) }
      { byField && select(
        'field',
        settings.attributeName ?? '',
        fields.map(({ key, title }) => ({ value: key, label: key === KEY_FIELD ? t(`${PREFIX}.field.key`) : title })),
        changeField
      ) }
      { byField && field?.localized === true && select(
        'language',
        settings.attributeLanguage ?? '',
        languages.map((language) => ({ value: language, label: language })),
        (value) => { onChange({ ...settings, attributeLanguage: value }) }
      ) }
    </Flex>
  )
}

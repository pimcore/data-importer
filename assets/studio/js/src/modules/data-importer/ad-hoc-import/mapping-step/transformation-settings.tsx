/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Flex, Form, Input, Segmented, Select, Text } from '@pimcore/studio-ui-bundle/components'
import { type TransformationStep } from './mapping-state'
import { LoadObjectSettings, loadFieldMissing, type LoadTarget } from './load-object-settings'

const TEXT_WIDTH = 200
const PREFIX = 'data-importer.ad-hoc-import.transformations'
const PAIRED = { flex: '1 1 0', minWidth: 0, marginBottom: 0 }

// what a step starts with; the server knows the same operators and settings
export const DEFAULT_SETTINGS: Record<string, Record<string, string>> = {
  trim: { mode: 'both' },
  stringReplace: { search: '', replace: '' },
  conditionalConversion: { original: '', converted: '' },
  explode: { delimiter: ',' },
  loadDataObject: { loadStrategy: 'id' },
  loadAsset: { loadStrategy: 'id' }
}

// map values takes the counterpart at the same position, so both lists need as many values
export const mapListsDiffer = ({ type, settings }: TransformationStep): boolean =>
  type === 'conditionalConversion' &&
  (settings.original ?? '').split('|').length !== (settings.converted ?? '').split('|').length

// what a step's error says, by what the step lacks
export const stepErrorKey = (step: TransformationStep): string => {
  if (mapListsDiffer(step)) {
    return `${PREFIX}.map.unequal`
  }

  return loadFieldMissing(step) ? `${PREFIX}.load.field-missing` : `${PREFIX}.step-error`
}

const TRIM_MODES = ['both', 'left', 'right']
const LOAD_STRATEGIES = ['id', 'path']

export interface TransformationSettingsProps {
  step: TransformationStep
  // tells the fields of one step from those of another
  id: string
  onChange: (settings: Record<string, string>) => void
  // the class and field the column goes into, which a load by a field finds objects for
  target?: LoadTarget
}

export const TransformationSettings = ({ step, id, target, onChange }: TransformationSettingsProps): React.JSX.Element | null => {
  const { t } = useTranslation()
  const { type, settings } = step

  const set = (name: string, value: string): void => { onChange({ ...settings, [name]: value }) }

  // a pair of fields shares the card's width, its labels above them; one field alone keeps its width
  const text = (name: string, label: string, paired = false): React.JSX.Element => (
    <Form.Item
      htmlFor={ `${id}-${name}` }
      label={ label }
      layout={ paired ? 'vertical' : undefined }
      style={ paired ? PAIRED : undefined }
    >
      <Input
        id={ `${id}-${name}` }
        onChange={ (event) => { set(name, event.target.value) } }
        style={ paired ? undefined : { width: TEXT_WIDTH } }
        value={ settings[name] ?? '' }
      />
    </Form.Item>
  )

  switch (type) {
    case 'trim':
      return (
        <Form.Item
          htmlFor={ `${id}-mode` }
          label={ t(`${PREFIX}.trim.mode`) }
        >
          <Select
            aria-label={ t(`${PREFIX}.trim.mode`) }
            id={ `${id}-mode` }
            onChange={ (value: string) => { set('mode', value) } }
            options={ TRIM_MODES.map((mode) => ({ value: mode, label: t(`${PREFIX}.trim.mode.${mode}`) })) }
            style={ { width: TEXT_WIDTH } }
            value={ settings.mode ?? 'both' }
          />
        </Form.Item>
      )
    case 'stringReplace':
      return (
        <Flex gap="small">
          { text('search', t(`${PREFIX}.replace.search`), true) }
          { text('replace', t(`${PREFIX}.replace.replace`), true) }
        </Flex>
      )
    case 'conditionalConversion':
      return (
        <Flex
          gap="small"
          vertical
        >
          <Flex gap="small">
            { text('original', t(`${PREFIX}.map.original`), true) }
            { text('converted', t(`${PREFIX}.map.converted`), true) }
          </Flex>
          <Text type="secondary">{ t(`${PREFIX}.map.hint`) }</Text>
        </Flex>
      )
    case 'explode':
      return text('delimiter', t(`${PREFIX}.split.delimiter`))
    case 'loadDataObject':
      return (
        <LoadObjectSettings
          id={ id }
          onChange={ onChange }
          settings={ settings }
          target={ target }
        />
      )
    case 'loadAsset':
      return (
        <Form.Item label={ t(`${PREFIX}.load.strategy`) }>
          <Segmented
            onChange={ (value) => { set('loadStrategy', String(value)) } }
            options={ LOAD_STRATEGIES.map((strategy) => ({ value: strategy, label: t(`${PREFIX}.load.strategy.${strategy}`) })) }
            value={ settings.loadStrategy ?? 'id' }
          />
        </Form.Item>
      )
    default:
      return null
  }
}

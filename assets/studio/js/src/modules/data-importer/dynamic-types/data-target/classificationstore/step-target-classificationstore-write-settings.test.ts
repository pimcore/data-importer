/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

/* eslint-disable max-lines */
import { type ReactElement, isValidElement } from 'react'
import { StepTargetClassificationstoreWriteSettings } from './step-target-classificationstore-write-settings'
import { DataTargetClassificationstoreSettings } from './data-target-classificationstore-settings'
import { DataTargetClassificationstoreBatchSettings } from './data-target-classificationstore-batch-settings'
import {
  WRITE_IF_SOURCE_IS_EMPTY_CONFIGURED,
  WRITE_IF_TARGET_IS_NOT_EMPTY_CONFIGURED,
  type ClassificationStoreTargetId
} from './classification-store-write-settings'
import { type DataTargetConfig } from '../../../types'

const SWITCH_LABEL_KEY = 'data-importer.mapping.advanced-modal.write-if-source-empty'
const SWITCH_TOOLTIP_KEY = 'data-importer.mapping.advanced-modal.step-target.write-if-source-empty.tooltip'
const TARGET_SWITCH_LABEL_KEY = 'data-importer.mapping.advanced-modal.write-if-target-not-empty'
const TARGET_SWITCH_TOOLTIP_KEY =
  'data-importer.mapping.advanced-modal.step-target.write-if-target-not-empty.tooltip'

// The studio UI bundle is a module federation remote that rsbuild aliases at build time and jest
// cannot resolve, so the two components this tree takes from it stand in as named element types.
jest.mock('@pimcore/studio-ui-bundle/components', () => ({ Switch: 'Switch', Select: 'Select' }), { virtual: true })

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  useTranslation: () => ({ t: (key: string) => key })
}), { virtual: true })

jest.mock('../../../components/tabs/steps/advanced-mapping-modal/step-target/step-target.styles', () => ({
  useStyles: () => ({ styles: {} })
}))

let mockVariants: string[] = []
let mockKeyLocalized = false
let mockKeyUnanswered = false

jest.mock('./use-classification-store-settings', () => ({
  useClassificationStoreSettings: () => ({
    attributes: [], options: [], isFetching: false, isLocalized: false, isKeyLocalized: mockKeyLocalized, isKeyUnanswered: mockKeyUnanswered, variants: mockVariants
  })
}))

jest.mock('./step-target-classificationstore-variant-select', () => ({
  StepTargetClassificationstoreVariantSelect: 'VariantSelect'
}))

// the panels' other controls are not under test; mocking them keeps their own studio imports out
jest.mock('../common/step-target-attribute-select', () => ({ StepTargetAttributeSelect: 'AttributeSelect' }))

jest.mock('../common/step-target-attribute-language-select', () => ({
  StepTargetAttributeLanguageSelect: 'LanguageSelect'
}))

jest.mock('./step-target-classificationstore-key-search', () => ({
  StepTargetClassificationstoreKeySearch: 'KeySearch'
}))

/** Every element of a rendered tree, through children and through element-valued props alike. */
function elements (node: unknown): ReactElement[] {
  if (Array.isArray(node)) {
    return node.reduce<ReactElement[]>((found, child) => found.concat(elements(child)), [])
  }

  if (!isValidElement(node)) {
    return []
  }

  return Object.values(node.props as Record<string, unknown>)
    .reduce<ReactElement[]>((found, value) => found.concat(elements(value)), [node])
}

/** Every translation key the rendered tree asks for, label and tooltip alike. */
function translationKeys (node: unknown): string {
  const strings = (value: unknown): string[] => {
    if (typeof value === 'string') {
      return [value]
    }

    if (Array.isArray(value)) {
      return value.reduce<string[]>((found, child) => found.concat(strings(child)), [])
    }

    if (!isValidElement(value)) {
      return []
    }

    return Object.values(value.props as Record<string, unknown>)
      .reduce<string[]>((found, child) => found.concat(strings(child)), [])
  }

  return strings(node)
    .filter((value) => value.startsWith('data-importer.'))
    .join(' ')
}

/** The switch carrying the given label, found by its label rather than by its position. */
function switchLabelled (node: unknown, labelKey: string): Record<string, unknown> {
  const found = elements(node)
    .filter((element) => element.type === 'Switch')
    .filter((element) => translationKeys((element.props as { labelRight?: unknown }).labelRight) === labelKey)

  expect(found).toHaveLength(1)

  return found[0].props as Record<string, unknown>
}

function theSwitch (node: unknown): Record<string, unknown> {
  return switchLabelled(node, SWITCH_LABEL_KEY)
}

function theTargetSwitch (node: unknown): Record<string, unknown> {
  return switchLabelled(node, TARGET_SWITCH_LABEL_KEY)
}

function control (
  settings: DataTargetConfig['settings'],
  target: ClassificationStoreTargetId,
  onChange: (settings: DataTargetConfig['settings']) => void = () => {}
): unknown {
  return StepTargetClassificationstoreWriteSettings({ settings, target, onChange })
}

describe('StepTargetClassificationstoreWriteSettings', () => {
  it('renders the shipped Write If Source Is Empty label and tooltip', () => {
    const rendered = control({ fieldName: 'csField' }, 'classificationstore')

    expect(translationKeys(rendered)).toContain(SWITCH_LABEL_KEY)
    expect(theSwitch(rendered).tooltip).toBe(SWITCH_TOOLTIP_KEY)
  })

  it('renders the shipped Write If Target Is Not Empty label and tooltip', () => {
    const rendered = control({ fieldName: 'csField' }, 'classificationstore')

    expect(translationKeys(rendered)).toContain(TARGET_SWITCH_LABEL_KEY)
    expect(theTargetSwitch(rendered).tooltip).toBe(TARGET_SWITCH_TOOLTIP_KEY)
  })

  it('offers both write switches and not Direct\'s overwrite mode', () => {
    const keys = translationKeys(control({ fieldName: 'csField' }, 'classificationstore'))

    expect(keys).toContain(TARGET_SWITCH_LABEL_KEY)
    expect(keys).toContain(SWITCH_LABEL_KEY)
    expect(keys).not.toContain('overwrite-mode')
    expect(elements(control({}, 'classificationstore')).filter((e) => e.type === 'Select')).toHaveLength(0)
  })

  it.each(['classificationstore', 'classificationstoreBatch'] as const)(
    'shows the target switch on for a %s entry that stores no value for it',
    (target) => {
      // `true` is what both targets did before the setting reached them, which is what an entry with
      // no decision recorded for it still does
      expect(theTargetSwitch(control({ fieldName: 'csField' }, target)).checked).toBe(true)
    }
  )

  it.each(['classificationstore', 'classificationstoreBatch'] as const)(
    'shows a %s entry whose stored target value was never decided here as on',
    (target) => {
      // a `false` an entry stored before this version carries from Direct is not in force on these
      // two targets, so showing it would state the opposite of what the import does
      expect(theTargetSwitch(control({ writeIfTargetIsNotEmpty: false }, target)).checked).toBe(true)
    }
  )

  it.each(['classificationstore', 'classificationstoreBatch'] as const)(
    'shows the stored target value of a %s entry once its marker is present',
    (target) => {
      const marked = { [WRITE_IF_TARGET_IS_NOT_EMPTY_CONFIGURED]: true, writeIfTargetIsNotEmpty: false }

      expect(theTargetSwitch(control(marked, target)).checked).toBe(false)
    }
  )

  it('writes writeIfTargetIsNotEmpty and its own marker when the target switch is changed', () => {
    const onChange = jest.fn()
    const onSwitchChange = theTargetSwitch(
      control({ fieldName: 'csField' }, 'classificationstoreBatch', onChange)
    ).onChange as (checked: boolean) => void

    onSwitchChange(false)

    // its own marker, so that the change takes effect; neither the source option nor the source
    // marker, which on the batch target would start dropping empty values with no switch touched
    expect(onChange).toHaveBeenCalledWith({
      fieldName: 'csField',
      [WRITE_IF_TARGET_IS_NOT_EMPTY_CONFIGURED]: true,
      writeIfTargetIsNotEmpty: false
    })
  })

  it('leaves the Write If Source Is Empty switch enabled while the target switch is off', () => {
    // unlike Direct's panel, where the source switch is disabled by the target switch: on these
    // targets the two options are independent
    const rendered = control({
      fieldName: 'csField',
      [WRITE_IF_TARGET_IS_NOT_EMPTY_CONFIGURED]: true,
      writeIfTargetIsNotEmpty: false
    }, 'classificationstore')

    expect(theSwitch(rendered).disabled).toBeUndefined()
    expect(theSwitch(rendered).checked).toBe(true)
  })

  it('shows the effective legacy value of its target while the marker is absent', () => {
    // the stored value is not in force without the marker, so showing it would state the
    // opposite of what the import does on a batch entry that is dropping empty values
    const stored = { fieldName: 'csField', writeIfSourceIsEmpty: true }

    expect(theSwitch(control(stored, 'classificationstoreBatch')).checked).toBe(false)
    expect(theSwitch(control(stored, 'classificationstore')).checked).toBe(true)
  })

  it('shows the stored value once the marker is present', () => {
    const marked = { [WRITE_IF_SOURCE_IS_EMPTY_CONFIGURED]: true, writeIfSourceIsEmpty: false }

    expect(theSwitch(control(marked, 'classificationstore')).checked).toBe(false)
  })

  it('emits the marker alongside the new value when the switch is changed', () => {
    const onChange = jest.fn()
    const onSwitchChange = theSwitch(
      control({ fieldName: 'csField' }, 'classificationstoreBatch', onChange)
    ).onChange as (checked: boolean) => void

    onSwitchChange(true)

    expect(onChange).toHaveBeenCalledWith({
      fieldName: 'csField',
      [WRITE_IF_SOURCE_IS_EMPTY_CONFIGURED]: true,
      writeIfSourceIsEmpty: true
    })
  })
})

describe.each([
  ['DataTargetClassificationstoreSettings', DataTargetClassificationstoreSettings, 'classificationstore', true],
  [
    'DataTargetClassificationstoreBatchSettings',
    DataTargetClassificationstoreBatchSettings,
    'classificationstoreBatch',
    false
  ]
] as const)('%s', (_name, Panel, target: ClassificationStoreTargetId, legacyChecked) => {
  /** The panel as the advanced mapping modal renders it, one entry carrying no marker. */
  const settings = { fieldName: 'csField', writeIfSourceIsEmpty: true }
  const panel = (): unknown =>
    Panel({ classFieldOptions: [], isLocalized: false, settings, onChange: () => {} })

  const mountedControl = (): { target: ClassificationStoreTargetId, settings: DataTargetConfig['settings'] } => {
    const mounted = elements(panel()).filter((e) => e.type === StepTargetClassificationstoreWriteSettings)

    expect(mounted).toHaveLength(1)

    return mounted[0].props as { target: ClassificationStoreTargetId, settings: DataTargetConfig['settings'] }
  }

  it('mounts the Write If Source Is Empty control for its own target', () => {
    expect(mountedControl().target).toBe(target)
    expect(mountedControl().settings).toBe(settings)
  })

  it('shows the control in the state this target actually imports in', () => {
    // rendered from what the panel hands the control, so that a panel passing the other target's
    // id fails here as well as on the assertion above
    const mounted = mountedControl()

    expect(theSwitch(control(mounted.settings, mounted.target)).checked).toBe(legacyChecked)
  })
})

describe('the variant control of DataTargetClassificationstoreSettings', () => {
  afterEach(() => { mockVariants = [] })

  const variantSelects = (settings: DataTargetConfig['settings'], onChange = jest.fn()): ReactElement[] =>
    elements(DataTargetClassificationstoreSettings({
      classId: 'Product',
      classFieldOptions: [],
      isLocalized: false,
      settings,
      transformationResultType: 'default',
      onChange
    })).filter((element) => element.type === 'VariantSelect')

  it('shows the declared variant names for a key that declares variants', () => {
    mockVariants = ['metric', 'imperial']

    const selects = variantSelects({ fieldName: 'csField', keyId: 'grp:key' })

    expect(selects).toHaveLength(1)
    expect(selects[0].props).toMatchObject({ keyId: 'grp:key', variants: ['metric', 'imperial'] })
  })

  it('saves the chosen variant on the mapping entry', () => {
    mockVariants = ['metric']
    const onChange = jest.fn()

    const [select] = variantSelects({ fieldName: 'csField', keyId: 'grp:key' }, onChange)
    ;(select.props as { onChange: (keyId: string) => void }).onChange('grp:key#metric')

    expect(onChange).toHaveBeenCalledWith({ fieldName: 'csField', keyId: 'grp:key#metric' })
  })

  it('adds nothing for a key that declares no variants', () => {
    expect(variantSelects({ fieldName: 'csField', keyId: 'grp:key' })).toHaveLength(0)
  })
})

describe('the language control of DataTargetClassificationstoreSettings', () => {
  afterEach(() => { mockKeyLocalized = false; mockKeyUnanswered = false })

  const languageSelects = (settings: DataTargetConfig['settings']): ReactElement[] =>
    elements(DataTargetClassificationstoreSettings({
      classId: 'Product',
      classFieldOptions: [],
      // the field's own flag must not decide: the key does
      isLocalized: !mockKeyLocalized,
      settings,
      transformationResultType: 'default',
      onChange: jest.fn()
    })).filter((element) => element.type === 'LanguageSelect')

  it('is offered for a key that resolves localized', () => {
    mockKeyLocalized = true

    expect(languageSelects({ fieldName: 'csField', keyId: 'grp:key' })).toHaveLength(1)
  })

  it('is not offered for a key that does not resolve localized', () => {
    expect(languageSelects({ fieldName: 'csField', keyId: 'grp:key' })).toHaveLength(0)
  })

  it('is kept while the answer for the selected key is missing', () => {
    mockKeyUnanswered = true

    expect(languageSelects({ fieldName: 'csField', keyId: 'grp:key' })).toHaveLength(1)
  })

  it('is not offered before a key is selected', () => {
    expect(languageSelects({ fieldName: 'csField' })).toHaveLength(0)
  })
})

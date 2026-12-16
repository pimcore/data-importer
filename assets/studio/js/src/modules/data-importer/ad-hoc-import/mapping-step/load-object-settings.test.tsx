/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React, { useState } from 'react'
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { type BundleDataImporterAdHocImportLoadByFieldResponse } from '../../data-importer-api-slice.gen'
import { loadFieldMissing } from './load-object-settings'
import { stepErrorKey, TransformationSettings } from './transformation-settings'

jest.mock('@pimcore/studio-ui-bundle/app', () => jest.requireActual<object>('../../../../../test/support/ad-hoc-import'))
jest.mock('@pimcore/studio-ui-bundle/components', () => jest.requireActual<{ components: object }>('../../../../../test/support/ad-hoc-import').components)
jest.mock('../../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportLoadByFieldOptionsQuery: (...args: unknown[]) => mockOptions(...args)
}))

const mockOptions = jest.fn()

const options: BundleDataImporterAdHocImportLoadByFieldResponse = {
  classes: [
    {
      id: 'MANU',
      name: 'Manufacturer',
      fields: [
        { key: 'key', title: 'Key', localized: false },
        { key: 'name', title: 'Name', localized: false },
        { key: 'title', title: 'Title', localized: true }
      ]
    },
    { id: 'DEAL', name: 'Dealer', fields: [{ key: 'key', title: 'Key', localized: false }] }
  ],
  languages: ['en', 'de']
}

const target = { classId: 'CAR', field: 'manufacturer' }

const changes: Array<Record<string, string>> = []

const Harness = ({ given }: { given: Record<string, string> }): React.JSX.Element => {
  const [settings, setSettings] = useState(given)

  return (
    <TransformationSettings
      id="transformation-0"
      onChange={ (next) => { changes.push(next); setSettings(next) } }
      step={ { type: 'loadDataObject', settings } }
      target={ target }
    />
  )
}

const renderSettings = (given: Record<string, string> = { loadStrategy: 'id' }): void => {
  render(<Harness given={ given } />)
}

const lastChange = (): Record<string, string> | undefined => changes[changes.length - 1]

const select = (label: string): HTMLSelectElement => screen.getByRole<HTMLSelectElement>('combobox', { name: label })

beforeEach(() => {
  changes.length = 0
  mockOptions.mockReset()
  mockOptions.mockReturnValue({ data: options })
})

afterEach(cleanup)

describe('loading an object by a field', () => {
  it('asks the server what the column\'s field can find objects by', () => {
    renderSettings()

    expect(mockOptions).toHaveBeenCalledWith(target, { skip: false })
    expect(screen.getAllByRole('radio').map((radio) => radio.textContent)).toEqual(['ID', 'Full path', 'By field'])
    expect(screen.queryByRole('combobox')).toBeNull()
  })

  it('preselects the first class and leaves the field to be chosen', () => {
    renderSettings()

    fireEvent.click(screen.getByRole('radio', { name: 'By field' }))

    expect(lastChange()).toEqual({
      loadStrategy: 'attribute',
      attributeDataObjectClassId: 'MANU',
      attributeName: '',
      attributeLanguage: ''
    })
    expect(select('Class').value).toBe('MANU')
    expect(Array.from(select('Field').options).map((option) => option.textContent)).toEqual(['', 'Key', 'Name', 'Title'])
    expect(select('Field').value).toBe('')
    expect(screen.queryByRole('combobox', { name: 'Language' })).toBeNull()
  })

  it('offers a language only for a localized field and starts with the first', () => {
    renderSettings({ loadStrategy: 'attribute', attributeDataObjectClassId: 'MANU', attributeName: '', attributeLanguage: '' })

    fireEvent.change(select('Field'), { target: { value: 'title' } })
    expect(lastChange()).toMatchObject({ attributeName: 'title', attributeLanguage: 'en' })
    fireEvent.change(select('Language'), { target: { value: 'de' } })
    expect(lastChange()).toMatchObject({ attributeName: 'title', attributeLanguage: 'de' })

    fireEvent.change(select('Field'), { target: { value: 'name' } })
    expect(lastChange()).toMatchObject({ attributeName: 'name', attributeLanguage: '' })
    expect(screen.queryByRole('combobox', { name: 'Language' })).toBeNull()
  })

  it('chooses the field again in another class', () => {
    renderSettings({ loadStrategy: 'attribute', attributeDataObjectClassId: 'MANU', attributeName: 'title', attributeLanguage: 'en' })

    fireEvent.change(select('Class'), { target: { value: 'DEAL' } })

    expect(lastChange()).toEqual({
      loadStrategy: 'attribute',
      attributeDataObjectClassId: 'DEAL',
      attributeName: '',
      attributeLanguage: ''
    })
    expect(Array.from(select('Field').options).map((option) => option.value)).toEqual(['', 'key'])
  })

  it('sends none of its settings once another strategy is chosen', () => {
    renderSettings({ loadStrategy: 'attribute', attributeDataObjectClassId: 'MANU', attributeName: 'name', attributeLanguage: '' })

    fireEvent.click(screen.getByRole('radio', { name: 'Full path' }))

    expect(lastChange()).toEqual({ loadStrategy: 'path' })
  })

  it('preselects the first class once the classes arrive', () => {
    mockOptions.mockReturnValue({ data: undefined })
    const { rerender } = render(
      <TransformationSettings
        id="transformation-0"
        onChange={ (next) => { changes.push(next) } }
        step={ { type: 'loadDataObject', settings: { loadStrategy: 'attribute', attributeDataObjectClassId: '' } } }
        target={ target }
      />
    )
    expect(changes).toEqual([])

    mockOptions.mockReturnValue({ data: options })
    rerender(
      <TransformationSettings
        id="transformation-0"
        onChange={ (next) => { changes.push(next) } }
        step={ { type: 'loadDataObject', settings: { loadStrategy: 'attribute', attributeDataObjectClassId: '' } } }
        target={ target }
      />
    )

    expect(lastChange()).toEqual({ loadStrategy: 'attribute', attributeDataObjectClassId: 'MANU' })
  })

  it('cannot be chosen for a field that takes objects of no class', () => {
    mockOptions.mockReturnValue({ data: { classes: [], languages: ['en'] } })
    renderSettings()

    expect(screen.getByRole<HTMLButtonElement>('radio', { name: 'By field' }).disabled).toBe(true)
  })

  it('asks nothing without the field the column goes into', () => {
    render(
      <TransformationSettings
        id="transformation-0"
        onChange={ jest.fn() }
        step={ { type: 'loadDataObject', settings: { loadStrategy: 'id' } } }
      />
    )

    expect(mockOptions).toHaveBeenCalledWith({ classId: '', field: '' }, { skip: true })
    expect(screen.getByRole<HTMLButtonElement>('radio', { name: 'By field' }).disabled).toBe(true)
  })

  it('keeps an asset to its ID and path', () => {
    render(
      <TransformationSettings
        id="transformation-0"
        onChange={ jest.fn() }
        step={ { type: 'loadAsset', settings: { loadStrategy: 'id' } } }
        target={ target }
      />
    )

    expect(screen.getAllByRole('radio').map((radio) => radio.textContent)).toEqual(['ID', 'Full path'])
    expect(mockOptions).not.toHaveBeenCalled()
  })

  it('names the missing field as the step\'s error, as the server refuses the step without it', () => {
    const missing = { type: 'loadDataObject', settings: { loadStrategy: 'attribute', attributeName: '' } }
    const chosen = { type: 'loadDataObject', settings: { loadStrategy: 'attribute', attributeName: 'name' } }

    expect(loadFieldMissing(missing)).toBe(true)
    expect(loadFieldMissing(chosen)).toBe(false)
    expect(loadFieldMissing({ type: 'loadDataObject', settings: { loadStrategy: 'id' } })).toBe(false)
    expect(stepErrorKey(missing)).toBe('data-importer.ad-hoc-import.transformations.load.field-missing')
    expect(stepErrorKey(chosen)).toBe('data-importer.ad-hoc-import.transformations.step-error')
    expect(stepErrorKey({ type: 'conditionalConversion', settings: { original: 'a|b', converted: 'x' } }))
      .toBe('data-importer.ad-hoc-import.transformations.map.unequal')
  })
})

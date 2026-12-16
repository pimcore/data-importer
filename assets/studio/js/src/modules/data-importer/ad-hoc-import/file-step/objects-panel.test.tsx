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
import { canContinue, initialObjects, type InspectedFile, type ObjectsSettings } from './file-step-state'
import { ObjectsPanel } from './objects-panel'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  ...jest.requireActual<object>('../../../../../test/support/ad-hoc-import'),
  createStyles: () => () => ({ styles: {} })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => jest.requireActual<{ components: object }>('../../../../../test/support/ad-hoc-import').components)
jest.mock('@pimcore/studio-ui-bundle/api/class-definition', () => ({
  api: {
    endpoints: {
      classDefinitionCollectionCreatable: {
        useQuery: () => ({ data: { items: [{ id: 'PROD', name: 'Product' }] }, isLoading: false })
      }
    }
  }
}))
jest.mock('../../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportLoadMatchFieldsQuery: () => ({
    currentData: { attributes: [{ key: 'sku', title: 'SKU', localized: false }] },
    isFetching: false
  })
}))
jest.mock('../../components/tabs/steps/mapping-step/hooks/use-mapping-step-loader.types', () => ({
  parseClassAttribute: (attribute: unknown) => attribute
}))

const inspected: InspectedFile = {
  maxRows: 5000,
  fileId: 'file-1',
  type: 'csv',
  hasHeaderRow: true,
  sheets: [],
  rowCount: 1,
  columns: [{ dataIndex: 'Artikelnr', label: 'Artikelnr' }],
  firstRows: [['NH-1']]
}

const Stateful = ({ onObjects }: { onObjects: (objects: ObjectsSettings) => void }): React.JSX.Element => {
  const [objects, setObjects] = useState<ObjectsSettings>({ ...initialObjects, classId: 'PROD' })

  return (
    <ObjectsPanel
      inspected={ inspected }
      objects={ objects }
      onChange={ (next) => { setObjects(next); onObjects(next) } }
    />
  )
}

afterEach(cleanup)

describe('ObjectsPanel', () => {
  it('offers not to match, which needs only the column naming the new objects', () => {
    let objects: ObjectsSettings = { ...initialObjects, classId: 'PROD' }
    render(<Stateful onObjects={ (next) => { objects = next } } />)

    // a file of new objects is the most common: not matching comes first and is chosen to begin with
    expect(screen.getAllByRole('radio').map((radio) => radio.textContent)).toEqual(['Don\'t match', 'Data object ID', 'Field'])
    expect(screen.getByRole('radio', { name: 'Don\'t match' }).getAttribute('aria-checked')).toBe('true')

    expect(screen.getByRole('radio', { name: 'Don\'t match' }).getAttribute('aria-checked')).toBe('true')
    expect(screen.queryByRole('combobox', { name: 'Field' })).toBeNull()
    expect(screen.getByText('Each row creates a new data object, named by the column\'s value.')).toBeTruthy()
    expect(screen.queryByText('Found data objects are updated where they are.')).toBeNull()

    fireEvent.change(screen.getByRole('combobox', { name: 'key from column' }), { target: { value: 'Artikelnr' } })

    expect(objects).toMatchObject({ matchBy: 'none', matchColumn: 'Artikelnr' })
    expect(objects.matchField).toBeUndefined()
    expect(canContinue({ kind: 'inspected', file: { name: 'prices.csv', size: 10 }, inspected }, objects)).toBe(true)
  })

  it('matches by a field from a column', () => {
    render(<Stateful onObjects={ () => {} } />)
    fireEvent.click(screen.getByRole('radio', { name: 'Field' }))
    expect(screen.getByText('Found data objects are updated where they are.')).toBeTruthy()

    expect(screen.getByRole('combobox', { name: 'Field' })).toBeTruthy()
    expect(screen.getByRole('combobox', { name: 'from column' })).toBeTruthy()
    expect(screen.queryByRole('combobox', { name: 'key from column' })).toBeNull()
  })
  it('publishes new objects only when switched on', () => {
    const onObjects = jest.fn()
    render(<Stateful onObjects={ onObjects } />)

    expect(screen.getByRole('tooltip').textContent).toBe('Off: new data objects are saved unpublished. Data objects that exist keep whether they are published. Publishing needs the publish right and every required field.')
    fireEvent.click(screen.getByRole('checkbox', { name: 'Publish new data objects' }))

    expect(onObjects).toHaveBeenLastCalledWith(expect.objectContaining({ publishNew: true }))
  })
})

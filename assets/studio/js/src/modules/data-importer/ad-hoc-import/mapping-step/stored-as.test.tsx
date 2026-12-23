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
import { act, cleanup, render, screen } from '@testing-library/react'
import { type MappingField, type MappingRow } from './mapping-state'
import { MappingRowView } from './mapping-row'
import { useStoredValues } from './use-stored-values'
import { type TransformationAnswer, type TransformationSource } from './transformations-editor'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  ...jest.requireActual<object>('../../../../../test/support/ad-hoc-import'),
  createStyles: () => () => ({ styles: { value: 'value', failed: 'failed', pending: 'pending' } })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => jest.requireActual<{ components: object }>('../../../../../test/support/ad-hoc-import').components)
jest.mock('@pimcore/studio-ui-bundle/modules/app', () => ({
  ApiError: class { constructor (readonly details: unknown) {} },
  trackError: jest.fn()
}))
jest.mock('../../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportPreviewStoredValuesMutation: () => [mockPreview]
}))

const mockPreview = jest.fn()

const price: MappingField = { key: 'price', title: 'Price', localized: false, mandatory: false, fieldType: '', transformationResultType: 'default', takesColumnAsIs: false, group: ['Sales'], classificationStore: false }
const row: MappingRow = { column: 'Preis', label: 'Preis', sample: '1.189,90', choice: { field: 'price', language: null }, auto: true, skipped: false, isMatch: false, transformations: [] }
const source: TransformationSource = { fileId: 'file-1', classId: 'PROD', settings: { hasHeaderRow: true } }

const answer = (given: Partial<TransformationAnswer> = {}): TransformationAnswer => ({
  values: [{ items: [], failed: false, notFound: false }, { items: ['1189.90'], failed: false, notFound: false }],
  steps: [],
  conversion: 'numeric',
  resultType: 'numeric',
  fits: true,
  results: [{ items: [], failed: false, notFound: false }, { items: ['1189.9'], failed: false, notFound: false }],
  offered: [],
  ...given
})

// the rows as the mapping step shows them: their stored values asked for together
const Rows = ({ rows, fields = [price], from = source }: { rows: MappingRow[], fields?: MappingField[], from?: TransformationSource | null }): React.JSX.Element => {
  const storedFor = useStoredValues({ mapping: { basis: '', rows }, fields, source: from })

  return (
    <ul>
      { rows.map((shown) => (
        <MappingRowView
          fields={ fields }
          isActive={ false }
          key={ shown.column }
          languages={ ['en'] }
          mapping={ { basis: '', rows } }
          onChange={ () => {} }
          onOpenField={ () => {} }
          onPickStoreKey={ () => {} }
          onSkip={ () => {} }
          row={ shown }
          stored={ storedFor(shown) }
        />
      )) }
    </ul>
  )
}

const renderRow = (given: Partial<MappingRow> = {}, withSource: TransformationSource | null = source): void => {
  render(<Rows
    from={ withSource }
    rows={ [{ ...row, ...given }] }
         />)
}

const settle = async (): Promise<void> => {
  await act(async () => {
    jest.advanceTimersByTime(300)
    await Promise.resolve()
    await Promise.resolve()
  })
}

beforeEach(() => {
  jest.useFakeTimers()
  mockPreview.mockReset()
  mockPreview.mockResolvedValue({ data: { items: [answer()] } })
})

afterEach(() => {
  cleanup()
  jest.useRealTimers()
})

describe('what a column is stored as', () => {
  it('shows the first value with one as it goes into the field, and the conversion into its type', async () => {
    renderRow()
    await settle()

    expect(mockPreview).toHaveBeenCalledTimes(1)
    expect(mockPreview.mock.calls[0][0]).toMatchObject({
      fileId: 'file-1',
      bundleDataImporterAdHocImportStoredValuesParameters: { classId: 'PROD', columns: [{ column: 'Preis', field: 'price', transformationPipeline: [] }] }
    })
    expect(screen.getByText('1189.9').className).toBe('value')
    expect(screen.getByText('1189.9').getAttribute('title')).toBeNull()
    expect(screen.getByText('number')).toBeTruthy()
  })

  it('marks a value that does not reach the field', async () => {
    mockPreview.mockResolvedValue({ data: { items: [answer({ fits: false, results: [{ items: [], failed: false, notFound: false }, { items: [], failed: true, notFound: false }] })] } })
    renderRow()
    await settle()

    expect(screen.getByText('Cannot be converted').className).toBe('value failed')
    // the row's dot stays green; the red value says why
    expect(screen.getByText('Cannot be converted').getAttribute('title')).toBe('Needs a transformation')
  })

  it('marks a value a load does not find, without asking for another transformation', async () => {
    // the first row is empty, the second holds the value shown
    const results = [{ items: [], failed: false, notFound: false }, { items: [], failed: false, notFound: true }]
    mockPreview.mockResolvedValue({ data: { items: [answer({ results })] } })
    renderRow()
    await settle()

    expect(screen.getByText('Not found').className).toBe('value failed')
    expect(screen.getByText('Not found').getAttribute('title')).toBe('Not found')
  })

  // a name is no relation: what goes into an object field has to be loaded first
  it('says a value needs a transformation, and which one, when nothing of it reaches a relation field', async () => {
    const maker: MappingField = { ...price, key: 'maker', title: 'Manufacturer', transformationResultType: 'dataObject' }
    mockPreview.mockResolvedValue({ data: { items: [answer({ fits: false, conversion: null, results: [{ items: [], failed: false, notFound: false }, { items: [], failed: false, notFound: false }] })] } })
    render(<Rows
      fields={ [maker] }
      rows={ [{ ...row, choice: { field: 'maker', language: null } }] }
           />)
    await settle()

    expect(screen.getByText('Needs a transformation').className).toBe('value failed')
    expect(screen.getByText('Add “Load data object”')).toBeTruthy()
  })

  it('names no conversion for a value that fits as it is', async () => {
    mockPreview.mockResolvedValue({ data: { items: [answer({ conversion: null })] } })
    renderRow()
    await settle()

    expect(screen.getByText('1189.9')).toBeTruthy()
    expect(screen.queryByText('number')).toBeNull()
  })

  it.each([
    ['a column without a field', { choice: undefined }],
    ['the column that finds the objects', { isMatch: true }],
    ['a classification store key', { choice: { field: 'price', language: null, key: { id: '1-2', label: 'Weight' } } }]
  ])('asks nothing for %s', async (_, given: Partial<MappingRow>) => {
    renderRow(given)
    await settle()

    expect(mockPreview).not.toHaveBeenCalled()
    expect(screen.queryByText('1189.9')).toBeNull()
  })

  it('shows the value of the column that finds the objects by their key as their key, asking nothing', async () => {
    renderRow({ isMatch: true, matchesKey: true, choice: undefined })
    await settle()

    expect(mockPreview).not.toHaveBeenCalled()
    expect(screen.getByText('1.189,90')).toBeTruthy()
    expect(screen.getByText('as the data object\'s key')).toBeTruthy()
  })

  it('asks nothing without a file to run the values on', async () => {
    renderRow({}, null)
    await settle()

    expect(mockPreview).not.toHaveBeenCalled()
  })
})

describe('many mapped columns', () => {
  const columns = Array.from({ length: 12 }, (_, index) => ({ ...row, column: `Preis ${index}`, label: `Preis ${index}` }))

  it('asks the server once for all of them, and shows each value of the file, muted, until it answers', async () => {
    let answerNow: () => void = () => {}
    mockPreview.mockImplementation(async () => await new Promise((resolve) => {
      answerNow = () => { resolve({ data: { items: columns.map(() => answer()) } }) }
    }))
    const { container } = render(<Rows rows={ columns } />)
    await settle()

    expect(mockPreview).toHaveBeenCalledTimes(1)
    expect(mockPreview.mock.calls[0][0].bundleDataImporterAdHocImportStoredValuesParameters.columns).toHaveLength(12)
    expect(container.querySelectorAll('[aria-busy="true"]')).toHaveLength(12)
    expect(screen.getAllByText('1.189,90').map(({ className }) => className)).toEqual(columns.map(() => 'value pending'))

    await act(async () => { answerNow(); await Promise.resolve(); await Promise.resolve() })

    expect(screen.getAllByText('1189.9')).toHaveLength(12)
  })

  it('keeps a value while its column is asked for again, and mutes it only once that takes a while', async () => {
    const { rerender } = render(<Rows rows={ [row] } />)
    await settle()
    let answerNow: () => void = () => {}
    mockPreview.mockImplementation(async () => await new Promise((resolve) => {
      answerNow = () => { resolve({ data: { items: [answer({ results: [{ items: ['1190'], failed: false, notFound: false }], values: [{ items: ['1190'], failed: false, notFound: false }] })] } }) }
    }))
    rerender(<Rows rows={ [{ ...row, transformations: [{ type: 'trim', settings: { mode: 'both' } }] }] } />)

    expect(screen.getByText('1189.9').className).toBe('value')
    await settle()
    expect(screen.getByText('1189.9').className).toBe('value pending')

    await act(async () => { answerNow(); await Promise.resolve(); await Promise.resolve() })
    expect(screen.getByText('1190').className).toBe('value')
  })

  it('shows what it knew as the step opens again, and asks for it anew', async () => {
    const from = { ...source, fileId: 'file-again' }
    render(<Rows
      from={ from }
      rows={ [row] }
           />)
    await settle()
    cleanup()
    render(<Rows
      from={ from }
      rows={ [row] }
           />)

    expect(screen.getByText('1189.9')).toBeTruthy()
    await settle()
    expect(mockPreview).toHaveBeenCalledTimes(2)
  })

  it('still shows what it knew after another import was open in between', async () => {
    const show = (fileId: string): void => {
      cleanup()
      render(<Rows
        from={ { ...source, fileId } }
        rows={ [row] }
             />)
    }
    show('file-tab-a')
    await settle()
    show('file-tab-b')
    expect(screen.queryByText('1189.9')).toBeNull()
    await settle()

    show('file-tab-a')
    expect(screen.getByText('1189.9')).toBeTruthy()
  })

  it('asks again only for the column whose transformations changed', async () => {
    mockPreview.mockImplementation(async (request: { bundleDataImporterAdHocImportStoredValuesParameters: { columns: unknown[] } }) =>
      await Promise.resolve({ data: { items: request.bundleDataImporterAdHocImportStoredValuesParameters.columns.map(() => answer()) } }))
    const { rerender } = render(<Rows rows={ columns } />)
    await settle()

    const changed = columns.map((shown, index) => index === 3 ? { ...shown, transformations: [{ type: 'trim', settings: { mode: 'both' } }] } : shown)
    rerender(<Rows rows={ changed } />)
    await settle()

    expect(mockPreview).toHaveBeenCalledTimes(2)
    expect(mockPreview.mock.calls[1][0].bundleDataImporterAdHocImportStoredValuesParameters.columns).toEqual([
      { column: 'Preis 3', field: 'price', transformationPipeline: [{ type: 'trim', settings: { mode: 'both' } }] }
    ])
  })
})

describe('a column\'s field in the table', () => {
  it('offers its suggestion by name, as the button\'s name says', () => {
    renderRow({ choice: undefined, auto: false, suggestion: { field: 'price', language: null, score: 90 } })

    const offer = screen.getByRole('button', { name: 'Use Price?' })
    expect(offer.querySelector('strong')?.textContent).toBe('Price')
  })

  it('says its field can be changed', () => {
    renderRow()

    expect(screen.getByRole('button', { name: 'Field for Preis' }).getAttribute('title')).toBe('Change field')
  })
})

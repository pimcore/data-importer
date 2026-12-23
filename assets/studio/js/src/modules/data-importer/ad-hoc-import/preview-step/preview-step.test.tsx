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
import React from 'react'
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { PreviewStep } from './preview-step'
import { type CheckSummary } from './check-state'
import { hasErrors, type CheckRow } from './preview-state'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  ...jest.requireActual<object>('../../../../../test/support/ad-hoc-import'),
  createStyles: () => () => ({ styles: { error: 'error', warning: 'warning', rowNumber: 'row-number', total: 'total' } })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => jest.requireActual<{ components: object }>('../../../../../test/support/ad-hoc-import').components)

interface RowsArg { fileId: string, errorsOnly: boolean, page: number, pageSize: number }

const mockRowsQuery = jest.fn()
jest.mock('../../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportListCheckRowsQuery: (arg: unknown, options: unknown) => mockRowsQuery(arg, options)
}))

const row = (given: Partial<CheckRow>): CheckRow => ({
  row: 2,
  matchValue: 'NH-1001',
  action: 'update',
  error: null,
  values: [{ old: '179.90', new: '189.90' }, { old: 'red', new: 'red' }],
  invalid: [],
  blocked: false,
  ...given
})

const rows: CheckRow[] = [
  row({}),
  row({ row: 3, matchValue: 'NH-1077', action: 'create', values: [{ old: null, new: '129.00' }, { old: null, new: 'green' }] }),
  row({
    row: 4,
    matchValue: 'NH-1003',
    values: [{ old: '10.00', new: '12,5,0' }, { old: 'red', new: 'red' }],
    invalid: [{ field: 0, label: 'Price', value: '12,5,0', message: 'Price “12,5,0” is no number' }]
  }),
  row({
    row: 5,
    matchValue: 'NH-1002',
    action: null,
    error: 'SKU NH-1002 is in the file twice (row 3)',
    values: [{ old: null, new: '99.00' }, { old: null, new: 'navy' }]
  })
]

const summary = (given: Partial<CheckSummary> = {}): CheckSummary => ({
  matchColumn: 'SKU',
  newObjectsFolder: '/Products/Outdoor',
  fields: [{ key: 'price', language: null, label: 'Price' }, { key: 'title', language: 'de', label: 'Title' }],
  rowCount: 4,
  withErrors: 2,
  counts: {
    skip: { updated: 1, created: 1, imported: 2, skipped: 2 },
    values: { updated: 2, created: 1, imported: 3, skipped: 1 }
  },
  ...given
})

const refetch = jest.fn()

// the server's page of the checked rows, as the rows endpoint filters and pages them; as RTK Query, data keeps the
// last answer while skipped or loading, currentData only answers the arguments asked for
const serve = (checked: CheckRow[], loading: (arg: RowsArg) => boolean = () => false): void => {
  let last: unknown
  mockRowsQuery.mockImplementation((arg: RowsArg, { skip }: { skip: boolean }) => {
    if (skip || loading(arg)) {
      return { data: last, currentData: undefined, error: undefined, isFetching: !skip, refetch }
    }
    const { errorsOnly, page, pageSize } = arg
    const kept = errorsOnly ? checked.filter(hasErrors) : checked
    last = { totalItems: kept.length, items: kept.slice((page - 1) * pageSize, page * pageSize) }

    return { data: last, currentData: last, error: undefined, isFetching: false, refetch }
  })
}

const cells = (): string[][] => within(screen.getByRole('table')).getAllByRole('row').slice(1)
  .map((tableRow) => within(tableRow).getAllByRole('cell').map((cell) => cell.textContent ?? ''))

const lastArg = (): RowsArg => mockRowsQuery.mock.calls[mockRowsQuery.mock.calls.length - 1][0] as RowsArg

beforeEach(() => {
  mockRowsQuery.mockReset()
  refetch.mockReset()
  serve(rows)
})

afterEach(cleanup)

describe('the preview step', () => {
  it('waits for the summary of the check before it asks for rows', () => {
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ undefined }
           />)

    expect(document.querySelector('[aria-busy="true"]')).not.toBeNull()
    expect(screen.queryByRole('table')).toBeNull()
    expect(mockRowsQuery.mock.calls[0][1]).toMatchObject({ skip: true, refetchOnMountOrArgChange: true })
  })

  it('counts what the check says skipping the rows with errors does and lists every row with its action and values', () => {
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary() }
           />)

    expect(screen.getByText('will be updated').previousSibling?.textContent).toBe('1')
    expect(screen.getByText('will be created in /Products/Outdoor').previousSibling?.textContent).toBe('1')
    expect(screen.getByText('rows with errors: skipped, downloadable afterwards').previousSibling?.textContent).toBe('2')
    expect(screen.getByText('All 4 rows checked')).toBeTruthy()
    expect(within(screen.getByRole('table')).getAllByRole('columnheader').map((cell) => cell.textContent))
      .toEqual(['Row', 'SKU', 'Action', 'Message', 'Price', 'Title (de)'])
    expect(cells()).toEqual([
      ['2', 'NH-1001', 'update', '', '179.90 → 189.90', 'red'],
      ['3', 'NH-1077', 'create', '', '129.00', 'green'],
      ['4', 'NH-1003', 'skipped', 'Price “12,5,0” is no number', '12,5,0', 'red'],
      ['5', 'NH-1002', 'skipped', 'SKU NH-1002 is in the file twice (row 3)', '99.00', 'navy']
    ])
  })

  it('writes large counts as the language does', () => {
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary({
        rowCount: 20000,
        withErrors: 1042,
        counts: {
          skip: { updated: 17945, created: 1013, imported: 18958, skipped: 1042 },
          values: { updated: 17945, created: 1013, imported: 18958, skipped: 1042 }
        }
      }) }
           />)

    expect(screen.getByText('will be updated').previousSibling?.textContent).toBe('17,945')
    expect(screen.getByText('will be created in /Products/Outdoor').previousSibling?.textContent).toBe('1,013')
    expect(screen.getByText('rows with errors: skipped, downloadable afterwards').previousSibling?.textContent).toBe('1,042')
    expect(screen.getByText('All 20,000 rows checked')).toBeTruthy()
  })

  it('counts a single row in the singular', () => {
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary({
        rowCount: 1,
        withErrors: 1,
        counts: {
          skip: { updated: 0, created: 0, imported: 0, skipped: 1 },
          values: { updated: 0, created: 0, imported: 0, skipped: 1 }
        }
      }) }
           />)

    expect(screen.getByText('row with errors: skipped, downloadable afterwards').previousSibling?.textContent).toBe('1')
    expect(screen.getByText('1 row checked')).toBeTruthy()
  })

  it('imports a row without the values its fields cannot take when so chosen, and still skips one without an object', () => {
    render(<PreviewStep
      errorMode="values"
      fileId="file-1"
      summary={ summary() }
           />)

    expect(screen.getByText('will be updated').previousSibling?.textContent).toBe('2')
    expect(screen.getByText('rows with errors: 1 without the invalid values, 1 skipped').previousSibling?.textContent).toBe('2')
    expect(cells()[2]).toEqual(['4', 'NH-1003', 'update, without Price', 'Price “12,5,0” → left unchanged', '12,5,0', 'red'])
    expect(cells()[3][2]).toBe('skipped')
  })

  it('says why a row a save would refuse anyway is skipped, also when invalid values are left out', () => {
    const blocked = row({
      row: 6,
      invalid: [{ field: null, label: 'Basics › height', value: '', message: 'Basics › height is required' }],
      blocked: true
    })

    serve([blocked])
    render(<PreviewStep
      errorMode="values"
      fileId="file-1"
      summary={ summary() }
           />)

    expect(cells()[0][2]).toBe('skipped')
    expect(cells()[0][3]).toBe('Basics › height is required')
  })

  it('sets the row number apart from the values', () => {
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary() }
           />)

    const numbers = within(screen.getByRole('table')).getAllByRole('row').slice(1)
      .map((tableRow) => within(tableRow).getAllByRole('cell')[0].querySelector('span span'))
    expect(numbers.map((cell) => [cell?.textContent, cell?.classList.contains('row-number')]))
      .toEqual([['2', true], ['3', true], ['4', true], ['5', true]])
  })

  it('marks the message of a skipped row as an error and of a row imported without values as a warning', () => {
    const tones = (): Array<string | null> => within(screen.getByRole('table')).getAllByRole('row').slice(1)
      .map((tableRow) => within(tableRow).getAllByRole('cell')[3].querySelector('span span span')?.classList[0] ?? null)

    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary() }
           />)
    expect(tones()).toEqual([null, null, 'error', 'error'])
    cleanup()

    render(<PreviewStep
      errorMode="values"
      fileId="file-1"
      summary={ summary() }
           />)
    expect(tones()).toEqual([null, null, 'warning', 'error'])
  })

  it('sets the mark the tint of a whole row hangs on, only on rows with a tone', () => {
    const marks = (): boolean[][] => within(screen.getByRole('table')).getAllByRole('row').slice(1)
      .map((tableRow) => {
        const { classList } = within(tableRow).getAllByRole('cell')[3].querySelector('span span span')!

        return [classList.contains('ad-hoc-import-row-error'), classList.contains('ad-hoc-import-row-warning')]
      })

    render(<PreviewStep
      errorMode="values"
      fileId="file-1"
      summary={ summary() }
           />)

    expect(marks()).toEqual([[false, false], [false, false], [false, true], [true, false]])
  })

  it('shows every field in a column of its own and a row\'s message beside its action', () => {
    const fields = [
      { key: 'price', language: null, label: 'Price' },
      { key: 'color', language: null, label: 'Color' },
      { key: 'brand', language: null, label: 'Brand' },
      { key: 'title', language: 'en', label: 'Title' }
    ]
    const values = [{ old: '99.00', new: '99.00' }, { old: 'blue', new: 'navy' }, { old: 'Northhike', new: 'Northhike' }, { old: null, new: 'Shell' }]
    serve([
      row({ values }),
      row({ row: 3, values, invalid: [{ field: 1, label: 'Color', value: 'Türkis', message: 'Color “Türkis” is no option of Color' }] }),
      row({ row: 4, action: null, error: '2 objects have SKU NH-1001', values })
    ])

    render(<PreviewStep
      errorMode="values"
      fileId="file-1"
      summary={ summary({ fields }) }
           />)

    expect(within(screen.getByRole('table')).getAllByRole('columnheader').map((cell) => cell.textContent))
      .toEqual(['Row', 'SKU', 'Action', 'Message', 'Price', 'Color', 'Brand', 'Title (en)'])
    expect(cells()).toEqual([
      ['2', 'NH-1001', 'update', '', '99.00', 'blue → navy', 'Northhike', '— → Shell'],
      ['3', 'NH-1001', 'update, without Color', 'Color “Türkis” → left unchanged', '99.00', 'navy', 'Northhike', '— → Shell'],
      ['4', 'NH-1001', 'skipped', '2 objects have SKU NH-1001', '99.00', 'navy', 'Northhike', 'Shell']
    ])
  })

  it('leaves out the column naming the objects when they are named automatically', () => {
    serve([row({})])
    render(<PreviewStep
      errorMode="values"
      fileId="file-1"
      summary={ summary({ matchColumn: '' }) }
           />)

    expect(within(screen.getByRole('table')).getAllByRole('columnheader').map((cell) => cell.textContent).slice(0, 2))
      .toEqual(['Row', 'Action'])
  })

  it('shows the total apart from the pager', () => {
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary() }
           />)

    const total = screen.getByText('Total 4 items')
    expect(total.closest('nav')).toBeNull()
    expect(total.classList.contains('total')).toBe(true)
  })

  it('asks the server for only the rows with errors when asked to', () => {
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary() }
           />)

    fireEvent.click(screen.getByLabelText('Errors only'))

    expect(lastArg()).toEqual({ fileId: 'file-1', errorsOnly: true, page: 1, pageSize: 100 })
    expect(cells().map((cellsOfRow) => cellsOfRow[0])).toEqual(['4', '5'])
    expect(screen.getByText('Total 2 items')).toBeTruthy()
  })

  it('asks the server for a page of a hundred rows at a time, and for the first again with errors only', () => {
    const many = Array.from({ length: 150 }, (_, index) => row({ row: index + 2, matchValue: `NH-${index}` }))
    many[140] = row({ row: 142, action: null, error: 'sku is empty', values: [] })
    serve(many)
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary({ rowCount: 150 }) }
           />)

    expect(lastArg()).toEqual({ fileId: 'file-1', errorsOnly: false, page: 1, pageSize: 100 })
    expect(cells()).toHaveLength(100)
    expect(screen.getByText('Total 150 items')).toBeTruthy()
    expect(screen.getByText('All 150 rows checked')).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'next page' }))

    expect(lastArg()).toEqual({ fileId: 'file-1', errorsOnly: false, page: 2, pageSize: 100 })
    expect(cells()).toHaveLength(50)
    expect(cells()[0][0]).toBe('102')

    fireEvent.click(screen.getByLabelText('Errors only'))

    expect(lastArg()).toEqual({ fileId: 'file-1', errorsOnly: true, page: 1, pageSize: 100 })
    expect(cells().map((cellsOfRow) => cellsOfRow[0])).toEqual(['142'])
    expect(screen.getByText('1 / 1')).toBeTruthy()
  })

  it('keeps the rows of the page before while the next one loads, the total and the pager too', () => {
    const many = Array.from({ length: 150 }, (_, index) => row({ row: index + 2, matchValue: `NH-${index}` }))
    serve(many, ({ page }) => page === 2)
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary({ rowCount: 150 }) }
           />)

    fireEvent.click(screen.getByRole('button', { name: 'next page' }))

    expect(lastArg()).toEqual({ fileId: 'file-1', errorsOnly: false, page: 2, pageSize: 100 })
    expect(cells()).toHaveLength(100)
    expect(screen.getByRole('table').closest('[aria-busy="true"]')).not.toBeNull()
    expect(screen.getByText('Total 150 items')).toBeTruthy()
    expect(screen.getByText('2 / 2')).toBeTruthy()
  })

  it('says so in words when the rows cannot be loaded, and asks again', () => {
    mockRowsQuery.mockReturnValue({ data: undefined, error: { status: 504, data: 'Gateway Timeout' }, isFetching: false, refetch })
    render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary() }
           />)

    expect(screen.queryByRole('table')).toBeNull()
    expect(screen.getByRole('alert').textContent).toContain('The server answered with error 504. Try again in a moment.')

    fireEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(refetch).toHaveBeenCalledTimes(1)
  })
})

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React, { useMemo } from 'react'
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { flexRender, getCoreRowModel, useReactTable, type ColumnDef } from '@tanstack/react-table'
import { PreviewStep } from './preview-step'
import { type CheckSummary } from './check-state'
import { type CheckRow } from './preview-state'

interface SdkGridProps {
  columns: Array<ColumnDef<object>>
  data: object[]
  isLoading?: boolean
  setRowId?: (row: object, index: number) => string | undefined
}

// Studio's Grid as it renders: five empty placeholder rows while loading, rows keyed by setRowId, and TanStack's
// row model, which keeps each row's values for as long as the data is the same
const SdkGrid = ({ columns, data, isLoading, setRowId }: SdkGridProps): React.JSX.Element => {
  const shown = useMemo(() => isLoading === true ? Array(5).fill({}) as object[] : data, [isLoading, data])
  const shownColumns = useMemo(() => isLoading === true
    ? columns.map((column) => ({ ...column, cell: () => <i>…</i> }))
    : columns, [isLoading, columns])
  const table = useReactTable({
    data: shown,
    columns: shownColumns,
    getCoreRowModel: getCoreRowModel(),
    getRowId: setRowId === undefined ? undefined : (row, index) => setRowId(row, index) ?? String(index)
  })

  return (
    <table aria-busy={ isLoading }>
      <tbody>
        { table.getRowModel().rows.map((row) => (
          <tr key={ row.id }>
            { row.getVisibleCells().map((cell) => (
              <td key={ cell.id }>{ flexRender(cell.column.columnDef.cell, cell.getContext()) }</td>
            )) }
          </tr>
        )) }
      </tbody>
    </table>
  )
}

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  ...jest.requireActual<object>('../../../../../test/support/ad-hoc-import'),
  createStyles: () => () => ({ styles: {} })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => ({
  ...jest.requireActual<{ components: object }>('../../../../../test/support/ad-hoc-import').components,
  Grid: (props: SdkGridProps) => <SdkGrid { ...props } />
}))

interface RowsArg { errorsOnly: boolean, page: number, pageSize: number }

const mockRowsQuery = jest.fn()
jest.mock('../../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportListCheckRowsQuery: (arg: unknown, options: unknown) => mockRowsQuery(arg, options)
}))

const row = (given: Partial<CheckRow>): CheckRow => ({
  row: 2,
  matchValue: 'NH-1001',
  action: 'update',
  error: null,
  values: [{ old: '10.00', new: '12.00' }],
  invalid: [],
  blocked: false,
  ...given
})

const summary: CheckSummary = {
  matchColumn: 'SKU',
  newObjectsFolder: '/Products',
  fields: [{ key: 'price', language: null, label: 'Price' }],
  rowCount: 300,
  withErrors: 1,
  counts: {
    skip: { updated: 299, created: 0, imported: 299, skipped: 1 },
    values: { updated: 300, created: 0, imported: 300, skipped: 0 }
  }
}

const many = Array.from({ length: 300 }, (_, index) => row({ row: index + 2, matchValue: `NH-${index}` }))
many[2] = row({ row: 4, matchValue: 'NH-1003', invalid: [{ field: 0, label: 'Price', value: '12,5,0', message: 'Price “12,5,0” is no number' }] })

// as RTK Query: data keeps the last answer while the next loads, currentData only answers the arguments asked for,
// and the same answer stays the same object from render to render
let loading = false
let last: unknown
const answers = new Map<string, unknown>()
const serve = (): void => {
  mockRowsQuery.mockImplementation(({ errorsOnly, page, pageSize }: RowsArg) => {
    if (loading) {
      return { data: last, currentData: undefined, error: undefined, isFetching: true, refetch: jest.fn() }
    }
    const key = JSON.stringify([errorsOnly, page, pageSize])
    if (!answers.has(key)) {
      const kept = errorsOnly ? many.filter((checked) => checked.invalid.length > 0) : many
      answers.set(key, { totalItems: kept.length, items: kept.slice((page - 1) * pageSize, page * pageSize) })
    }
    last = answers.get(key)

    return { data: last, currentData: last, error: undefined, isFetching: false, refetch: jest.fn() }
  })
}

const bodyRows = (): HTMLElement[] => within(screen.getByRole('table')).queryAllByRole('row')

beforeEach(() => {
  loading = false
  last = undefined
  answers.clear()
  mockRowsQuery.mockReset()
  serve()
})

afterEach(cleanup)

describe('the preview step in Studio\'s grid', () => {
  it('keeps the rows until the next page or only the rows with errors have loaded', () => {
    const { rerender } = render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary }
                                />)
    const step = (change: () => void): void => {
      const before = bodyRows().map((shown) => shown.textContent)
      loading = true
      change()
      expect(bodyRows().map((shown) => shown.textContent)).toEqual(before)
      loading = false
      rerender(<PreviewStep
        errorMode="skip"
        fileId="file-1"
        summary={ summary }
               />)
    }

    step(() => { fireEvent.click(screen.getByRole('button', { name: 'next page' })) })
    expect(bodyRows()).toHaveLength(100)
    expect(bodyRows()[0].textContent).toContain('102')

    step(() => { fireEvent.click(screen.getByRole('button', { name: 'next page' })) })
    expect(bodyRows()).toHaveLength(100)

    step(() => { fireEvent.click(screen.getByLabelText('Errors only')) })
    expect(bodyRows()).toHaveLength(1)
    expect(bodyRows()[0].textContent).toContain('NH-1003')
  })

  it('shows placeholder rows, not those of the check before, while a new check\'s rows load, and leaves none behind', () => {
    const { rerender } = render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary }
                                />)
    const checkedAgain = { ...summary }
    const show = (): void => {
      rerender(<PreviewStep
        errorMode="skip"
        fileId="file-1"
        summary={ checkedAgain }
               />)
    }

    loading = true
    show()
    expect(bodyRows()).toHaveLength(5)
    expect(bodyRows()[0].textContent).not.toContain('NH-0')

    loading = false
    show()
    expect(bodyRows()).toHaveLength(100)
  })

  it('names the action of a row anew when the rows with errors are imported without their invalid values', () => {
    const { rerender } = render(<PreviewStep
      errorMode="skip"
      fileId="file-1"
      summary={ summary }
                                />)
    const cellsOf = (position: number): string[] => within(bodyRows()[position]).getAllByRole('cell').map((cell) => cell.textContent ?? '')

    expect(cellsOf(2)[2]).toBe('skipped')
    expect(cellsOf(2)[3]).toBe('Price “12,5,0” is no number')

    rerender(<PreviewStep
      errorMode="values"
      fileId="file-1"
      summary={ summary }
             />)

    expect(cellsOf(2)[2]).toBe('update, without Price')
    expect(cellsOf(2)[3]).toBe('Price “12,5,0” → left unchanged')
    expect(cellsOf(0)[2]).toBe('update')
  })
})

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
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { ColumnPanel, type ColumnPanelProps } from './column-panel'
import { type MappingField, type MappingRow } from './mapping-state'
import { type TransformationAnswer, type TransformationSource } from './transformations-editor'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  ...jest.requireActual<object>('../../../../../test/support/ad-hoc-import'),
  createStyles: () => () => ({ styles: { chipFailed: 'failed', chipResult: 'result', chipConversion: 'conversion', pending: 'pending' } })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => jest.requireActual<{ components: object }>('../../../../../test/support/ad-hoc-import').components)
jest.mock('@pimcore/studio-ui-bundle/modules/app', () => ({
  ApiError: class { constructor (readonly details: unknown) {} },
  trackError: jest.fn()
}))
jest.mock('../../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportPreviewTransformationsMutation: () => [mockPreview],
  useBundleDataImporterAdHocImportPreviewStoredValuesMutation: () => [async () => await new Promise(() => {})]
}))

const mockPreview = jest.fn()

const field: MappingField = { key: 'name', title: 'Name', localized: false, mandatory: false, fieldType: '', transformationResultType: 'default', takesColumnAsIs: true, group: ['Product'], classificationStore: false }
const row: MappingRow = { column: 'Bezeichnung', label: 'Bezeichnung', sample: 'Jacke', choice: { field: 'name', language: 'de' }, auto: false, skipped: false, isMatch: false, transformations: [{ type: 'trim', settings: { mode: 'both' } }], fits: undefined }
const source: TransformationSource = { fileId: 'file-1', classId: 'PROD', settings: { hasHeaderRow: true } }

const answer = (given: Partial<TransformationAnswer> = {}): TransformationAnswer => ({
  values: [{ items: ['Jacke'], failed: false, notFound: false }],
  steps: [{ type: 'trim', resultType: 'default', error: null, values: [{ items: ['Jacke'], failed: false, notFound: false }] }],
  conversion: null,
  resultType: 'default',
  fits: true,
  results: [{ items: ['Jacke'], failed: false, notFound: false }],
  offered: ['trim'],
  ...given
})

const onFits = jest.fn()

const renderPanel = (given: Partial<ColumnPanelProps> = {}, container?: HTMLElement): void => {
  render(
    <ColumnPanel
      fields={ [field] }
      languages={ ['de'] }
      mapping={ { basis: '', rows: [row] } }
      onClose={ () => {} }
      onFits={ onFits }
      onNext={ () => {} }
      onPick={ () => {} }
      onPrevious={ () => {} }
      onRemoveField={ () => {} }
      onSkip={ () => {} }
      onSteps={ () => {} }
      onTabChange={ () => {} }
      row={ row }
      source={ source }
      tab="transformations"
      { ...given }
    />,
    container === undefined ? undefined : { container }
  )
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
  onFits.mockReset()
})

afterEach(() => {
  cleanup()
  jest.useRealTimers()
})

describe('the side panel of a column', () => {
  it('shows the way of its first value into the field, on real values', async () => {
    mockPreview.mockResolvedValue({ data: answer() })
    renderPanel()
    await settle()

    const panel = screen.getByRole('complementary', { name: 'Column Bezeichnung' })
    expect(within(panel).getByText('“Jacke”')).toBeTruthy()
    expect(within(panel).getByText('Name (DE): Jacke').className).toBe('result')
    expect(screen.getByRole('tab', { name: 'Transformations (1)' })).toBeTruthy()
  })

  it('joins the items of a list and shows values that cannot be converted as failed', async () => {
    mockPreview.mockResolvedValue({
      data: answer({ results: [{ items: ['red', 'blue'], failed: false, notFound: false }] })
    })
    renderPanel()
    await settle()

    expect(screen.getByText('Name (DE): red, blue')).toBeTruthy()
    cleanup()

    mockPreview.mockResolvedValue({ data: answer({ results: [{ items: [], failed: true, notFound: false }] }) })
    renderPanel()
    await settle()

    expect(screen.getByText('Name (DE): Cannot be converted').className).toBe('failed')
  })

  it('shows a value a load does not find as failed, not as a result', async () => {
    mockPreview.mockResolvedValue({ data: answer({ results: [{ items: [], failed: false, notFound: true }] }) })
    renderPanel()
    await settle()

    expect(screen.getByText('Name (DE): Not found').className).toBe('failed')
  })

  it('shows a step without a value for the first row as empty', async () => {
    mockPreview.mockResolvedValue({
      data: answer({ steps: [{ type: 'trim', resultType: 'default', error: null, values: [] }] })
    })
    renderPanel()
    await settle()

    const chain = screen.getByRole('complementary', { name: 'Column Bezeichnung' }).querySelectorAll('span')
    expect(Array.from(chain).some((chip) => chip.textContent === '')).toBe(true)
  })

  it('reports whether the column reaches its field, and only when that changes', async () => {
    mockPreview.mockResolvedValue({ data: answer({ fits: false }) })
    renderPanel()
    await settle()

    expect(onFits).toHaveBeenCalledTimes(1)
    expect(onFits).toHaveBeenCalledWith(row.transformations, false)
    cleanup()
    onFits.mockReset()

    renderPanel({ row: { ...row, fits: false } })
    await settle()

    expect(onFits).not.toHaveBeenCalled()
  })

  it('asks for a field first, and runs nothing without one', async () => {
    renderPanel({ row: { ...row, choice: undefined, transformations: [] } })
    await settle()

    expect(mockPreview).not.toHaveBeenCalled()
    expect(screen.getByText('choose a field below')).toBeTruthy()
    expect(screen.getByText('Choose a field first.')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Remove field' })).toBeNull()
  })

  it('leaves with Escape, not the whole dialog', () => {
    const onClose = jest.fn()
    renderPanel({ onClose })

    fireEvent.keyDown(screen.getByRole('complementary', { name: 'Column Bezeichnung' }), { key: 'Escape' })

    expect(onClose).toHaveBeenCalledTimes(1)
  })

  it('takes the focus when it opens', () => {
    renderPanel()

    expect(document.activeElement).toBe(screen.getByRole('complementary', { name: 'Column Bezeichnung' }))
  })

  it('leaves with Escape when the focus fell to the page, and keeps it from the dialog', () => {
    const onClose = jest.fn()
    const dialogHears = jest.fn()
    window.addEventListener('keydown', dialogHears)
    renderPanel({ onClose })

    fireEvent.keyDown(document.body, { key: 'Escape' })
    window.removeEventListener('keydown', dialogHears)

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(dialogHears).not.toHaveBeenCalled()
  })

  it('ignores other keys, and Escape in a dialog opened over it', () => {
    const onClose = jest.fn()
    render(
      <div role="dialog">
        <button type="button">Over the panel</button>
      </div>
    )
    renderPanel({ onClose })

    fireEvent.keyDown(screen.getByRole('button', { name: 'Over the panel' }), { key: 'Escape' })
    fireEvent.keyDown(document.body, { key: 'Enter' })

    expect(onClose).not.toHaveBeenCalled()
  })

  it('keeps Escape for the tree and other tabs once it is in an import tab', () => {
    const onClose = jest.fn()
    const { container } = render(<div data-ad-hoc-import-tab />)
    render(<button type="button">In the tree</button>)
    renderPanel({ onClose }, container.firstElementChild as HTMLElement)

    fireEvent.keyDown(screen.getByRole('button', { name: 'In the tree' }), { key: 'Escape' })
    expect(onClose).not.toHaveBeenCalled()

    fireEvent.keyDown(screen.getByRole('complementary', { name: 'Column Bezeichnung' }), { key: 'Escape' })
    expect(onClose).toHaveBeenCalledTimes(1)
  })

  it('describes one row at both ends of the chain, the first with a value', async () => {
    const empty = { items: [], failed: false, notFound: false }
    const red = { items: ['Red'], failed: false, notFound: false }
    mockPreview.mockResolvedValue({
      data: answer({
        values: [empty, red],
        steps: [{ type: 'trim', resultType: 'default', error: null, values: [empty, { items: ['RED'], failed: false, notFound: false }] }],
        results: [empty, { items: ['Rot'], failed: false, notFound: false }]
      })
    })
    renderPanel({ row: { ...row, sample: 'Red' } })
    await settle()

    expect(screen.getByText('“Red”')).toBeTruthy()
    expect(screen.getByText('RED')).toBeTruthy()
    expect(screen.getByText('Name (DE): Rot')).toBeTruthy()
  })

  it('names the conversion into the field\'s type between the steps and the field', async () => {
    mockPreview.mockResolvedValue({ data: answer({ conversion: 'numeric', results: [{ items: ['12.5'], failed: false, notFound: false }] }) })
    renderPanel()
    await settle()

    const chips = Array.from(screen.getByRole('complementary', { name: 'Column Bezeichnung' }).querySelectorAll('span'))
      .map(({ textContent }) => textContent)
    expect(chips.indexOf('number')).toBeGreaterThan(chips.indexOf('Jacke'))
    expect(chips.indexOf('number')).toBeLessThan(chips.indexOf('Name (DE): 12.5'))
  })

  it('dims the conversion with the rest of the last answer while a slow one for changed settings is under way', async () => {
    mockPreview.mockResolvedValueOnce({ data: answer({ conversion: 'numeric', results: [{ items: ['12.5'], failed: false, notFound: false }] }) })
    const container = document.body.appendChild(document.createElement('div'))
    renderPanel({}, container)
    await settle()
    expect(screen.getByText('number').className).toBe('conversion')

    mockPreview.mockReturnValueOnce(new Promise(() => {}))
    renderPanel({ row: { ...row, transformations: [{ type: 'trim', settings: { mode: 'left' } }] } }, container)
    await settle()

    expect(screen.getByText('number').className).toBe('conversion pending')
    expect(screen.getByText('Name (DE): 12.5').className).toBe('result pending')
  })

  it('names no conversion when the value fits the field as it is', async () => {
    mockPreview.mockResolvedValue({ data: answer() })
    renderPanel()
    await settle()

    expect(screen.queryByText('number')).toBeNull()
    expect(screen.getByText('Name (DE): Jacke')).toBeTruthy()
  })

  it('says that a classification store key takes no transformations', async () => {
    renderPanel({ row: { ...row, choice: { field: 'name', language: null, key: { id: '1-2', label: 'Weight' } }, transformations: [] } })
    await settle()

    expect(mockPreview).not.toHaveBeenCalled()
    expect(screen.queryByText('Choose a field first.')).toBeNull()
    expect(screen.getByText('A classification store key takes no transformations.')).toBeTruthy()
  })

  it('has no transformations without a file to run them on', () => {
    renderPanel({ source: null })

    expect(screen.getByRole<HTMLButtonElement>('tab', { name: 'Transformations (1)' }).disabled).toBe(true)
  })
})

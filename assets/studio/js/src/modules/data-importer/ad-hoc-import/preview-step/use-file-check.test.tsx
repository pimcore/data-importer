/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { act, renderHook } from '@testing-library/react'
import { CHECK_POLLING_MS, type CheckStatus } from './check-state'
import { type DryRunParameters } from './preview-state'
import { useFileCheck } from './use-file-check'

jest.mock('@pimcore/studio-ui-bundle/modules/app', () => ({
  ApiError: class { constructor (readonly details: unknown) {} },
  trackError: (...args: unknown[]) => mockTrackError(...args)
}))
jest.mock('../../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportStartCheckMutation: () => [mockStartCheck],
  useLazyBundleDataImporterAdHocImportLoadCheckStatusQuery: () => [mockLoadStatus],
  useAdHocImportAbortCheckMutation: () => [mockAbortCheck]
}))

const mockTrackError = jest.fn()
const mockStartCheck = jest.fn()
const mockLoadStatus = jest.fn()
const mockAbortCheck = jest.fn()

const parameters: DryRunParameters = { folderId: 7, classId: 'PROD', matchBy: 'field', matchColumn: '0', matchField: 'sku' }

const status = (given: Partial<CheckStatus>): CheckStatus => ({
  state: 'running',
  jobRunId: 41,
  processedRows: 0,
  totalRows: null,
  error: null,
  ...given
})

// lets the answers already given reach the hook
const settle = async (): Promise<void> => {
  await act(async () => { await Promise.resolve() })
  await act(async () => { await Promise.resolve() })
}

const nextPoll = async (): Promise<void> => {
  await act(async () => { jest.advanceTimersByTime(CHECK_POLLING_MS) })
  await settle()
}

beforeEach(() => {
  jest.useFakeTimers()
  mockStartCheck.mockResolvedValue({ data: { jobRunId: 41 } })
  mockAbortCheck.mockResolvedValue({ data: undefined })
})

afterEach(() => {
  jest.useRealTimers()
  jest.resetAllMocks()
})

describe('the background check of a file', () => {
  it('starts with the settings, asks every second while it runs and stops once it is done', async () => {
    mockLoadStatus
      .mockResolvedValueOnce({ data: status({ totalRows: null }) })
      .mockResolvedValueOnce({ data: status({ processedRows: 500, totalRows: 2000 }) })
      .mockResolvedValueOnce({ data: status({ state: 'done', processedRows: 2000, totalRows: 2000 }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    expect(result.current.phase).toEqual({ kind: 'starting' })
    expect(mockStartCheck).toHaveBeenCalledWith({ fileId: 'file-1', bundleDataImporterAdHocImportDryRunParameters: parameters })

    await settle()
    expect(mockLoadStatus).toHaveBeenCalledWith({ fileId: 'file-1' })
    expect(result.current.phase).toEqual({ kind: 'running', jobRunId: 41, processedRows: 0, totalRows: null })

    await nextPoll()
    expect(result.current.phase).toEqual({ kind: 'running', jobRunId: 41, processedRows: 500, totalRows: 2000 })

    await nextPoll()
    expect(result.current.phase).toEqual({ kind: 'done' })

    await nextPoll()
    expect(mockLoadStatus).toHaveBeenCalledTimes(3)
  })

  it('tells the server\'s reason when the check failed, and starts it over when asked', async () => {
    mockLoadStatus.mockResolvedValueOnce({ data: status({ state: 'failed', error: 'Column SKU is missing' }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'failed', error: 'Column SKU is missing' })

    mockLoadStatus.mockResolvedValue({ data: status({ state: 'done' }) })
    act(() => { result.current.retry() })
    await settle()

    expect(mockStartCheck).toHaveBeenCalledTimes(2)
    expect(result.current.phase).toEqual({ kind: 'done' })
  })

  it('takes a check cancelled elsewhere as cancelled and stops asking', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({ state: 'cancelled', processedRows: 500, totalRows: 2000 }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    await nextPoll()

    expect(result.current.phase).toEqual({ kind: 'cancelled' })
    expect(mockLoadStatus).toHaveBeenCalledTimes(1)
  })

  it('cancels its job run through the execution engine and stops asking', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({ processedRows: 10, totalRows: 2000 }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.cancel() })
    await settle()
    await nextPoll()

    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 41 })
    expect(result.current.phase).toEqual({ kind: 'cancelled' })
    expect(mockLoadStatus).toHaveBeenCalledTimes(1)
  })

  it('keeps asking when the cancel did not go through', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({ processedRows: 10, totalRows: 2000 }) })
    mockAbortCheck.mockResolvedValue({ error: { status: 500, data: { message: 'boom' } } })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.cancel() })
    await settle()

    expect(mockTrackError).toHaveBeenCalledTimes(1)
    expect(result.current.phase.kind).toBe('running')
  })

  it('says a start the server did not answer in words, and starts again', async () => {
    mockStartCheck.mockResolvedValueOnce({ error: { status: 504, data: '<html>Gateway Timeout</html>' } })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'unreachable', call: 'start', status: 504, message: null })
    expect(mockLoadStatus).not.toHaveBeenCalled()

    mockLoadStatus.mockResolvedValue({ data: status({ state: 'done' }) })
    act(() => { result.current.retry() })
    await settle()

    expect(mockStartCheck).toHaveBeenCalledTimes(2)
    expect(result.current.phase).toEqual({ kind: 'done' })
  })

  it('stops on a status the server did not answer, and asks again without starting over', async () => {
    mockLoadStatus
      .mockResolvedValueOnce({ data: status({}) })
      .mockResolvedValueOnce({ error: { status: 500, data: { message: 'Database gone' } } })
      .mockResolvedValueOnce({ error: { status: 'FETCH_ERROR', error: 'TypeError: Failed to fetch' } })
      .mockResolvedValue({ data: status({ state: 'done' }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    await nextPoll()
    expect(result.current.phase).toEqual({ kind: 'unreachable', call: 'status', status: 500, message: 'Database gone' })

    await nextPoll()
    expect(mockLoadStatus).toHaveBeenCalledTimes(2)

    act(() => { result.current.retry() })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'unreachable', call: 'status', status: null, message: null })

    act(() => { result.current.retry() })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'done' })
    expect(mockStartCheck).toHaveBeenCalledTimes(1)
  })

  it('keeps a finished check of the same settings and checks other settings anew', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({ state: 'done' }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.check('file-1', { ...parameters }) })
    await settle()
    expect(mockStartCheck).toHaveBeenCalledTimes(1)

    act(() => { result.current.check('file-1', { ...parameters, matchField: 'ean' }) })
    await settle()
    expect(mockStartCheck).toHaveBeenCalledTimes(2)
    expect(result.current.phase).toEqual({ kind: 'done' })
  })

  it('checks again once the run refused the check', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({ state: 'done' }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.forget() })
    expect(result.current.phase).toEqual({ kind: 'idle' })

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    expect(mockStartCheck).toHaveBeenCalledTimes(2)
  })

  it('pauses while the preview is left and goes on asking after the same check on return', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({ processedRows: 10, totalRows: 2000 }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.pause() })
    await nextPoll()
    await nextPoll()
    expect(mockLoadStatus).toHaveBeenCalledTimes(1)

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    expect(mockLoadStatus).toHaveBeenCalledTimes(2)
    expect(mockStartCheck).toHaveBeenCalledTimes(1)
  })

  it('ignores the answer to a check a newer one replaced', async () => {
    let answerFirst: (value: unknown) => void = () => {}
    mockStartCheck
      .mockReturnValueOnce(new Promise((resolve) => { answerFirst = resolve }))
      .mockResolvedValueOnce({ data: { jobRunId: 42 } })
    mockLoadStatus.mockResolvedValue({ data: status({ jobRunId: 42, state: 'done' }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    act(() => { result.current.check('file-1', { ...parameters, matchField: 'ean' }) })
    await settle()
    answerFirst({ error: { status: 500 } })
    await settle()

    expect(result.current.phase).toEqual({ kind: 'done' })
  })

  it('stops asking once the dialog is gone', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({}) })
    const { result, unmount } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    unmount()
    await act(async () => { jest.advanceTimersByTime(CHECK_POLLING_MS * 3) })

    expect(mockLoadStatus).toHaveBeenCalledTimes(1)
  })

  it('cancels a check still going when the dialog closes', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({}) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.abandon() })
    await nextPoll()

    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 41 })
    expect(mockLoadStatus).toHaveBeenCalledTimes(1)
  })
})

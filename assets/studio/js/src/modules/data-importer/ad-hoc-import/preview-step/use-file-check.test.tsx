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
import { act, renderHook } from '@testing-library/react'
import { CHECK_POLLING_MS, CHECK_STATUS_RETRIES, type CheckStatus } from './check-state'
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

  it('asks again, each time waiting twice as long, before it says the status did not come', async () => {
    mockLoadStatus
      .mockResolvedValueOnce({ data: status({}) })
      .mockResolvedValueOnce({ error: { status: 500, data: { message: 'Database gone' } } })
      .mockResolvedValueOnce({ error: { status: 'FETCH_ERROR', error: 'TypeError: Failed to fetch' } })
      .mockResolvedValueOnce({ data: status({ processedRows: 10, totalRows: 2000 }) })
      .mockResolvedValue({ data: status({ state: 'done' }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    await nextPoll()
    expect(mockLoadStatus).toHaveBeenCalledTimes(2)
    expect(result.current.phase.kind).toBe('running')

    await act(async () => { jest.advanceTimersByTime(CHECK_POLLING_MS * 2) })
    await settle()
    expect(mockLoadStatus).toHaveBeenCalledTimes(3)
    expect(result.current.phase.kind).toBe('running')

    await act(async () => { jest.advanceTimersByTime(CHECK_POLLING_MS * 4 - 1) })
    expect(mockLoadStatus).toHaveBeenCalledTimes(3)
    await act(async () => { jest.advanceTimersByTime(1) })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'running', jobRunId: 41, processedRows: 10, totalRows: 2000 })

    await nextPoll()
    expect(result.current.phase).toEqual({ kind: 'done' })
  })

  it('stops once the status did not come too often in a row, and asks again without starting over', async () => {
    mockLoadStatus
      .mockResolvedValueOnce({ data: status({}) })
      .mockResolvedValueOnce({ error: { status: 500, data: { message: 'Database gone' } } })
      .mockResolvedValueOnce({ error: { status: 502 } })
      .mockResolvedValueOnce({ error: { status: 503 } })
      .mockResolvedValueOnce({ error: { status: 'FETCH_ERROR', error: 'TypeError: Failed to fetch' } })
      .mockResolvedValue({ data: status({ state: 'done' }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    await nextPoll()
    for (let retry = 1; retry <= CHECK_STATUS_RETRIES; retry++) {
      await act(async () => { jest.advanceTimersByTime(CHECK_POLLING_MS * 2 ** retry) })
      await settle()
    }
    expect(mockLoadStatus).toHaveBeenCalledTimes(2 + CHECK_STATUS_RETRIES)
    expect(result.current.phase).toEqual({ kind: 'unreachable', call: 'status', status: null, message: null })

    await act(async () => { jest.advanceTimersByTime(CHECK_POLLING_MS * 100) })
    expect(mockLoadStatus).toHaveBeenCalledTimes(2 + CHECK_STATUS_RETRIES)

    act(() => { result.current.retry() })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'done' })
    expect(mockStartCheck).toHaveBeenCalledTimes(1)
  })

  it('does not ask again for a status the server refused', async () => {
    mockLoadStatus
      .mockResolvedValueOnce({ data: status({}) })
      .mockResolvedValueOnce({ error: { status: 403, data: { message: 'Not allowed' } } })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    await nextPoll()

    expect(result.current.phase).toEqual({ kind: 'unreachable', call: 'status', status: 403, message: 'Not allowed' })
    await act(async () => { jest.advanceTimersByTime(CHECK_POLLING_MS * 100) })
    expect(mockLoadStatus).toHaveBeenCalledTimes(2)
  })

  it('starts a check the server no longer knows once more, and not over and over', async () => {
    mockLoadStatus.mockResolvedValue({ error: { status: 404, data: { message: 'No check of file file-1 found' } } })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    await settle()

    expect(mockStartCheck).toHaveBeenCalledTimes(2)
    expect(mockLoadStatus).toHaveBeenCalledTimes(2)
    expect(result.current.phase).toEqual({ kind: 'unreachable', call: 'status', status: 404, message: 'No check of file file-1 found' })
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

  it('keeps the answer to a start pending while paused and asks after that check on return', async () => {
    let answer: (value: unknown) => void = () => {}
    mockStartCheck.mockReturnValueOnce(new Promise((resolve) => { answer = resolve }))
    mockLoadStatus.mockResolvedValue({ data: status({ jobRunId: 42, processedRows: 10, totalRows: 2000 }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    act(() => { result.current.pause() })
    await act(async () => { answer({ data: { jobRunId: 42 } }) })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'running', jobRunId: 42, processedRows: 0, totalRows: null })
    expect(mockLoadStatus).not.toHaveBeenCalled()

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    expect(mockStartCheck).toHaveBeenCalledTimes(1)
    expect(mockLoadStatus).toHaveBeenCalledTimes(1)
    expect(result.current.phase).toEqual({ kind: 'running', jobRunId: 42, processedRows: 10, totalRows: 2000 })
  })

  it('does not ask before a start pending on return is answered', async () => {
    let answer: (value: unknown) => void = () => {}
    mockStartCheck.mockReturnValueOnce(new Promise((resolve) => { answer = resolve }))
    mockLoadStatus.mockResolvedValue({ data: status({ jobRunId: 42, state: 'done' }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    act(() => { result.current.pause() })
    act(() => { result.current.check('file-1', parameters) })
    await settle()
    expect(mockLoadStatus).not.toHaveBeenCalled()
    expect(result.current.phase).toEqual({ kind: 'starting' })

    await act(async () => { answer({ data: { jobRunId: 42 } }) })
    await settle()
    expect(mockLoadStatus).toHaveBeenCalledTimes(1)
    expect(result.current.phase).toEqual({ kind: 'done' })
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

  it('cancels a check whose start a newer one replaced before the server answered', async () => {
    let answerFirst: (value: unknown) => void = () => {}
    mockStartCheck
      .mockReturnValueOnce(new Promise((resolve) => { answerFirst = resolve }))
      .mockResolvedValueOnce({ data: { jobRunId: 42 } })
    mockLoadStatus.mockResolvedValue({ data: status({ jobRunId: 42 }) })
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    act(() => { result.current.check('file-1', { ...parameters, matchField: 'ean' }) })
    await settle()
    await act(async () => { answerFirst({ data: { jobRunId: 41 } }) })
    await settle()

    expect(mockAbortCheck).toHaveBeenCalledTimes(1)
    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 41 })
    expect(result.current.phase).toMatchObject({ kind: 'running', jobRunId: 42 })
  })

  it('cancels a check whose start the server answers only after the run refused it', async () => {
    let answer: (value: unknown) => void = () => {}
    mockStartCheck.mockReturnValueOnce(new Promise((resolve) => { answer = resolve }))
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    act(() => { result.current.forget() })
    await act(async () => { answer({ data: { jobRunId: 43 } }) })
    await settle()

    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 43 })
    expect(result.current.phase).toEqual({ kind: 'idle' })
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
    const { result, unmount } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.abandon() })
    await nextPoll()
    unmount()

    expect(mockAbortCheck).toHaveBeenCalledTimes(1)
    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 41 })
    expect(mockLoadStatus).toHaveBeenCalledTimes(1)
  })

  it('cancels a check whose start the server answers only after the dialog closed', async () => {
    let answer: (value: unknown) => void = () => {}
    mockStartCheck.mockReturnValueOnce(new Promise((resolve) => { answer = resolve }))
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    act(() => { result.current.abandon() })
    expect(mockAbortCheck).not.toHaveBeenCalled()

    await act(async () => { answer({ data: { jobRunId: 43 } }) })
    await settle()

    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 43 })
    expect(mockLoadStatus).not.toHaveBeenCalled()
  })

  it('cancels a check still going when the dialog is gone without closing', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({}) })
    const { result, unmount } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    unmount()

    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 41 })
  })

  it('cancels nothing once the check is done', async () => {
    mockLoadStatus.mockResolvedValue({ data: status({ state: 'done' }) })
    const { result, unmount } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.abandon() })
    unmount()

    expect(mockAbortCheck).not.toHaveBeenCalled()
  })

  it('takes no late answer to a cancel for a check that ended meanwhile', async () => {
    let answerCancel: (value: unknown) => void = () => {}
    mockLoadStatus
      .mockResolvedValueOnce({ data: status({ processedRows: 10, totalRows: 2000 }) })
      .mockResolvedValue({ data: status({ state: 'done' }) })
    mockAbortCheck.mockReturnValueOnce(new Promise((resolve) => { answerCancel = resolve }))
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.cancel() })
    await nextPoll()
    expect(result.current.phase).toEqual({ kind: 'done' })

    await act(async () => { answerCancel({ data: undefined }) })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'done' })
  })

  it('takes no late answer to a cancel for a check a newer one replaced', async () => {
    let answerCancel: (value: unknown) => void = () => {}
    mockLoadStatus
      .mockResolvedValueOnce({ data: status({ processedRows: 10, totalRows: 2000 }) })
      .mockResolvedValue({ data: status({ jobRunId: 42, processedRows: 5, totalRows: 2000 }) })
    mockStartCheck
      .mockResolvedValueOnce({ data: { jobRunId: 41 } })
      .mockResolvedValueOnce({ data: { jobRunId: 42 } })
    mockAbortCheck.mockReturnValueOnce(new Promise((resolve) => { answerCancel = resolve }))
    const { result } = renderHook(() => useFileCheck())

    act(() => { result.current.check('file-1', parameters) })
    await settle()
    act(() => { result.current.cancel() })
    act(() => { result.current.check('file-1', { ...parameters, matchField: 'ean' }) })
    await settle()

    await act(async () => { answerCancel({ data: undefined }) })
    await settle()
    expect(result.current.phase).toEqual({ kind: 'running', jobRunId: 42, processedRows: 5, totalRows: 2000 })

    await nextPoll()
    expect(mockLoadStatus).toHaveBeenCalledTimes(3)
  })
})

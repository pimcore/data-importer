/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import {
  type BundleDataImporterAdHocImportCheckStatusResponse,
  type BundleDataImporterAdHocImportCheckSummaryResponse
} from '../../data-importer-api-slice.gen'
import { type ErrorMode } from './preview-state'

export type CheckStatus = BundleDataImporterAdHocImportCheckStatusResponse
export type CheckSummary = BundleDataImporterAdHocImportCheckSummaryResponse

export const CHECK_POLLING_MS = 1000
// a status that did not come is asked again this often, each time after twice the wait before, until the dialog says so
export const CHECK_STATUS_RETRIES = 3

// which call did not answer: a failed start starts again, a failed status is asked again
export type CheckCall = 'start' | 'status'

/**
 * Where the background check of the file stands, as far as the dialog knows.
 */
export type CheckPhase =
  | { kind: 'idle' }
  | { kind: 'starting' }
  | { kind: 'running', jobRunId: number | null, processedRows: number, totalRows: number | null }
  | { kind: 'done' }
  | { kind: 'failed', error: string | null }
  | { kind: 'cancelled' }
  | { kind: 'unreachable', call: CheckCall, status: number | null, message: string | null }

// what RTK Query gives for a request that failed: an HTTP status with the body, or a string such as FETCH_ERROR
export interface RequestError {
  status: number | string
  data?: unknown
}

export const phaseOfStatus = (status: CheckStatus): CheckPhase => {
  switch (status.state) {
    case 'done':
      return { kind: 'done' }
    case 'failed':
      return { kind: 'failed', error: status.error }
    case 'cancelled':
      return { kind: 'cancelled' }
    default:
      return {
        kind: 'running',
        jobRunId: status.jobRunId,
        processedRows: status.processedRows,
        totalRows: status.totalRows
      }
  }
}

/**
 * Studio answers an error with its message; a gateway or a lost connection answers none.
 */
export const messageOf = (error: RequestError): string | null => {
  const { data } = error
  if (typeof data === 'object' && data !== null && 'message' in data && typeof data.message === 'string' && data.message !== '') {
    return data.message
  }

  return null
}

export const statusCodeOf = (error: RequestError): number | null => typeof error.status === 'number' ? error.status : null

// the server said no to the request itself: asking the same again cannot help
export const isRefusal = (status: number | null): boolean => status !== null && status >= 400 && status < 500 && status !== 408 && status !== 429

export const phaseOfError = (error: RequestError, call: CheckCall): CheckPhase => ({
  kind: 'unreachable',
  call,
  status: statusCodeOf(error),
  message: messageOf(error)
})

export const isRunning = (phase: CheckPhase): boolean => phase.kind === 'starting' || phase.kind === 'running'

// null while the check has not counted the rows yet
export const checkPercent = (phase: CheckPhase): number | null => {
  if (phase.kind !== 'running' || phase.totalRows === null) {
    return null
  }
  if (phase.totalRows === 0) {
    return 100
  }

  return Math.min(100, Math.floor(phase.processedRows * 100 / phase.totalRows))
}

// the import takes what the finished check counted for the error mode chosen
export const importCountOf = (phase: CheckPhase, summary: CheckSummary | undefined, mode: ErrorMode): number =>
  phase.kind === 'done' && summary !== undefined ? summary.counts[mode].imported : 0

// a check stands for the settings it was started with; any other settings need a check of their own
export const sameSettings = (one: unknown, other: unknown): boolean => JSON.stringify(one) === JSON.stringify(other)

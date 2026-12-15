/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { checkPercent, importCountOf, isRunning, phaseOfError, phaseOfStatus, sameSettings, type CheckSummary } from './check-state'

const summary: CheckSummary = {
  matchColumn: 'SKU',
  newObjectsFolder: '/Products',
  fields: [],
  rowCount: 10,
  withErrors: 3,
  counts: {
    skip: { updated: 4, created: 3, imported: 7, skipped: 3 },
    values: { updated: 5, created: 4, imported: 9, skipped: 1 }
  }
}

describe('the state of a check', () => {
  it('follows what the server says of it', () => {
    expect(phaseOfStatus({ state: 'running', jobRunId: 4, processedRows: 500, totalRows: 2000, error: null }))
      .toEqual({ kind: 'running', jobRunId: 4, processedRows: 500, totalRows: 2000 })
    expect(phaseOfStatus({ state: 'done', jobRunId: 4, processedRows: 2000, totalRows: 2000, error: null })).toEqual({ kind: 'done' })
    expect(phaseOfStatus({ state: 'failed', jobRunId: 4, processedRows: 0, totalRows: null, error: 'Sheet gone' }))
      .toEqual({ kind: 'failed', error: 'Sheet gone' })
    expect(phaseOfStatus({ state: 'cancelled', jobRunId: 4, processedRows: 10, totalRows: 20, error: null })).toEqual({ kind: 'cancelled' })
  })

  it('takes Studio\'s message of an error, and none from a gateway or a lost connection', () => {
    expect(phaseOfError({ status: 422, data: { message: 'check it again' } }, 'start'))
      .toEqual({ kind: 'unreachable', call: 'start', status: 422, message: 'check it again' })
    expect(phaseOfError({ status: 504, data: '<html>Gateway Timeout</html>' }, 'status'))
      .toEqual({ kind: 'unreachable', call: 'status', status: 504, message: null })
    expect(phaseOfError({ status: 'FETCH_ERROR' }, 'status'))
      .toEqual({ kind: 'unreachable', call: 'status', status: null, message: null })
  })

  it('has no share done before the rows are counted', () => {
    expect(checkPercent({ kind: 'running', jobRunId: 1, processedRows: 0, totalRows: null })).toBeNull()
    expect(checkPercent({ kind: 'running', jobRunId: 1, processedRows: 500, totalRows: 2000 })).toBe(25)
    expect(checkPercent({ kind: 'running', jobRunId: 1, processedRows: 0, totalRows: 0 })).toBe(100)
    expect(checkPercent({ kind: 'starting' })).toBeNull()
  })

  it('imports nothing before the check is done, then what it counted for the error mode', () => {
    expect(importCountOf({ kind: 'running', jobRunId: 1, processedRows: 5, totalRows: 10 }, summary, 'skip')).toBe(0)
    expect(importCountOf({ kind: 'done' }, undefined, 'skip')).toBe(0)
    expect(importCountOf({ kind: 'done' }, summary, 'skip')).toBe(7)
    expect(importCountOf({ kind: 'done' }, summary, 'values')).toBe(9)
  })

  it('runs while starting or running only', () => {
    expect([{ kind: 'starting' } as const, { kind: 'done' } as const, { kind: 'cancelled' } as const].map(isRunning)).toEqual([true, false, false])
  })

  it('compares settings by what they say', () => {
    expect(sameSettings({ classId: 'PROD', columns: [{ column: 'A' }] }, { classId: 'PROD', columns: [{ column: 'A' }] })).toBe(true)
    expect(sameSettings({ classId: 'PROD' }, { classId: 'CAR' })).toBe(false)
  })
})

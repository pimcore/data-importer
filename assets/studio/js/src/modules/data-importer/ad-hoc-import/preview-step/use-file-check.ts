/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { useEffect, useRef, useState } from 'react'
import { ApiError, trackError } from '@pimcore/studio-ui-bundle/modules/app'
import {
  useAdHocImportAbortCheckMutation,
  useBundleDataImporterAdHocImportStartCheckMutation,
  useLazyBundleDataImporterAdHocImportLoadCheckStatusQuery
} from '../../data-importer-api-slice-enhanced'
import {
  CHECK_POLLING_MS,
  CHECK_STATUS_RETRIES,
  isRefusal,
  isRunning,
  phaseOfError,
  phaseOfStatus,
  sameSettings,
  statusCodeOf,
  type CheckPhase,
  type RequestError
} from './check-state'
import { type DryRunParameters } from './preview-state'

interface Checked {
  fileId: string
  parameters: DryRunParameters
}

export interface FileCheck {
  phase: CheckPhase
  // checks the file with these settings, unless a check of them is done or still going
  check: (fileId: string, parameters: DryRunParameters) => void
  // starts the last check over, or asks for its state again where only that went wrong
  retry: () => void
  cancel: () => void
  // stops asking while the preview is not shown; a check still going goes on
  pause: () => void
  // the run refused the check: the next visit of the preview checks again
  forget: () => void
  // the dialog closes: a check still going is of no use any more
  abandon: () => void
}

// a start waiting for the server's answer
interface PendingStart {
  // the dialog closed, or the check was forgotten or replaced meanwhile: the check it starts is of no use
  dropped: boolean
}

export const useFileCheck = (): FileCheck => {
  const [phase, setPhase] = useState<CheckPhase>({ kind: 'idle' })
  const [startCheck] = useBundleDataImporterAdHocImportStartCheckMutation()
  const [loadStatus] = useLazyBundleDataImporterAdHocImportLoadCheckStatusQuery()
  const [abortCheck] = useAdHocImportAbortCheckMutation()

  const phaseRef = useRef(phase)
  const checked = useRef<Checked | null>(null)
  const jobRunId = useRef<number | null>(null)
  // only the answers to the latest check count; a pause does not change it
  const generation = useRef(0)
  // only the status answers of the latest round of asking count
  const round = useRef(0)
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null)
  const pendingStart = useRef<PendingStart | null>(null)
  const paused = useRef(false)
  // status answers missed in a row
  const failures = useRef(0)
  // a check the server no longer knows is started once more, not over and over
  const restarted = useRef(false)

  const changePhase = (next: CheckPhase): void => {
    phaseRef.current = next
    setPhase(next)
  }

  const stopPolling = (): number => {
    if (timer.current !== null) {
      clearTimeout(timer.current)
      timer.current = null
    }

    return ++round.current
  }

  const later = (fileId: string, current: number, wait: number): void => {
    timer.current = setTimeout(() => { poll(fileId, current) }, wait)
  }

  const statusFailed = (fileId: string, current: number, error: RequestError): void => {
    const status = statusCodeOf(error)
    const known = checked.current
    if (status === 404 && known !== null && !restarted.current) {
      restarted.current = true
      start(known.fileId, known.parameters)
      return
    }
    if (!isRefusal(status) && failures.current < CHECK_STATUS_RETRIES) {
      failures.current += 1
      later(fileId, current, CHECK_POLLING_MS * 2 ** failures.current)
      return
    }

    failures.current = 0
    changePhase(phaseOfError(error, 'status'))
  }

  const poll = (fileId: string, current: number): void => {
    void loadStatus({ fileId }).then((result) => {
      if (current !== round.current) {
        return
      }
      if (result.error !== undefined || result.data === undefined) {
        statusFailed(fileId, current, (result.error ?? { status: 'FETCH_ERROR' }) as RequestError)
        return
      }

      failures.current = 0
      jobRunId.current = result.data.jobRunId ?? jobRunId.current
      const next = phaseOfStatus(result.data)
      changePhase(next)
      if (next.kind === 'running') {
        later(fileId, current, CHECK_POLLING_MS)
      }
    })
  }

  // a start still waiting for its answer: the check it starts is of no use any more
  const dropPendingStart = (): void => {
    if (pendingStart.current !== null) {
      pendingStart.current.dropped = true
      pendingStart.current = null
    }
  }

  const start = (fileId: string, parameters: DryRunParameters): void => {
    stopPolling()
    dropPendingStart()
    const current = ++generation.current
    checked.current = { fileId, parameters }
    jobRunId.current = null
    failures.current = 0
    const pending: PendingStart = { dropped: false }
    pendingStart.current = pending
    changePhase({ kind: 'starting' })

    void startCheck({ fileId, bundleDataImporterAdHocImportDryRunParameters: parameters }).then((result) => {
      const failed = 'error' in result && result.error !== undefined
      if (pending.dropped && !failed) {
        void abortCheck({ jobRunId: result.data.jobRunId })
        return
      }
      if (current !== generation.current) {
        return
      }
      pendingStart.current = null
      if (failed) {
        changePhase(phaseOfError(result.error as RequestError, 'start'))
        return
      }

      jobRunId.current = result.data.jobRunId
      changePhase({ kind: 'running', jobRunId: result.data.jobRunId, processedRows: 0, totalRows: null })
      if (!paused.current) {
        poll(fileId, stopPolling())
      }
    })
  }

  const check = (fileId: string, parameters: DryRunParameters): void => {
    paused.current = false
    const known = checked.current
    const same = known !== null && known.fileId === fileId && sameSettings(known.parameters, parameters)
    const { kind } = phaseRef.current
    // a start still waiting goes on asking once it is answered
    if (same && (kind === 'done' || kind === 'starting')) {
      return
    }
    if (same && kind === 'running') {
      failures.current = 0
      poll(fileId, stopPolling())
      return
    }

    restarted.current = false
    start(fileId, parameters)
  }

  const retry = (): void => {
    const known = checked.current
    if (known === null) {
      return
    }
    paused.current = false
    restarted.current = false
    const current = phaseRef.current
    if (current.kind === 'unreachable' && current.call === 'status') {
      poll(known.fileId, stopPolling())
      return
    }

    start(known.fileId, known.parameters)
  }

  const cancel = (): void => {
    const id = jobRunId.current
    if (id === null) {
      return
    }
    const current = generation.current

    void abortCheck({ jobRunId: id }).then((result) => {
      if ('error' in result && result.error !== undefined) {
        trackError(new ApiError(result.error))
        return
      }
      // a newer check, or the check's end, came first
      if (current !== generation.current || !isRunning(phaseRef.current)) {
        return
      }

      stopPolling()
      changePhase({ kind: 'cancelled' })
    })
  }

  const pause = (): void => {
    paused.current = true
    stopPolling()
  }

  const forget = (): void => {
    stopPolling()
    generation.current += 1
    dropPendingStart()
    checked.current = null
    jobRunId.current = null
    changePhase({ kind: 'idle' })
  }

  // a check still going is aborted, even one whose start the server has not answered yet
  const drop = (): void => {
    const going = isRunning(phaseRef.current)
    stopPolling()
    generation.current += 1
    if (pendingStart.current !== null) {
      dropPendingStart()
    } else if (going && jobRunId.current !== null) {
      void abortCheck({ jobRunId: jobRunId.current })
    }
    checked.current = null
    jobRunId.current = null
  }

  const abandon = (): void => {
    drop()
    changePhase({ kind: 'idle' })
  }

  // nothing of the check outlives the dialog
  useEffect(() => () => { drop() }, [])

  return { phase, check, retry, cancel, pause, forget, abandon }
}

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
import { CHECK_POLLING_MS, phaseOfError, phaseOfStatus, sameSettings, type CheckPhase, type RequestError } from './check-state'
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

export const useFileCheck = (): FileCheck => {
  const [phase, setPhaseState] = useState<CheckPhase>({ kind: 'idle' })
  const [startCheck] = useBundleDataImporterAdHocImportStartCheckMutation()
  const [loadStatus] = useLazyBundleDataImporterAdHocImportLoadCheckStatusQuery()
  const [abortCheck] = useAdHocImportAbortCheckMutation()

  const phaseRef = useRef(phase)
  const checked = useRef<Checked | null>(null)
  const jobRunId = useRef<number | null>(null)
  // only the answers to the latest start or poll count
  const generation = useRef(0)
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null)

  const setPhase = (next: CheckPhase): void => {
    phaseRef.current = next
    setPhaseState(next)
  }

  const stopPolling = (): number => {
    if (timer.current !== null) {
      clearTimeout(timer.current)
      timer.current = null
    }

    return ++generation.current
  }

  const poll = (fileId: string, current: number): void => {
    void loadStatus({ fileId }).then((result) => {
      if (current !== generation.current) {
        return
      }
      if (result.error !== undefined || result.data === undefined) {
        setPhase(phaseOfError((result.error ?? { status: 'FETCH_ERROR' }) as RequestError, 'status'))
        return
      }

      jobRunId.current = result.data.jobRunId ?? jobRunId.current
      const next = phaseOfStatus(result.data)
      setPhase(next)
      if (next.kind === 'running') {
        timer.current = setTimeout(() => { poll(fileId, current) }, CHECK_POLLING_MS)
      }
    })
  }

  const start = (fileId: string, parameters: DryRunParameters): void => {
    const current = stopPolling()
    checked.current = { fileId, parameters }
    jobRunId.current = null
    setPhase({ kind: 'starting' })

    void startCheck({ fileId, bundleDataImporterAdHocImportDryRunParameters: parameters }).then((result) => {
      if (current !== generation.current) {
        return
      }
      if ('error' in result && result.error !== undefined) {
        setPhase(phaseOfError(result.error as RequestError, 'start'))
        return
      }

      jobRunId.current = result.data.jobRunId
      setPhase({ kind: 'running', jobRunId: result.data.jobRunId, processedRows: 0, totalRows: null })
      poll(fileId, current)
    })
  }

  const check = (fileId: string, parameters: DryRunParameters): void => {
    const known = checked.current
    const same = known !== null && known.fileId === fileId && sameSettings(known.parameters, parameters)
    const { kind } = phaseRef.current
    if (same && kind === 'done') {
      return
    }
    if (same && (kind === 'running' || kind === 'starting')) {
      poll(fileId, stopPolling())
      return
    }

    start(fileId, parameters)
  }

  const retry = (): void => {
    const known = checked.current
    if (known === null) {
      return
    }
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

    void abortCheck({ jobRunId: id }).then((result) => {
      if ('error' in result && result.error !== undefined) {
        trackError(new ApiError(result.error))
        return
      }

      stopPolling()
      setPhase({ kind: 'cancelled' })
    })
  }

  const forget = (): void => {
    stopPolling()
    checked.current = null
    setPhase({ kind: 'idle' })
  }

  const abandon = (): void => {
    const running = phaseRef.current.kind === 'running' || phaseRef.current.kind === 'starting'
    stopPolling()
    if (running && jobRunId.current !== null) {
      void abortCheck({ jobRunId: jobRunId.current })
    }
  }

  // no polling outlives the dialog
  useEffect(() => () => { stopPolling() }, [])

  return { phase, check, retry, cancel, pause: stopPolling, forget, abandon }
}

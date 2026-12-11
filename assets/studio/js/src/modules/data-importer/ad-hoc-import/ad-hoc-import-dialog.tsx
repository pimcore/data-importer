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
import React, { useEffect, useMemo, useRef, useState } from 'react'
import { createStyles, useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Modal } from '@pimcore/studio-ui-bundle/components'
import { ApiError, GeneralError, trackError } from '@pimcore/studio-ui-bundle/modules/app'
import { useWidgetManager } from '@pimcore/studio-ui-bundle/modules/widget-manager'
import {
  useBundleDataImporterAdHocImportDeleteFileMutation,
  useBundleDataImporterAdHocImportDiscardRunMutation,
  useBundleDataImporterAdHocImportInspectFileMutation,
  useBundleDataImporterAdHocImportListWaitingRunsQuery,
  useBundleDataImporterAdHocImportLoadCheckSummaryQuery,
  useBundleDataImporterAdHocImportLoadMappingMutation,
  useBundleDataImporterAdHocImportLoadRunQuery,
  useBundleDataImporterAdHocImportMergeLeavingOutMutation,
  useBundleDataImporterAdHocImportStartRunMutation,
  useBundleDataImporterAdHocImportWithdrawRunMutation
} from '../data-importer-api-slice-enhanced'
import { type BundleDataImporterAdHocImportFileSettings } from '../data-importer-api-slice.gen'
import { type AdHocImportTarget } from './dialog-store'
import { settingsOf } from './file-step/file-settings'
import { FileStep } from './file-step/file-step'
import {
  canContinue,
  hasAcceptedExtension,
  initialObjects,
  keepMatchColumn,
  refusedForFormat,
  type FilePhase,
  type InspectedFile,
  type ObjectsSettings
} from './file-step/file-step-state'
import { UploadAborted, UploadFailed, uploadFile, type RunningUpload } from './file-step/upload-file'
import { canContinueMapping, createMapping, mappingBasis, rowCounts, withSamples, type Mapping, type MappingField } from './mapping-step/mapping-state'
import { withLanguages } from './mapping-step/mapping-choices'
import { MappingStep } from './mapping-step/mapping-step'
import { findConfiguration } from './mapping-step/configuration-state'
import { transformationSourceOf } from './mapping-step/transformations-editor'
import { useConfigurationMapping } from './mapping-step/use-import-configurations'
import { dryRunParameters, type DryRunParameters, type ErrorMode } from './preview-step/preview-state'
import { PreviewStep } from './preview-step/preview-step'
import { importCountOf, messageOf, statusCodeOf, type RequestError } from './preview-step/check-state'
import { CheckProblem } from './preview-step/check-problem'
import { CheckRunning } from './preview-step/check-running'
import { useFileCheck } from './preview-step/use-file-check'
import { isDone, isSettled, type ObjectsKind } from './import-step/import-state'
import { ImportStep } from './import-step/import-step'
import { importObjectsTab } from './import-objects/open-import-objects'
import { useLanguages } from './mapping-step/use-languages'
import { ImportFooter, PreviewFooter, StepFooter } from './dialog-footers'
import { DialogSteps, STEPS } from './dialog-steps'
import { BOLD } from './dialog-layout'

const DIALOG_WIDTH = 1160
// close to the top, so the whole dialog with its footer fits a small screen
const DIALOG_TOP = 20
// what the dialog takes beside a step: its margins, header, steps and footer
const STEP_OFFSET = 240

const useStyles = createStyles(({ token, css }) => ({
  // Studio's Modal sets its title in 900
  dialog: css`
    .ant-modal-content .ant-modal-header .ant-modal-title {
      font-weight: ${BOLD};
    }
  `,
  // the file step scrolls under the steps, so the footer stays in view
  fileStep: css`
    max-height: calc(100vh - ${STEP_OFFSET}px);
    overflow-y: auto;
  `,
  // a refusal of the run stands above the preview it concerns
  preview: css`
    display: flex;
    flex-direction: column;
    gap: ${token.marginSM}px;
  `,
  // the mapping step's table takes the height left and scrolls itself, so the footer stays in view
  mappingStep: css`
    display: flex;
    flex-direction: column;
    max-height: calc(100vh - ${STEP_OFFSET}px);
  `
}))

const IMPORT_STEP = 3
const RUN_POLLING_MS = 1000

const titlePath = ({ folderPath, folderLabel }: AdHocImportTarget): string => {
  const path = folderPath.split('/').filter((part) => part !== '').join(' / ')

  return path === '' ? folderLabel : path
}

export interface AdHocImportDialogProps {
  target: AdHocImportTarget
  onClose: () => void
}

export const AdHocImportDialog = ({ target, onClose }: AdHocImportDialogProps): React.JSX.Element => {
  const { t } = useTranslation()
  const { styles } = useStyles()
  const languages = useLanguages()
  const [phase, setPhase] = useState<FilePhase>({ kind: 'empty' })
  const [objects, setObjects] = useState<ObjectsSettings>(initialObjects)
  const [step, setStep] = useState(0)
  const [isInspecting, setIsInspecting] = useState(false)
  const [mapping, setMapping] = useState<Mapping | null>(null)
  const [fields, setFields] = useState<MappingField[]>([])
  const [isLoadingMapping, setIsLoadingMapping] = useState(false)
  // why the run did not start on the check, as when the settings changed since
  const [runRefusal, setRunRefusal] = useState<{ message: string | null } | null>(null)
  const [errorMode, setErrorMode] = useState<ErrorMode>('skip')
  // the file of the run started, once the server has answered
  const [runFileId, setRunFileId] = useState<string | null>(null)
  // stops asking once the run has ended or waits for a decision; the last answer stays
  const [runPolling, setRunPolling] = useState(RUN_POLLING_MS)
  // the file of an import into this folder that waited for a decision when the dialog opened
  const [waitingFile, setWaitingFile] = useState<string | undefined>(undefined)
  const [isDeciding, setIsDeciding] = useState(false)

  const [inspectFile] = useBundleDataImporterAdHocImportInspectFileMutation()
  const [deleteFile] = useBundleDataImporterAdHocImportDeleteFileMutation()
  const [loadMapping] = useBundleDataImporterAdHocImportLoadMappingMutation()
  const fileCheck = useFileCheck()
  const [startRun] = useBundleDataImporterAdHocImportStartRunMutation()
  const [discardRun] = useBundleDataImporterAdHocImportDiscardRunMutation()
  const [mergeLeavingOut] = useBundleDataImporterAdHocImportMergeLeavingOutMutation()
  const [withdrawRun] = useBundleDataImporterAdHocImportWithdrawRunMutation()
  const { openMainWidget } = useWidgetManager()
  const { data: run, fulfilledTimeStamp: runAnsweredAt, refetch: refetchRun } = useBundleDataImporterAdHocImportLoadRunQuery(
    { fileId: runFileId ?? '' },
    { skip: runFileId === null, pollingInterval: runPolling }
  )
  // asked anew on every open: a list cached from an earlier open may name an import decided since
  const { data: waitingRuns, isFetching: isFetchingWaitingRuns } = useBundleDataImporterAdHocImportListWaitingRunsQuery(
    { folderId: target.folderId },
    { refetchOnMountOrArgChange: true }
  )
  const configurationMapping = useConfigurationMapping(phase.kind === 'inspected' ? phase.inspected : undefined)
  const checkedFileId = phase.kind === 'inspected' ? phase.inspected.fileId ?? null : null
  // asked anew for every finished check: the counts of one before must not show, hence currentData
  const { currentData: checkSummary, error: checkSummaryError, refetch: refetchCheckSummary } = useBundleDataImporterAdHocImportLoadCheckSummaryQuery(
    { fileId: checkedFileId ?? '' },
    { skip: checkedFileId === null || fileCheck.phase.kind !== 'done', refetchOnMountOrArgChange: true }
  )

  const upload = useRef<RunningUpload | null>(null)
  // only the answer to the latest settings counts
  const latestInspection = useRef(0)
  // a change made while an answer is pending builds on what was asked for, not on the last answer
  const requestedSettings = useRef<BundleDataImporterAdHocImportFileSettings | null>(null)
  // only the mapping asked for last counts
  const latestMapping = useRef(0)

  const deleteStoredFile = (): void => {
    if (phase.kind === 'inspected' && phase.inspected.fileId !== undefined && phase.inspected.fileId !== null) {
      void deleteFile({ fileId: phase.inspected.fileId }).then((result) => {
        if ('error' in result && result.error !== undefined) {
          trackError(new ApiError(result.error))
        }
      })
    }
  }

  const reset = (): void => {
    upload.current?.abort()
    upload.current = null
    latestInspection.current += 1
    requestedSettings.current = null
    setIsInspecting(false)
    setPhase({ kind: 'empty' })
  }

  const onFile = (file: File): void => {
    const info = { name: file.name, size: file.size }

    // another file's column at the same position would be another column
    setObjects((current) => ({ ...current, matchColumn: undefined }))

    if (!hasAcceptedExtension(file.name)) {
      setPhase({ kind: 'inspected', file: info, inspected: refusedForFormat() })
      return
    }

    setPhase({ kind: 'uploading', file: info, loaded: 0, total: file.size })

    const running = uploadFile(file, target.folderId, (loaded, total) => {
      setPhase((current) => current.kind === 'uploading' ? { ...current, loaded, total } : current)
    })
    upload.current = running

    running.result.then((inspected) => {
      if (upload.current !== running) {
        return
      }
      upload.current = null
      setPhase({ kind: 'inspected', file: info, inspected })
    }).catch((error: unknown) => {
      if (error instanceof UploadAborted) {
        return
      }
      if (upload.current === running) {
        upload.current = null
        setPhase({ kind: 'empty' })
      }
      trackError(error instanceof UploadFailed && error.data !== null
        ? new ApiError({ status: 500, data: error.data })
        : new GeneralError('The file could not be uploaded'))
    })
  }

  const onSettingsChange = (changed: Partial<BundleDataImporterAdHocImportFileSettings>): void => {
    if (phase.kind !== 'inspected' || phase.inspected.fileId === undefined || phase.inspected.fileId === null) {
      return
    }

    const before = phase.inspected
    const settings = { ...(requestedSettings.current ?? settingsOf(before)), ...changed }
    requestedSettings.current = settings

    const inspection = ++latestInspection.current
    setIsInspecting(true)

    void inspectFile({ fileId: phase.inspected.fileId, bundleDataImporterAdHocImportFileSettings: settings }).then((result) => {
      if (inspection !== latestInspection.current) {
        return
      }
      requestedSettings.current = null
      setIsInspecting(false)

      if ('error' in result && result.error !== undefined) {
        trackError(new ApiError(result.error))
        if ('status' in result.error && result.error.status === 404) {
          // the file is gone: start over
          setPhase({ kind: 'empty' })
          return
        }
        // the file may well be there: it stays, with the settings last read, and a new object brings back what is typed
        setPhase((current) => current.kind === 'inspected' ? { ...current, inspected: { ...current.inspected } } : current)
        return
      }

      const inspected = result.data
      setObjects((current) => keepMatchColumn(current, before, inspected))
      setPhase((current) => current.kind === 'inspected' ? { ...current, inspected } : current)
    })
  }

  // a mapping stays while the file, the class and what to match by stay
  const toMapping = (): void => {
    setStep(1)

    if (phase.kind !== 'inspected' || objects.classId === undefined) {
      return
    }
    const { inspected } = phase
    if (mapping?.basis === mappingBasis(inspected, objects)) {
      setMapping(withSamples(mapping, inspected))
      return
    }

    const request = ++latestMapping.current
    setMapping(null)
    setIsLoadingMapping(true)

    void loadMapping({
      bundleDataImporterMappingSuggestionParameters: {
        classId: objects.classId,
        columns: inspected.columns.map(({ dataIndex, label }) => ({ index: dataIndex, label }))
      }
    }).then((result) => {
      if (request !== latestMapping.current) {
        return
      }
      setIsLoadingMapping(false)

      if ('error' in result && result.error !== undefined) {
        trackError(new ApiError(result.error))
        return
      }

      setFields(result.data.fields)
      setMapping(withLanguages(createMapping(inspected, objects, result.data), result.data.fields, languages))
    })
  }

  const inspectedFileId = (): string | null => phase.kind === 'inspected' ? phase.inspected.fileId ?? null : null

  const parametersOfFile = (inspected: InspectedFile): DryRunParameters => dryRunParameters({
    target,
    inspected,
    objects,
    mapWith: configurationMapping.mapWith,
    configuration: findConfiguration(configurationMapping.choice.configurations, configurationMapping.choice.chosen),
    mapping
  })

  // the server queues the rows of the file's finished check; the dialog can be closed from now on
  const toImport = (): void => {
    const fileId = inspectedFileId()
    if (phase.kind !== 'inspected' || fileId === null) {
      return
    }

    setStep(IMPORT_STEP)
    void startRun({
      fileId,
      bundleDataImporterAdHocImportRunParameters: {
        settings: parametersOfFile(phase.inspected),
        errorMode,
        fileName: phase.file.name
      }
    }).then((result) => {
      if ('error' in result && result.error !== undefined) {
        setStep(2)
        // the server holds no finished check of these settings: said beside the preview, with a new check at hand
        if ('status' in result.error && result.error.status === 422) {
          setRunRefusal({ message: messageOf(result.error as RequestError) })
          return
        }
        trackError(new ApiError(result.error))
        return
      }

      setRunFileId(fileId)
    })
  }

  // every row of the file is checked in the background as the mapping stands now; nothing is written
  const toPreview = (): void => {
    setStep(2)
    setRunRefusal(null)
    if (phase.kind !== 'inspected' || phase.inspected.fileId === undefined || phase.inspected.fileId === null) {
      return
    }

    fileCheck.check(phase.inspected.fileId, parametersOfFile(phase.inspected))
  }

  const checkAgain = (): void => {
    fileCheck.forget()
    toPreview()
  }

  const importCount = importCountOf(fileCheck.phase, checkSummary, errorMode)

  const transformationSource = useMemo(() => transformationSourceOf(phase, objects.classId), [phase, objects.classId])

  const canMapOn = (): boolean => configurationMapping.mapWith === 'configuration'
    ? configurationMapping.canContinue
    : mapping !== null && canContinueMapping(mapping)

  const canGoOn = step === 0
    ? !isInspecting && canContinue(phase, objects)
    : canMapOn()

  const onRemoveFile = (): void => {
    deleteStoredFile()
    reset()
  }

  const back = (): void => {
    // a check still going goes on; it is asked after again once the preview is back
    fileCheck.pause()
    setStep(step - 1)
  }

  // the server no longer has the file: only a new upload helps
  const startOver = (): void => {
    fileCheck.forget()
    reset()
    setStep(0)
  }

  const close = (): void => {
    if (step === IMPORT_STEP) {
      // a running import goes on, with its file; once it has ended, nothing of it is needed any more
      if (runFileId !== null && isDone(run)) {
        void discardRun({ fileId: runFileId }).then((result) => {
          if ('error' in result && result.error !== undefined) {
            trackError(new ApiError(result.error))
          }
        })
      }
      onClose()
      return
    }

    fileCheck.abandon()
    deleteStoredFile()
    reset()
    onClose()
  }

  // the run stays for the list, so the dialog closes without forgetting it; the server's temporary store drops it in a week
  const showList = (kind: ObjectsKind): void => {
    if (runFileId === null || !isDone(run)) {
      return
    }
    openMainWidget(importObjectsTab(runFileId, run, kind, t('data-importer.ad-hoc-import.saved-objects.title', {
      file: run.fileName,
      interpolation: { escapeValue: false }
    })))
    onClose()
  }

  // the server answers the run as its merge starts; the dialog follows it from there
  const mergeWithoutFailed = (): void => {
    if (runFileId === null) {
      return
    }

    setIsDeciding(true)
    void mergeLeavingOut({ fileId: runFileId }).then((result) => {
      setIsDeciding(false)
      if ('error' in result && result.error !== undefined) {
        trackError(new ApiError(result.error))
        return
      }

      setRunPolling(RUN_POLLING_MS)
      void refetchRun()
    })
  }

  // the branch goes, the file stays: the next import opens a branch of its own
  const backToMapping = (): void => {
    if (runFileId === null) {
      return
    }

    setIsDeciding(true)
    void withdrawRun({ fileId: runFileId }).then((result) => {
      setIsDeciding(false)
      if ('error' in result && result.error !== undefined) {
        trackError(new ApiError(result.error))
        return
      }

      setRunFileId(null)
      setRunPolling(RUN_POLLING_MS)
      setStep(1)
    })
  }

  // nothing is written, and the file and its downloads go
  const discardImport = (): void => {
    if (runFileId === null) {
      return
    }

    setIsDeciding(true)
    void discardRun({ fileId: runFileId }).then((result) => {
      setIsDeciding(false)
      if ('error' in result && result.error !== undefined) {
        trackError(new ApiError(result.error))
        return
      }

      onClose()
    })
  }

  const previewBody = (): React.JSX.Element => {
    const check = fileCheck.phase
    if (check.kind === 'failed' || check.kind === 'cancelled' || check.kind === 'unreachable') {
      return (
        <CheckProblem
          onBack={ back }
          onRetry={ fileCheck.retry }
          onStartOver={ startOver }
          problem={ check }
        />
      )
    }
    if (check.kind !== 'done' || checkedFileId === null) {
      return (
        <CheckRunning
          onCancel={ fileCheck.cancel }
          phase={ check }
        />
      )
    }
    if (checkSummaryError !== undefined) {
      return (
        <CheckProblem
          onRetry={ () => { void refetchCheckSummary() } }
          problem={ {
            kind: 'unreachable',
            call: 'status',
            status: statusCodeOf(checkSummaryError as RequestError),
            message: messageOf(checkSummaryError as RequestError)
          } }
        />
      )
    }

    return (
      <div className={ styles.preview }>
        { runRefusal !== null && (
          <CheckProblem
            onRetry={ checkAgain }
            problem={ { kind: 'refused', message: runRefusal.message } }
          />
        ) }
        <PreviewStep
          errorMode={ errorMode }
          fileId={ checkedFileId }
          summary={ checkSummary }
        />
      </div>
    )
  }

  // the file step is about choosing a file: the title names it from the mapping on
  const fileInTitle = step === 0 ? undefined : (phase.kind === 'inspected' ? phase.file.name : waitingFile)

  const footer = (): React.JSX.Element => {
    if (step === 2) {
      return (
        <PreviewFooter
          errorMode={ errorMode }
          importCount={ importCount }
          onBack={ back }
          onErrorModeChange={ setErrorMode }
          onImport={ toImport }
        />
      )
    }

    if (step === IMPORT_STEP) {
      return (
        <ImportFooter
          decision={ {
            isDeciding,
            onBackToMapping: phase.kind === 'inspected' ? backToMapping : undefined,
            onDiscard: discardImport,
            onMerge: mergeWithoutFailed
          } }
          onClose={ close }
          run={ run }
          runFileId={ runFileId }
        />
      )
    }

    return (
      <StepFooter
        canGoOn={ canGoOn }
        isFirstStep={ step === 0 }
        onBack={ back }
        onClose={ close }
        onNext={ step === 0 ? toMapping : toPreview }
        undecided={ step === 1 && configurationMapping.mapWith === 'here' && mapping !== null ? rowCounts(mapping).open : undefined }
      />
    )
  }

  // every answer counts: a merge refused again answers 'decision' as before
  useEffect(() => {
    if (isSettled(run)) {
      setRunPolling(0)
    }
  }, [run?.state, runAnsweredAt])

  // an import into this folder waits for the user's decision: the dialog opens on it
  useEffect(() => {
    const waiting = isFetchingWaitingRuns ? undefined : waitingRuns?.items[0]
    if (waiting !== undefined && runFileId === null && step === 0 && phase.kind === 'empty') {
      setWaitingFile(waiting.fileName)
      setRunFileId(waiting.fileId)
      setStep(IMPORT_STEP)
    }
  }, [waitingRuns, isFetchingWaitingRuns])

  // an upload does not outlive the dialog
  useEffect(() => () => { upload.current?.abort() }, [])

  return (
    <Modal
      centered
      className={ styles.dialog }
      footer={ footer() }
      maskClosable={ false }
      onCancel={ close }
      open
      style={ { top: DIALOG_TOP } }
      title={ fileInTitle === undefined
        ? t('data-importer.ad-hoc-import.title', {
            path: titlePath(target),
            interpolation: { escapeValue: false }
          })
        : t('data-importer.ad-hoc-import.title-file', {
            file: fileInTitle,
            path: titlePath(target),
            interpolation: { escapeValue: false }
          }) }
      width={ DIALOG_WIDTH }
    >
      <DialogSteps current={ isDone(run) ? STEPS.length : step } />
      { step === 0 && (
        <div className={ styles.fileStep }>
          <FileStep
            isInspecting={ isInspecting }
            objects={ objects }
            onFile={ onFile }
            onObjectsChange={ setObjects }
            onRemoveFile={ onRemoveFile }
            onSettingsChange={ onSettingsChange }
            phase={ phase }
          />
        </div>
      ) }
      { step === 1 && objects.classId !== undefined && (
        <div className={ styles.mappingStep }>
          <MappingStep
            classId={ objects.classId }
            configuration={ { ...configurationMapping.choice, fileName: phase.kind === 'inspected' ? phase.file.name : undefined } }
            fields={ fields }
            isLoading={ isLoadingMapping }
            mapWith={ configurationMapping.mapWith }
            mapping={ mapping }
            onChange={ setMapping }
            onMapWithChange={ configurationMapping.setMapWith }
            source={ transformationSource }
          />
        </div>
      ) }
      { step === IMPORT_STEP && (phase.kind === 'inspected' || runFileId !== null) && (
        <ImportStep
          fileId={ runFileId ?? inspectedFileId() ?? '' }
          onShowList={ showList }
          run={ run }
          total={ importCount }
          waitingFile={ waitingFile }
        />
      ) }
      { step === 2 && previewBody() }
    </Modal>
  )
}

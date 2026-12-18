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
import { useBundleDataImporterAdHocImportPreviewTransformationsMutation } from '../../data-importer-api-slice-enhanced'
import {
  type BundleDataImporterAdHocImportFileSettings,
  type BundleDataImporterAdHocImportTransformationCell,
  type BundleDataImporterAdHocImportTransformationResponse
} from '../../data-importer-api-slice.gen'
import { settingsOf } from '../file-step/file-settings'
import { type FilePhase } from '../file-step/file-step-state'
import { type MappingField, type MappingRow, type TransformationStep } from './mapping-state'
import { inPreviewTurn } from './preview-turn'

// a pause in typing before the values are run again
const PREVIEW_DELAY = 300

// what the transformations run on: the stored file under its settings, and the class imported into
export interface TransformationSource {
  fileId: string
  classId: string
  settings: BundleDataImporterAdHocImportFileSettings
}

// a column's transformations run on the stored file as it is read now
export const transformationSourceOf = (phase: FilePhase, classId: string | undefined): TransformationSource | null => {
  if (phase.kind !== 'inspected' || phase.inspected.fileId === undefined || phase.inspected.fileId === null ||
    classId === undefined) {
    return null
  }

  return { fileId: phase.inspected.fileId, classId, settings: settingsOf(phase.inspected) }
}

export type TransformationAnswer = BundleDataImporterAdHocImportTransformationResponse
export type TransformationCell = BundleDataImporterAdHocImportTransformationCell

// what the server is asked for one column's steps
export const transformationRequest = (
  source: TransformationSource,
  column: string,
  field: string,
  steps: TransformationStep[]
): Parameters<ReturnType<typeof useBundleDataImporterAdHocImportPreviewTransformationsMutation>[0]>[0] => ({
  fileId: source.fileId,
  bundleDataImporterAdHocImportTransformationParameters: {
    ...source.settings,
    classId: source.classId,
    column,
    field,
    transformationPipeline: steps
  }
})

// the row whose value is shown: the first that holds one, as the column's sample is
export const firstValueRow = (answer: TransformationAnswer | null): number =>
  Math.max(0, answer?.values.findIndex(({ items }) => items.length > 0) ?? 0)

export interface TransformationPreview {
  answer: TransformationAnswer | null
  isLoading: boolean
  // the steps the answer is for; another answer is under way while they differ from the column's
  answeredSteps?: TransformationStep[]
}

// the server runs the column's first values through its steps, each time they change and typing has paused
export const useTransformationPreview = (
  { row, field, source, steps }: { row: MappingRow, field: MappingField | undefined, source: TransformationSource | null, steps: TransformationStep[] }
): TransformationPreview => {
  const [answered, setAnswered] = useState<{ answer: TransformationAnswer | null, steps: TransformationStep[] }>({ answer: null, steps: [] })
  const [isLoading, setIsLoading] = useState(field !== undefined && source !== null)
  const [preview] = useBundleDataImporterAdHocImportPreviewTransformationsMutation()
  // only the answer to the steps asked for last counts
  const latest = useRef(0)
  const settingsKey = JSON.stringify(source?.settings)

  useEffect(() => {
    if (field === undefined || source === null) {
      latest.current += 1
      // the same state again, else each render would set a new one and render once more
      setAnswered((last) => last.answer === null && sameSteps(last.steps, steps) ? last : { answer: null, steps })
      setIsLoading(false)
      return
    }

    const request = ++latest.current
    setIsLoading(true)

    const timer = setTimeout(() => {
      const wanted = (): boolean => request === latest.current
      void inPreviewTurn(wanted, async () => await preview(transformationRequest(source, row.column, field.key, steps))).then((result) => {
        if (result === null || !wanted()) {
          return
        }
        setIsLoading(false)

        if ('error' in result && result.error !== undefined) {
          trackError(new ApiError(result.error))
          setAnswered({ answer: null, steps })
          return
        }
        setAnswered({ answer: result.data, steps })
      })
    }, PREVIEW_DELAY)

    return () => {
      clearTimeout(timer)
      // an unmounted row or changed steps no longer want the answer, so a queued request is not sent
      latest.current += 1
    }
    // the settings by their values: another object with the same ones asks nothing new
  }, [steps, source?.fileId, source?.classId, settingsKey, row.column, field?.key, preview])

  return { answer: answered.answer, isLoading, answeredSteps: answered.steps }
}

// the operators in order: what they lead to and what may come next depends on them, not on their settings
const typesOf = (steps: TransformationStep[]): string => steps.map(({ type }) => type).join(' ')

// by their values: the same steps may come as another list
const sameSteps = (answered: TransformationStep[] | undefined, steps: TransformationStep[]): boolean =>
  JSON.stringify(answered) === JSON.stringify(steps)

// whether the answer is for these steps: until then what it says is about other ones
export const isCurrent = ({ answer, isLoading, answeredSteps }: TransformationPreview, steps: TransformationStep[]): boolean =>
  !isLoading && answer !== null && sameSteps(answeredSteps, steps)

// whether an answer for these steps is under way, or about to be asked for in the render after their change
export const isPending = ({ isLoading, answeredSteps }: TransformationPreview, steps: TransformationStep[]): boolean =>
  isLoading || !sameSteps(answeredSteps, steps)

// whether the answer is for steps of the same operators: what they lead to and offer next is still true
export const hasSameOperators = ({ answer, answeredSteps }: TransformationPreview, steps: TransformationStep[]): boolean =>
  answer !== null && answeredSteps !== undefined && typesOf(answeredSteps) === typesOf(steps)

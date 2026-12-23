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
import { useBundleDataImporterAdHocImportPreviewStoredValuesMutation } from '../../data-importer-api-slice-enhanced'
import { type Mapping, type MappingField, type MappingRow } from './mapping-state'
import { type TransformationAnswer, type TransformationPreview, type TransformationSource } from './transformations-editor'

// a pause in changes before the values are run again
const STORED_DELAY = 300

// what the columns were stored as when the step was last open: shown until they are asked for again
let remembered: { sourceKey: string, answers: Map<string, TransformationAnswer | null> } = { sourceKey: '', answers: new Map() }

const NOTHING: TransformationPreview = { answer: null, isLoading: false }

// the field a row's values are shown stored in: none for the match column, a classification store key or no field
// the answers for the columns asked for, in their order; none for all of them when the server gave none
const withAnswers = (
  previous: Map<string, TransformationAnswer | null>,
  keys: string[],
  items: Array<TransformationAnswer | null | undefined> | null
): Map<string, TransformationAnswer | null> => {
  const next = new Map(previous)
  keys.forEach((key, index) => { next.set(key, items?.[index] ?? null) })
  return next
}

export const storedField = (row: MappingRow, fields: MappingField[]): MappingField | undefined =>
  row.isMatch || row.skipped || row.choice === undefined || row.choice.key !== undefined
    ? undefined
    : fields.find(({ key }) => key === row.choice?.field)

// the last answer for a column in a field, whatever its steps were
const placeOf = (row: MappingRow, field: MappingField): string => JSON.stringify([row.column, field.key])

const keyOf = (row: MappingRow, field: MappingField): string => JSON.stringify([row.column, field.key, row.transformations])

interface Wanted { key: string, row: MappingRow, field: MappingField }

// what every mapped column's first value is stored as, asked for in one request; only changed columns are asked again
export const useStoredValues = (
  { mapping, fields, source }: { mapping: Mapping | null, fields: MappingField[], source: TransformationSource | null }
): ((row: MappingRow) => TransformationPreview) => {
  const [preview] = useBundleDataImporterAdHocImportPreviewStoredValuesMutation()
  const [answers, setAnswers] = useState(new Map<string, TransformationAnswer | null>())
  const asked = useRef(new Set<string>())
  // answers hold for one file read one way into one class
  const sourceKey = source === null ? '' : JSON.stringify([source.fileId, source.classId, source.settings])
  const generation = useRef(sourceKey)
  // while a column is asked for again its value stays, by its place
  const last = useRef(new Map<string, TransformationAnswer | null>())

  useEffect(() => {
    generation.current = sourceKey
    asked.current = new Set()
    last.current = new Map(remembered.sourceKey === sourceKey ? remembered.answers : [])
    remembered = { sourceKey, answers: last.current }
    setAnswers(new Map())
  }, [sourceKey])

  const wanted: Wanted[] = []
  for (const row of mapping?.rows ?? []) {
    const field = storedField(row, fields)
    if (field !== undefined) {
      wanted.push({ key: keyOf(row, field), row, field })
    }
  }
  const missing = wanted.filter(({ key }) => !answers.has(key) && !asked.current.has(key))
  const missingKey = missing.map(({ key }) => key).join('\n')

  const store = (keys: string[], items: Parameters<typeof withAnswers>[2]): void => {
    setAnswers((previous) => withAnswers(previous, keys, items))
  }

  useEffect(() => {
    if (source === null || missing.length === 0) {
      return
    }
    // the first values are asked for at once: nothing was changed yet that a pause could follow
    const delay = asked.current.size === 0 ? 0 : STORED_DELAY
    const timer = setTimeout(() => {
      const batch = missing.filter(({ key }) => !asked.current.has(key))
      const keys = batch.map(({ key }) => key)
      keys.forEach((key) => asked.current.add(key))
      const askedFor = sourceKey
      void preview({
        fileId: source.fileId,
        bundleDataImporterAdHocImportStoredValuesParameters: {
          ...source.settings,
          classId: source.classId,
          columns: batch.map(({ row, field }) => ({ column: row.column, field: field.key, transformationPipeline: row.transformations }))
        }
      }).then((result) => {
        if (generation.current !== askedFor) {
          return
        }
        const failed = 'error' in result && result.error !== undefined
        if (failed) {
          trackError(new ApiError(result.error))
        }
        const items = failed ? null : result.data.items
        batch.forEach(({ row, field }, index) => { last.current.set(placeOf(row, field), items?.[index] ?? null) })
        store(keys, items)
      })
    }, delay)

    return () => { clearTimeout(timer) }
  }, [missingKey, sourceKey])

  return (row: MappingRow): TransformationPreview => {
    const field = storedField(row, fields)
    if (field === undefined || source === null) {
      return NOTHING
    }
    const key = keyOf(row, field)

    return answers.has(key)
      ? { answer: answers.get(key) ?? null, isLoading: false }
      : { answer: last.current.get(placeOf(row, field)) ?? null, isLoading: true }
  }
}

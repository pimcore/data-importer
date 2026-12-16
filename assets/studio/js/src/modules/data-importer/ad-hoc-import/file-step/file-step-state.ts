/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { type BundleDataImporterAdHocImportFileResponse } from '../../data-importer-api-slice.gen'

export type InspectedFile = BundleDataImporterAdHocImportFileResponse

export interface FileInfo {
  name: string
  size: number
}

export type FilePhase =
  | { kind: 'empty' }
  | { kind: 'uploading', file: FileInfo, loaded: number, total: number }
  | { kind: 'inspected', file: FileInfo, inspected: InspectedFile }

// none: every row creates an object, named by the column's value
export type MatchBy = 'id' | 'field' | 'none'

// the data object's key, offered among the fields: no field of the class, so no column writes it
export const MATCH_KEY = 'key'

export interface ObjectsSettings {
  classId?: string
  matchBy: MatchBy
  matchField?: string
  matchColumn?: string
  // the path of a folder; null: the folder the import started from
  newObjectsFolder: string | null
  // whether the objects the import creates go live; the ones it updates keep whether they are
  publishNew: boolean
}

// a file of new objects is the most common one: nothing to match until asked for
export const initialObjects: ObjectsSettings = { matchBy: 'none', newObjectsFolder: null, publishNew: false }

export const ACCEPTED_EXTENSIONS = ['.xlsx', '.csv']

export const hasAcceptedExtension = (name: string): boolean =>
  ACCEPTED_EXTENSIONS.some((extension) => name.toLowerCase().endsWith(extension))

export const refusedForFormat = (): InspectedFile => ({
  maxRows: 0,
  refusal: 'wrong-format',
  hasHeaderRow: true,
  sheets: [],
  rowCount: 0,
  columns: [],
  firstRows: []
})

/**
 * A column chosen for matching stays only while the file still has it. XLSX columns and columns without a header are
 * known by their position, so the same dataIndex can be another column: it has to keep its name, and without a header
 * there is no name, so only an unchanged sheet or way of splitting the rows tells it is still the same column. Switching
 * the header row gives even an equal name another meaning: a column can be named like a position.
 */
export const keepMatchColumn = (objects: ObjectsSettings, before: InspectedFile, inspected: InspectedFile): ObjectsSettings => {
  if (objects.matchColumn === undefined) {
    return objects
  }

  const chosenIn = ({ columns }: InspectedFile): string | undefined =>
    columns.find(({ dataIndex }) => dataIndex === objects.matchColumn)?.label

  const splitsAlike = inspected.sheetName === before.sheetName &&
    inspected.delimiter === before.delimiter &&
    inspected.enclosure === before.enclosure &&
    inspected.escape === before.escape

  const isSameColumn = chosenIn(inspected) !== undefined &&
    chosenIn(inspected) === chosenIn(before) &&
    inspected.hasHeaderRow === before.hasHeaderRow &&
    (inspected.hasHeaderRow || splitsAlike)

  return isSameColumn ? objects : { ...objects, matchColumn: undefined }
}

// why the file step cannot go on yet, as the key of its reason; null when it can
export type BlockReason = 'no-file' | 'unreadable' | 'no-rows' | 'no-class' | 'no-key-column' | 'no-match-column' | 'no-match-field'

export const blockReason = (phase: FilePhase, objects: ObjectsSettings): BlockReason | null => {
  if (phase.kind !== 'inspected' || phase.inspected.fileId === undefined || phase.inspected.fileId === null) {
    return 'no-file'
  }
  const { inspected } = phase
  if (inspected.refusal !== undefined && inspected.refusal !== null) {
    return 'unreadable'
  }
  if (inspected.rowCount === 0) {
    return 'no-rows'
  }
  if (objects.classId === undefined) {
    return 'no-class'
  }
  if (objects.matchBy === 'field' && objects.matchField === undefined) {
    return 'no-match-field'
  }
  if (objects.matchColumn === undefined) {
    return objects.matchBy === 'none' ? 'no-key-column' : 'no-match-column'
  }

  return null
}

/**
 * What the next steps need: an accepted file with rows, a class and what to match by, or the column to name new objects by.
 */
export const canContinue = (phase: FilePhase, objects: ObjectsSettings): boolean => blockReason(phase, objects) === null

export const fileBadge = (phase: FilePhase & { kind: 'uploading' | 'inspected' }): string =>
  (phase.file.name.split('.').pop() ?? '').toUpperCase().slice(0, 4)

// the server titles a field with its key in brackets; the select names the field
export const fieldName = (title: string, key: string): string => {
  const suffix = ` [${key}]`

  return key !== '' && title.endsWith(suffix) && title.length > suffix.length ? title.slice(0, -suffix.length) : title
}

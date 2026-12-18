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
  type BundleDataImporterAdHocImportCheckRowsResponse,
  type BundleDataImporterAdHocImportDryRunParameters
} from '../../data-importer-api-slice.gen'
import { type AdHocImportTarget } from '../import-tab'
import { type InspectedFile, type ObjectsSettings } from '../file-step/file-step-state'
import { settingsOf } from '../file-step/file-settings'
import { fileColumn, importObjects, type ImportConfiguration, type MapWith } from '../mapping-step/configuration-state'
import { importedRows, type Mapping } from '../mapping-step/mapping-state'
import { type CheckSummary } from './check-state'

export type CheckRow = BundleDataImporterAdHocImportCheckRowsResponse['items'][number]
export type DryRunParameters = BundleDataImporterAdHocImportDryRunParameters

// what happens to a row with an error: skipped, or imported without the values that cannot go into their field
export type ErrorMode = 'skip' | 'values'

// the rows of a page the server is asked for; it gives at most 500
export const PAGE_SIZE = 100

export interface DryRunSource {
  target: AdHocImportTarget
  inspected: InspectedFile
  objects: ObjectsSettings
  mapWith: MapWith
  configuration: ImportConfiguration | undefined
  mapping: Mapping | null
}

/**
 * What the check checks: the file as it is read now, how its rows find their objects, and the columns mapped here or
 * the configuration with the file's key of each column it reads.
 */
export const dryRunParameters = ({
  target,
  inspected,
  objects,
  mapWith,
  configuration,
  mapping
}: DryRunSource): DryRunParameters => {
  const chosen = importObjects(objects, mapWith, configuration, inspected)
  const parameters: DryRunParameters = {
    ...settingsOf(inspected),
    folderId: target.folderId,
    classId: chosen.classId ?? '',
    matchBy: chosen.matchBy,
    matchColumn: chosen.matchColumn ?? '',
    matchField: chosen.matchBy === 'field' ? chosen.matchField : null,
    matchLanguage: chosen.matchLanguage,
    newObjectsFolder: chosen.newObjectsFolder,
    publishNewObjects: chosen.publishNew
  }

  if (mapWith === 'configuration' && configuration !== undefined) {
    const configurationColumns: Record<string, string> = {}
    for (const column of configuration.columns) {
      const key = fileColumn(configuration, inspected, column)
      if (key !== undefined) {
        configurationColumns[column] = key
      }
    }

    return { ...parameters, configuration: configuration.name, configurationColumns }
  }

  return {
    ...parameters,
    columns: importedRows(mapping ?? { basis: '', rows: [] }).flatMap((row) => row.choice === undefined
      ? []
      : [{
          column: row.column,
          field: row.choice.field,
          language: row.choice.language,
          ...(row.choice.key === undefined ? {} : { key: row.choice.key.id }),
          transformationPipeline: row.transformations
        }])
  }
}

export const hasErrors = (row: CheckRow): boolean => row.action === null || row.invalid.length > 0

/**
 * Whether the import skips the row: one that means no object or that a save would refuse anyway always, one with
 * values its fields cannot take only when such rows are skipped.
 */
export const isSkipped = (row: CheckRow, mode: ErrorMode): boolean =>
  row.action === null || row.blocked || (mode === 'skip' && row.invalid.length > 0)

/**
 * A field's cell: its value after the import, with the one before where the import changes an object that exists. A row the import
 * cannot match, and a value its field cannot take, show what the file has.
 */
export const cellText = (row: CheckRow, field: number): string => {
  const value = row.values[field]
  if (value === undefined) {
    return ''
  }
  const after = value.new ?? ''
  // a new object has no value before: the arrow would only say so
  if (row.action === null || row.action === 'create' || row.invalid.some((invalid) => invalid.field === field)) {
    return after
  }
  if (value.old === value.new) {
    return after
  }

  return `${value.old ?? '—'} → ${value.new ?? '—'}`
}

export type RowTone = 'error' | 'warning' | 'none'

/**
 * How a row stands out: an error where the import skips it, a warning where it leaves values out.
 */
export const rowTone = (row: CheckRow, mode: ErrorMode): RowTone => {
  if (!hasErrors(row)) {
    return 'none'
  }

  return isSkipped(row, mode) ? 'error' : 'warning'
}

export interface ErrorsText {
  key: string
  values?: { leftOut: number, skipped: number }
}

/**
 * What the card of the rows with errors says: in the values mode a row with errors is imported only where a save takes
 * it without its invalid values, the others are skipped there too.
 */
export const errorsText = (summary: CheckSummary, mode: ErrorMode): ErrorsText => {
  const prefix = 'data-importer.ad-hoc-import.preview.with-errors'
  const skipped = Math.min(summary.withErrors, summary.counts.values.skipped)
  const leftOut = summary.withErrors - skipped
  if (mode === 'values' && leftOut > 0 && skipped > 0) {
    return { key: `${prefix}.values-partly`, values: { leftOut, skipped } }
  }
  const shown: ErrorMode = mode === 'values' && leftOut === 0 ? 'skip' : mode

  return { key: `${prefix}.${shown}${summary.withErrors === 1 ? '-one' : ''}` }
}

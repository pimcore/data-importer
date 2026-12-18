/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { type InspectedFile, type ObjectsSettings } from '../file-step/file-step-state'
import { type ImportConfiguration } from '../mapping-step/configuration-state'
import { type Mapping, type MappingRow } from '../mapping-step/mapping-state'
import { type CheckSummary } from './check-state'
import {
  cellText,
  dryRunParameters,
  errorsText,
  hasErrors,
  isSkipped,
  rowTone,
  type CheckRow
} from './preview-state'

const target = { folderId: 77, folderPath: '/Products/Outdoor', folderLabel: 'Home' }

const inspected: InspectedFile = {
  maxRows: 5000,
  fileId: 'file-1',
  type: 'csv',
  delimiter: ';',
  detectedDelimiter: ';',
  enclosure: '"',
  escape: '\\',
  hasHeaderRow: true,
  sheets: [],
  rowCount: 3,
  columns: [
    { dataIndex: 'SKU', label: 'SKU', position: 0 },
    { dataIndex: 'Name', label: 'Name', position: 1 },
    { dataIndex: 'Notes', label: 'Notes', position: 2 }
  ],
  firstRows: []
}

const objects: ObjectsSettings = {
  classId: 'PROD',
  matchBy: 'field',
  matchField: 'sku',
  matchColumn: 'SKU',
  newObjectsFolder: null,
  publishNew: false
}

const mappingRow = (given: Partial<MappingRow>): MappingRow => ({
  column: 'SKU',
  label: 'SKU',
  auto: false,
  skipped: false,
  isMatch: false,
  transformations: [],
  ...given
})

const mapping: Mapping = {
  basis: 'any',
  rows: [
    mappingRow({ isMatch: true, choice: { field: 'sku', language: null } }),
    mappingRow({
      column: 'Name',
      label: 'Name',
      choice: { field: 'name', language: 'de' },
      transformations: [{ type: 'trim', settings: { mode: 'both' } }]
    }),
    mappingRow({ column: 'Notes', label: 'Notes', skipped: true, choice: undefined })
  ]
}

const configuration: ImportConfiguration = {
  name: 'products',
  classId: 'CAR',
  className: 'Car',
  matchBy: 'id',
  matchField: null,
  matchFieldTitle: null,
  matchLanguage: null,
  matchColumn: 'sku',
  newObjectsFolder: '/Cars',
  columns: ['sku', 'name', 'color'],
  columnsBy: 'name',
  unusable: null,
  format: 'csv',
  sheet: null,
  headerRow: true,
  source: 'upload',
  sourcePath: null,
  fieldCount: 2,
  transformedCount: 0,
  schedule: null
}

const row = (given: Partial<CheckRow>): CheckRow => ({
  row: 2,
  matchValue: 'NH-1',
  action: 'update',
  error: null,
  values: [],
  invalid: [],
  blocked: false,
  ...given
})

const updated = row({ row: 2, values: [{ old: '179.90', new: '189.90' }, { old: 'red', new: 'red' }] })
const created = row({ row: 3, action: 'create', values: [{ old: null, new: '129.00' }, { old: null, new: null }] })
const unmatched = row({ row: 4, action: null, error: '2 objects have SKU NH-9', values: [{ old: null, new: '72.00' }, { old: null, new: 'grey' }] })
const invalidPrice = row({
  row: 5,
  values: [{ old: '1.00', new: '12,5,0' }, { old: 'red', new: 'blue' }],
  invalid: [{ field: 0, label: 'Price', value: '12,5,0', message: 'Price “12,5,0” is no number' }]
})

const rows: CheckRow[] = [updated, created, unmatched, invalidPrice]

describe('the parameters of a check', () => {
  it('send the columns mapped here, the column matched by included, with the file settings and the objects', () => {
    expect(dryRunParameters({ target, inspected, objects, mapWith: 'here', configuration: undefined, mapping })).toEqual({
      delimiter: ';',
      enclosure: '"',
      escape: '\\',
      hasHeaderRow: true,
      sheetName: undefined,
      folderId: 77,
      classId: 'PROD',
      matchBy: 'field',
      matchColumn: 'SKU',
      matchField: 'sku',
      matchLanguage: null,
      newObjectsFolder: null,
      publishNewObjects: false,
      columns: [
        { column: 'SKU', field: 'sku', language: null, transformationPipeline: [] },
        { column: 'Name', field: 'name', language: 'de', transformationPipeline: [{ type: 'trim', settings: { mode: 'both' } }] }
      ]
    })
  })

  it('send the key of a classification store a column goes into', () => {
    const withStore: Mapping = {
      basis: 'any',
      rows: [
        mappingRow({ isMatch: true, choice: { field: 'sku', language: null } }),
        mappingRow({
          column: 'Weight',
          label: 'Weight',
          choice: { field: 'attributes', language: null, key: { id: '1-2', label: 'Basics › Weight' } }
        })
      ]
    }

    expect(dryRunParameters({ target, inspected, objects, mapWith: 'here', configuration: undefined, mapping: withStore }).columns).toEqual([
      { column: 'SKU', field: 'sku', language: null, transformationPipeline: [] },
      { column: 'Weight', field: 'attributes', language: null, key: '1-2', transformationPipeline: [] }
    ])
  })

  it('send no field to match by when the objects are found by their id', () => {
    const parameters = dryRunParameters({
      target,
      inspected,
      objects: { ...objects, matchBy: 'id' },
      mapWith: 'here',
      configuration: undefined,
      mapping: null
    })

    expect(parameters.matchBy).toBe('id')
    expect(parameters.matchField).toBeNull()
    expect(parameters.columns).toEqual([])
  })

  it('send a configuration with its class, match and folder and the file\'s key of each column it reads', () => {
    const csv = { ...inspected, columns: [...inspected.columns.slice(0, 2)] }
    const parameters = dryRunParameters({ target, inspected: csv, objects, mapWith: 'configuration', configuration, mapping })

    expect(parameters).toMatchObject({
      classId: 'CAR',
      matchBy: 'id',
      matchField: null,
      newObjectsFolder: '/Cars',
      configuration: 'products',
      configurationColumns: {}
    })
    expect(parameters.columns).toBeUndefined()

    const byName = dryRunParameters({
      target,
      inspected: { ...csv, columns: [{ dataIndex: 'sku', label: 'sku', position: 0 }, { dataIndex: 'name', label: 'name', position: 1 }] },
      objects,
      mapWith: 'configuration',
      configuration,
      mapping
    })
    expect(byName.matchColumn).toBe('sku')
    expect(byName.configurationColumns).toEqual({ sku: 'sku', name: 'name' })
  })
})

describe('the rows of a check', () => {
  it('skips a row with errors when such rows are skipped, one without an object always', () => {
    expect(rows.map((each) => isSkipped(each, 'skip'))).toEqual([false, false, true, true])
    expect(rows.map((each) => isSkipped(each, 'values'))).toEqual([false, false, true, false])
  })

  it('never imports a row a save would refuse anyway', () => {
    const blocked = row({
      invalid: [{ field: null, label: 'Basics › height', value: '', message: 'Basics › height is required' }],
      blocked: true
    })

    expect(isSkipped(blocked, 'values')).toBe(true)
    expect(rowTone(blocked, 'values')).toBe('error')
  })

  it('tells the rows with errors', () => {
    expect(rows.map(hasErrors)).toEqual([false, false, true, true])
  })

  it('marks a skipped row as an error and one imported without values as a warning', () => {
    expect(rows.map((each) => rowTone(each, 'skip'))).toEqual(['none', 'none', 'error', 'error'])
    expect(rows.map((each) => rowTone(each, 'values'))).toEqual(['none', 'none', 'error', 'warning'])
  })

  it('shows a changed value with the one before, an unchanged one and the file\'s value as they are', () => {
    expect(cellText(updated, 0)).toBe('179.90 → 189.90')
    expect(cellText(updated, 1)).toBe('red')
    expect(cellText(created, 0)).toBe('129.00')
    expect(cellText(created, 1)).toBe('')
    expect(cellText(unmatched, 0)).toBe('72.00')
    expect(cellText(invalidPrice, 0)).toBe('12,5,0')
    expect(cellText(invalidPrice, 1)).toBe('red → blue')
    expect(cellText(updated, 5)).toBe('')
  })
})

describe('the card of the rows with errors', () => {
  const summaryOf = (withErrors: number, skippedWithValues: number): CheckSummary => ({
    matchColumn: 'SKU',
    newObjectsFolder: '/Products',
    fields: [],
    rowCount: 10,
    withErrors,
    counts: {
      skip: { updated: 5, created: 10 - withErrors - 5, imported: 10 - withErrors, skipped: withErrors },
      values: { updated: 5, created: 5 - skippedWithValues, imported: 10 - skippedWithValues, skipped: skippedWithValues }
    }
  })
  const prefix = 'data-importer.ad-hoc-import.preview.with-errors'

  it('says the rows are skipped when they are', () => {
    expect(errorsText(summaryOf(3, 3), 'skip')).toEqual({ key: `${prefix}.skip` })
    expect(errorsText(summaryOf(1, 1), 'skip')).toEqual({ key: `${prefix}.skip-one` })
  })

  it('says the invalid values are left out when every row with errors is imported without them', () => {
    expect(errorsText(summaryOf(3, 0), 'values')).toEqual({ key: `${prefix}.values` })
    expect(errorsText(summaryOf(1, 0), 'values')).toEqual({ key: `${prefix}.values-one` })
  })

  it('names the rows a save refuses even without their invalid values apart', () => {
    expect(errorsText(summaryOf(5, 2), 'values')).toEqual({ key: `${prefix}.values-partly`, values: { leftOut: 3, skipped: 2 } })
  })

  it('says they are skipped when no row with errors can be imported without its invalid values', () => {
    expect(errorsText(summaryOf(2, 2), 'values')).toEqual({ key: `${prefix}.skip` })
  })
})

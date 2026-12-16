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
import { type InspectedFile, type ObjectsSettings } from '../file-step/file-step-state'
import {
  canContinueMapping,
  chooseField,
  autoRowCount,
  createMapping,
  fitsField,
  mappingBasis,
  pendingSuggestionCount,
  requiredFields,
  restoreColumn,
  rowCounts,
  setTransformations,
  skipColumn,
  skipOpenColumns,
  skippedRows,
  takeAllSuggestions,
  unfitRows,
  visibleRows,
  withSamples,
  type LoadedMapping,
  type Mapping,
  type MappingField
} from './mapping-state'
import { isTaken, takenFields } from './taken-fields'

const inspected: InspectedFile = {
  maxRows: 5000,
  fileId: 'file-1',
  type: 'csv',
  hasHeaderRow: true,
  sheets: [],
  rowCount: 2,
  columns: [
    { dataIndex: 'Artikelnr', label: 'Artikelnr' },
    { dataIndex: 'Name DE', label: 'Name DE' },
    { dataIndex: 'Name EN', label: 'Name EN' },
    { dataIndex: 'Preis', label: 'Preis' },
    { dataIndex: 'Notiz', label: 'Notiz' }
  ],
  firstRows: [['NH-1', '', 'Jacket', null, 'x'], ['NH-2', 'Jacke', 'Coat', '12.50', 'y']]
}

const objects: ObjectsSettings = { classId: 'PROD', matchBy: 'field', matchField: 'sku', matchColumn: 'Artikelnr', newObjectsFolder: null, publishNew: false }

const field = (key: string, given: Partial<MappingField> = {}): MappingField =>
  ({ key, title: key, localized: false, mandatory: false, fieldType: '', transformationResultType: 'default', takesColumnAsIs: true, group: ['Product'], classificationStore: false, ...given })

const fields = [
  field('sku', { mandatory: true }),
  field('name', { localized: true, mandatory: true }),
  field('price'),
  field('ean', { mandatory: true }),
  field('image', { transformationResultType: 'asset', takesColumnAsIs: false })
]

const suggestion = (column: string, target: string, score: number, language: string | null = null): LoadedMapping['suggestions'][number] => ({
  sourceIndex: column,
  sourceLabel: column,
  targetFieldName: target,
  targetFieldLabel: target,
  transformationResultType: 'default',
  score,
  language
})

const loaded: LoadedMapping = {
  fields,
  suggestions: [
    suggestion('Name DE', 'name', 100, 'de'),
    suggestion('Name EN', 'name', 100, 'en'),
    suggestion('Preis', 'price', 60),
    suggestion('Artikelnr', 'sku', 100)
  ]
}

const rowOf = (mapping: Mapping, column: string): Mapping['rows'][number] => mapping.rows.find((row) => row.column === column)!

describe('a new mapping', () => {
  const mapping = createMapping(inspected, objects, loaded)

  it('has a row per column in the order of the file, with its first value', () => {
    expect(mapping.rows.map(({ label }) => label)).toEqual(['Artikelnr', 'Name DE', 'Name EN', 'Preis', 'Notiz'])
    expect(rowOf(mapping, 'Name DE').sample).toBe('Jacke')
    expect(rowOf(mapping, 'Preis').sample).toBe('12.50')
  })

  it('takes the sure suggestions as automatic, each with its language', () => {
    expect(rowOf(mapping, 'Name DE')).toMatchObject({ choice: { field: 'name', language: 'de' }, auto: true })
    expect(rowOf(mapping, 'Name EN')).toMatchObject({ choice: { field: 'name', language: 'en' }, auto: true })
  })

  it('leaves a weaker suggestion waiting', () => {
    expect(rowOf(mapping, 'Preis')).toMatchObject({ choice: undefined, auto: false, suggestion: { field: 'price', score: 60 } })
    expect(pendingSuggestionCount(mapping)).toBe(1)
  })

  it('finds the objects with the match column, which goes into the field matched by and takes no suggestion', () => {
    expect(rowOf(mapping, 'Artikelnr')).toMatchObject({ isMatch: true, choice: { field: 'sku', language: null }, auto: false, suggestion: undefined })
  })

  it('gives the match column no field when matching by the object ID', () => {
    const byId = createMapping(inspected, { ...objects, matchBy: 'id' }, loaded)

    expect(rowOf(byId, 'Artikelnr')).toMatchObject({ isMatch: true, choice: undefined })
  })

  it('gives the match column no field when matching by the key, which names the objects without a column writing it', () => {
    const byKey = createMapping(inspected, { ...objects, matchField: 'key' }, loaded)

    expect(rowOf(byKey, 'Artikelnr')).toMatchObject({ isMatch: true, choice: undefined, matchesKey: true })
  })

  it('maps the column naming new objects like any other when not matching, and makes another mapping', () => {
    const createOnly = createMapping(inspected, { ...objects, matchBy: 'none', matchField: undefined }, loaded)

    expect(rowOf(createOnly, 'Artikelnr')).toMatchObject({ isMatch: false, choice: { field: 'sku', language: null }, auto: true })
    expect(createOnly.basis).not.toBe(mapping.basis)
  })

  it('ignores a suggestion of a field it does not offer', () => {
    const other = createMapping(inspected, objects, { fields, suggestions: [suggestion('Notiz', 'path', 100)] })

    expect(rowOf(other, 'Notiz')).toMatchObject({ choice: undefined, suggestion: undefined })
  })

  it('gives a sure suggestion of a taken field only to the surest column', () => {
    const twice = createMapping(inspected, { ...objects, matchColumn: undefined }, {
      fields,
      suggestions: [suggestion('Preis', 'price', 100), suggestion('Notiz', 'price', 100), suggestion('Artikelnr', 'sku', 100)]
    })

    expect(rowOf(twice, 'Preis').choice?.field).toBe('price')
    expect(rowOf(twice, 'Notiz').choice).toBeUndefined()
    expect(rowOf(twice, 'Artikelnr').choice?.field).toBe('sku')
  })

  it('does not give the match field to another column', () => {
    const other = createMapping(inspected, objects, { fields, suggestions: [suggestion('Notiz', 'sku', 100)] })

    expect(rowOf(other, 'Notiz').choice).toBeUndefined()
  })
})

describe('changing the mapping', () => {
  const mapping = createMapping(inspected, objects, loaded)

  it('marks a field chosen by hand as no suggestion, even the suggested one', () => {
    const chosen = chooseField(mapping, 'Name DE', 'name')

    expect(rowOf(chosen, 'Name DE')).toMatchObject({ choice: { field: 'name', language: 'de' }, auto: false })
  })

  it('keeps the language only with its field', () => {
    const chosen = chooseField(mapping, 'Name DE', 'price')

    expect(rowOf(chosen, 'Name DE')).toMatchObject({ choice: { field: 'price', language: null }, auto: false })
  })

  it('can leave a column without a field', () => {
    expect(rowOf(chooseField(mapping, 'Name DE', undefined), 'Name DE')).toMatchObject({ choice: undefined, auto: false })
  })

  it('never changes the match column', () => {
    expect(rowOf(chooseField(mapping, 'Artikelnr', 'price'), 'Artikelnr').choice?.field).toBe('sku')
    expect(rowOf(skipColumn(mapping, 'Artikelnr'), 'Artikelnr').skipped).toBe(false)
  })

  it('moves a column not to import into its own area and frees its field', () => {
    const skipped = skipColumn(mapping, 'Name DE')

    expect(skippedRows(skipped).map(({ column }) => column)).toEqual(['Name DE'])
    expect(visibleRows(skipped, 'all').map(({ column }) => column)).not.toContain('Name DE')
    expect(isTaken(skipped.rows, { field: 'name', language: 'de' })).toBe(false)
  })

  it('restores a column without a field, its suggestion waiting again', () => {
    const restored = restoreColumn(skipColumn(mapping, 'Name DE'), 'Name DE')

    expect(rowOf(restored, 'Name DE')).toMatchObject({ skipped: false, choice: undefined, auto: false })
    expect(pendingSuggestionCount(restored)).toBe(2)
  })

  it('takes every waiting suggestion whose field is free', () => {
    const cleared = chooseField(chooseField(mapping, 'Name DE', undefined), 'Notiz', 'price')
    const taken = takeAllSuggestions(cleared)

    expect(rowOf(taken, 'Name DE')).toMatchObject({ choice: { field: 'name', language: 'de' }, auto: true })
    // its field went to another column by hand
    expect(rowOf(taken, 'Preis').choice).toBeUndefined()
    expect(rowOf(taken, 'Notiz')).toMatchObject({ choice: { field: 'price' }, auto: false })
    expect(pendingSuggestionCount(taken)).toBe(0)
  })

  it('does not take the suggestion of a skipped column', () => {
    expect(rowOf(takeAllSuggestions(skipColumn(mapping, 'Preis')), 'Preis').choice).toBeUndefined()
  })
})

describe('which field is taken', () => {
  const rows = createMapping(inspected, objects, loaded).rows

  it('is per field and language', () => {
    expect(isTaken(rows, { field: 'name', language: 'de' })).toBe(true)
    expect(isTaken(rows, { field: 'name', language: 'fr' })).toBe(false)
    expect(isTaken(rows, { field: 'price', language: null })).toBe(false)
  })

  it('does not count the column asking', () => {
    expect(isTaken(rows, { field: 'name', language: 'de' }, 'Name DE')).toBe(false)
  })
})

describe('the fields taken, looked up', () => {
  const rows = skipColumn(createMapping(inspected, objects, loaded), 'Name EN').rows
  const taken = takenFields(rows)
  it('are those found by searching the rows, without the column asking or a skipped one', () => {
    for (const choice of [{ field: 'name', language: 'de' }, { field: 'name', language: 'en' }, { field: 'sku', language: null }]) {
      for (const column of [undefined, 'Name DE', 'Artikelnr']) {
        expect(taken.has(choice, column)).toBe(isTaken(rows, choice, column))
      }
    }
    expect([taken.has({ field: 'name', language: 'de' }), taken.has({ field: 'name', language: 'de' }, 'Name DE')]).toEqual([true, false])
  })
})

describe('the same columns read again', () => {
  it('keep their choices and show the first values read now', () => {
    const mapping = chooseField(createMapping(inspected, objects, loaded), 'Notiz', 'price')
    const again = withSamples(mapping, { ...inspected, sheetName: 'Prices', firstRows: [['NH-9', 'Mantel', '', '99', 'z']] })

    expect(again.rows.map(({ choice }) => choice)).toEqual(mapping.rows.map(({ choice }) => choice))
    expect(again.rows.map(({ sample }) => sample)).toEqual(['NH-9', 'Mantel', undefined, '99', 'z'])
  })

  it('keep their transformations, but not the answer about the values read before', () => {
    const steps = [{ type: 'loadAsset', settings: {} }]
    const mapping = setTransformations(chooseField(createMapping(inspected, objects, loaded), 'Notiz', 'price'), 'Notiz', steps, true)

    const row = withSamples(mapping, inspected).rows.find(({ column }) => column === 'Notiz')!

    expect(row.transformations).toBe(steps)
    expect(row.fits).toBeUndefined()
  })
})

describe('filtering the rows', () => {
  const mapping = skipColumn(createMapping(inspected, objects, loaded), 'Notiz')

  it('counts the imported columns, the mapped ones with the match column, and the open ones', () => {
    expect(rowCounts(mapping)).toEqual({ all: 4, mapped: 3, open: 1 })
  })

  it('shows the mapped or the open ones', () => {
    expect(visibleRows(mapping, 'mapped').map(({ column }) => column)).toEqual(['Artikelnr', 'Name DE', 'Name EN'])
    expect(visibleRows(mapping, 'open').map(({ column }) => column)).toEqual(['Preis'])
  })
})

describe('the required fields', () => {
  const mapping = createMapping(inspected, objects, loaded)

  const missing = (of: Mapping): string[] => requiredFields(of, fields).filter(({ covered }) => !covered).map(({ key }) => key)

  it('are those the class requires, each saying whether a column goes into it', () => {
    expect(requiredFields(mapping, fields).map(({ key, covered }) => [key, covered])).toEqual([['sku', true], ['name', true], ['ean', false]])
  })

  it('count a localized field in any language, and the field matched by', () => {
    const one = skipColumn(mapping, 'Name EN')

    expect(missing(one)).toEqual(['ean'])
    expect(missing(skipColumn(one, 'Name DE'))).toEqual(['name', 'ean'])
  })

  it('list the field matched by first, also when the class does not require it', () => {
    const byPrice = createMapping(inspected, { ...objects, matchField: 'price', matchColumn: 'Preis' }, loaded)

    expect(requiredFields(byPrice, fields).map(({ key, covered }) => [key, covered])).toEqual([['price', true], ['sku', true], ['name', true], ['ean', false]])
  })

  it('list a required field matched by once', () => {
    expect(requiredFields(mapping, fields).filter(({ key }) => key === 'sku')).toHaveLength(1)
  })

  it('leave out the object ID when matching by it', () => {
    const byId = createMapping(inspected, { ...objects, matchBy: 'id' }, loaded)

    expect(requiredFields(byId, fields).map(({ key }) => key)).toEqual(['sku', 'name', 'ean'])
  })
})

describe('the columns still open', () => {
  const mapping = createMapping(inspected, objects, loaded)

  it('go to the area not to import together, the decided ones stay', () => {
    const next = skipOpenColumns(mapping)

    expect(skippedRows(next).map(({ column }) => column)).toEqual(['Preis', 'Notiz'])
    expect(rowCounts(next)).toEqual({ all: 3, mapped: 3, open: 0 })
  })

  it('count the automatic mappings that still stand', () => {
    expect(autoRowCount(mapping)).toBe(2)
    expect(autoRowCount(skipColumn(mapping, 'Name DE'))).toBe(1)
  })
})

describe('going on', () => {
  // "Preis" has only a suggestion to confirm and "Notiz" none: here both are left out, so every column is decided
  const mapping = ['Preis', 'Notiz'].reduce(skipColumn, createMapping(inspected, objects, loaded))

  it('needs every column decided, a field or skipped', () => {
    const open = createMapping(inspected, objects, loaded)
    expect(visibleRows(open, 'open').map(({ column }) => column)).toEqual(['Preis', 'Notiz'])
    expect(canContinueMapping(open, fields)).toBe(false)
    expect(canContinueMapping(skipColumn(open, 'Notiz'), fields)).toBe(false)

    expect(canContinueMapping(skipColumn(skipColumn(open, 'Notiz'), 'Preis'), fields)).toBe(true)
    expect(canContinueMapping(chooseField(skipColumn(open, 'Notiz'), 'Preis', 'price'), fields)).toBe(true)
  })

  it('needs a column to import beside the match column', () => {
    expect(canContinueMapping(mapping, fields)).toBe(true)

    const onlyMatch = ['Name DE', 'Name EN', 'Preis', 'Notiz'].reduce(skipColumn, mapping)
    expect(canContinueMapping(onlyMatch, fields)).toBe(false)
    expect(canContinueMapping(chooseField(restoreColumn(onlyMatch, 'Notiz'), 'Notiz', 'price'), fields)).toBe(true)
  })

  // the check refuses the whole file for it, so the column has to fit or be left out first
  it('stays with a column that does not fit its field until it does or is not imported', () => {
    const image = chooseField(restoreColumn(mapping, 'Notiz'), 'Notiz', 'image')
    expect(unfitRows(image, fields).map(({ column }) => column)).toEqual(['Notiz'])
    expect(canContinueMapping(image, fields)).toBe(false)

    expect(canContinueMapping(setTransformations(image, 'Notiz', [{ type: 'loadAsset', settings: { loadStrategy: 'path' } }], true), fields)).toBe(true)
    expect(canContinueMapping(skipColumn(image, 'Notiz'), fields)).toBe(true)
  })

  it('waits for the answer to steps not answered yet', () => {
    const steps = [{ type: 'trim', settings: { mode: 'both' } }]
    const pending = setTransformations(chooseField(mapping, 'Notiz', 'price'), 'Notiz', steps, undefined)
    expect(canContinueMapping(pending, fields)).toBe(false)
    expect(canContinueMapping(setTransformations(pending, 'Notiz', steps, true), fields)).toBe(true)
    expect(canContinueMapping(setTransformations(pending, 'Notiz', [], undefined), fields)).toBe(true)
  })
})

describe('the transformations of a column', () => {
  const mapping = chooseField(createMapping(inspected, objects, loaded), 'Notiz', 'image')
  const loadAsset = [{ type: 'loadAsset', settings: { loadStrategy: 'path' } }]

  it('are none at first', () => {
    expect(createMapping(inspected, objects, loaded).rows.every(({ transformations, fits }) => transformations.length === 0 && fits === undefined)).toBe(true)
  })

  it('fit as the field takes a column until the server answered for them', () => {
    expect(fitsField(rowOf(mapping, 'Notiz'), fields)).toBe(false)
    expect(fitsField(rowOf(mapping, 'Name DE'), fields)).toBe(true)
    expect(unfitRows(mapping, fields).map(({ column }) => column)).toEqual(['Notiz'])

    const applied = setTransformations(mapping, 'Notiz', loadAsset, true)
    expect(rowOf(applied, 'Notiz')).toMatchObject({ transformations: loadAsset, fits: true })
    expect(unfitRows(applied, fields)).toEqual([])

    const trimmedName = setTransformations(mapping, 'Name DE', [{ type: 'loadAsset', settings: {} }], false)
    expect(fitsField(rowOf(trimmedName, 'Name DE'), fields)).toBe(false)
  })

  it('stay with their field and go with another one', () => {
    const applied = setTransformations(mapping, 'Notiz', loadAsset, true)

    expect(rowOf(chooseField(applied, 'Notiz', 'image'), 'Notiz')).toMatchObject({ transformations: loadAsset, fits: true })
    expect(rowOf(chooseField(applied, 'Notiz', 'price'), 'Notiz')).toMatchObject({ transformations: [], fits: undefined })
    expect(rowOf(chooseField(applied, 'Notiz', undefined), 'Notiz')).toMatchObject({ transformations: [], fits: undefined })
  })

  it('do not hold back a column not imported, without a field or finding the objects', () => {
    expect(fitsField(rowOf(skipColumn(mapping, 'Notiz'), 'Notiz'), fields)).toBe(true)
    expect(fitsField(rowOf(chooseField(mapping, 'Notiz', undefined), 'Notiz'), fields)).toBe(true)
    expect(fitsField(rowOf(mapping, 'Artikelnr'), fields)).toBe(true)
  })

  it('go with the column when it is not imported, so a field suggested later takes it without them', () => {
    const notes = createMapping(inspected, objects, { ...loaded, suggestions: [...loaded.suggestions, suggestion('Notiz', 'image', 40)] })
    const trimmed = setTransformations(chooseField(notes, 'Notiz', 'price'), 'Notiz', [{ type: 'trim', settings: {} }], true)

    const skipped = skipColumn(trimmed, 'Notiz')
    expect(rowOf(skipped, 'Notiz')).toMatchObject({ transformations: [], fits: undefined })

    const suggested = rowOf(takeAllSuggestions(restoreColumn(skipped, 'Notiz')), 'Notiz')
    expect(suggested.choice).toEqual({ field: 'image', language: null })
    expect(suggested.transformations).toEqual([])
    expect(fitsField(suggested, fields)).toBe(false)
  })

  it('are dropped when a suggestion gives the column its field', () => {
    const notes = createMapping(inspected, objects, { ...loaded, suggestions: [...loaded.suggestions, suggestion('Notiz', 'image', 40)] })
    // a row left with transformations but without a field, as an earlier state could keep it
    const leftOver = { ...notes, rows: notes.rows.map((row) => row.column === 'Notiz' ? { ...row, transformations: [{ type: 'trim', settings: {} }], fits: true } : row) }

    expect(rowOf(takeAllSuggestions(leftOver), 'Notiz')).toMatchObject({ choice: { field: 'image' }, transformations: [], fits: undefined })
  })

  it('count a field the mapping does not know as fitting', () => {
    expect(fitsField({ ...rowOf(mapping, 'Notiz'), choice: { field: 'gone', language: null } }, fields)).toBe(true)
  })
})

describe('the basis of a mapping', () => {
  const basis = mappingBasis(inspected, objects)

  it('changes with the file, its columns, the class or what is matched by', () => {
    expect(mappingBasis({ ...inspected, fileId: 'file-2' }, objects)).not.toBe(basis)
    expect(mappingBasis({ ...inspected, columns: inspected.columns.slice(1) }, objects)).not.toBe(basis)
    expect(mappingBasis(inspected, { ...objects, classId: 'CAR' })).not.toBe(basis)
    expect(mappingBasis(inspected, { ...objects, matchBy: 'id' })).not.toBe(basis)
    expect(mappingBasis(inspected, { ...objects, matchField: 'ean' })).not.toBe(basis)
    expect(mappingBasis(inspected, { ...objects, matchColumn: 'Notiz' })).not.toBe(basis)
  })

  it('changes with the header row, and without one with the sheet or the way of splitting the rows', () => {
    const headerless: InspectedFile = { ...inspected, hasHeaderRow: false, sheetName: 'Products', delimiter: ';', enclosure: '"', escape: '\\' }
    const headerlessBasis = mappingBasis(headerless, objects)

    expect(headerlessBasis).not.toBe(basis)
    for (const changed of [{ sheetName: 'Prices' }, { delimiter: ',' }, { enclosure: "'" }, { escape: '' }]) {
      expect(mappingBasis({ ...headerless, ...changed }, objects)).not.toBe(headerlessBasis)
    }
    expect(mappingBasis({ ...inspected, sheetName: 'Prices' }, objects)).toBe(mappingBasis({ ...inspected, sheetName: 'Products' }, objects))
  })

  it('stays with the folder for new objects and the rows read', () => {
    expect(mappingBasis({ ...inspected, firstRows: [] }, { ...objects, newObjectsFolder: '/New' })).toBe(basis)
  })

  it('ignores a field left from matching by a field when matching by the object ID', () => {
    expect(mappingBasis(inspected, { ...objects, matchBy: 'id', matchField: 'ean' }))
      .toBe(mappingBasis(inspected, { ...objects, matchBy: 'id' }))
  })
})

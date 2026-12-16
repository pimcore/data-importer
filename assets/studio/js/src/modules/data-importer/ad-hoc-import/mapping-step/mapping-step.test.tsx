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
import React, { useState } from 'react'
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { type InspectedFile, type ObjectsSettings } from '../file-step/file-step-state'
import { canContinueMapping, chooseField, createMapping, setTransformations, skipColumn, unfitRows, withSamples, type LoadedMapping, type Mapping } from './mapping-state'
import { chooseStoreKey } from './mapping-choices'
import { MappingStep } from './mapping-step'
import { type TransformationSource } from './transformations-editor'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  ...jest.requireActual<object>('../../../../../test/support/ad-hoc-import'),
  createStyles: () => () => ({ styles: {} })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => jest.requireActual<{ components: object }>('../../../../../test/support/ad-hoc-import').components)
jest.mock('@pimcore/studio-ui-bundle/modules/app', () => ({
  useSettings: () => ({ validLanguages: ['en', 'de', 'fr'] }),
  ApiError: class { constructor (readonly details: unknown) {} },
  trackError: jest.fn()
}))
// loads its keys from the server, which the field panel's test stands in for
jest.mock('./store-key-dialog', () => ({ StoreKeyDialog: () => null }))
// what a column is stored as asks the server on its own; its own tests count those requests
jest.mock('./stored-as', () => ({ StoredAs: () => null }))
jest.mock('../../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportPreviewTransformationsMutation: () => [mockPreview],
  useBundleDataImporterAdHocImportPreviewStoredValuesMutation: () => [async () => await new Promise(() => {})]
}))

const mockPreview = jest.fn()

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
    { dataIndex: 'Preis', label: 'Preis' },
    { dataIndex: 'Notiz', label: 'Notiz' }
  ],
  firstRows: [['NH-1', 'Jacke', '12.50', 'Größe M & L']]
}

const objects: ObjectsSettings = { classId: 'PROD', matchBy: 'field', matchField: 'sku', matchColumn: 'Artikelnr', newObjectsFolder: null, publishNew: false }

const field = (key: string, title: string, given: Partial<LoadedMapping['fields'][number]> = {}): LoadedMapping['fields'][number] =>
  ({ key, title, localized: false, mandatory: false, fieldType: '', transformationResultType: 'default', takesColumnAsIs: true, group: ['Product'], classificationStore: false, ...given })

const loaded: LoadedMapping = {
  fields: [
    field('sku', 'SKU'),
    field('name', 'Name', { localized: true }),
    field('price', 'Price'),
    field('note', 'Note & remark'),
    field('ean', 'EAN', { mandatory: true }),
    field('image', 'Image', { transformationResultType: 'asset', takesColumnAsIs: false })
  ],
  suggestions: [
    { sourceIndex: 'Name DE', sourceLabel: 'Name DE', targetFieldName: 'name', targetFieldLabel: 'Name', transformationResultType: 'default', score: 100, language: 'de' },
    { sourceIndex: 'Preis', sourceLabel: 'Preis', targetFieldName: 'price', targetFieldLabel: 'Price', transformationResultType: 'default', score: 55, language: null }
  ]
}

const source: TransformationSource = { fileId: 'file-1', classId: 'PROD', settings: { hasHeaderRow: true } }

const Stateful = ({ initial, isLoading = false, withSource = source }: { initial: Mapping | null, isLoading?: boolean, withSource?: TransformationSource | null }): React.JSX.Element => {
  const [mapping, setMapping] = useState(initial)

  return (
    <>
      <MappingStep
        classId="PROD"
        configuration={ { isLoading: false, onChoose: () => {} } }
        fields={ loaded.fields }
        isLoading={ isLoading }
        mapWith="here"
        mapping={ mapping }
        onChange={ setMapping }
        onMapWithChange={ () => {} }
        source={ withSource }
      />
      <span data-testid="can-continue">{ String(mapping !== null && canContinueMapping(mapping, loaded.fields)) }</span>
      <span data-testid="unfit">{ mapping === null ? '' : unfitRows(mapping, loaded.fields).map(({ column }) => column).join('|') }</span>
    </>
  )
}

// the columns known not to go into their field as they are
const unfit = (): string[] => (screen.getByTestId('unfit').textContent ?? '').split('|').filter((column) => column !== '')

const renderStep = (): void => {
  render(<Stateful initial={ createMapping(inspected, objects, loaded) } />)
}

const rowOf = (column: string): HTMLElement => screen.queryByRole('button', { name: `Field for ${column}` })?.closest<HTMLElement>('li') ?? matchRowOf(column)
const matchRowOf = (column: string): HTMLElement => within(screen.getByRole('list', { name: 'Columns of the file' })).getByText(column).closest<HTMLElement>('li')!
const panelOf = (column: string): HTMLElement => screen.getByRole('complementary', { name: `Column ${column}` })

const openPanel = (column: string): void => {
  fireEvent.click(screen.getByRole('button', { name: `Field for ${column}` }))
}

const closePanel = (column: string): void => {
  fireEvent.click(within(panelOf(column)).getByRole('button', { name: 'Close' }))
}

const choose = (column: string, field: string): void => {
  openPanel(column)
  fireEvent.click(within(panelOf(column)).getByRole('treeitem', { name: field }))
  closePanel(column)
}

const skip = (column: string): void => {
  fireEvent.click(screen.getByRole('button', { name: `Don’t import ${column}` }))
}

const shownColumns = (): string[] =>
  within(screen.getByRole('list', { name: 'Columns of the file' }))
    .getAllByRole('listitem')
    .map((item) => Array.from(item.querySelectorAll('strong, span')).find((part) => part.textContent !== '')!.textContent)

afterEach(() => {
  cleanup()
})

describe('the mapping step', () => {
  it('maps the columns here, and a configuration can be chosen instead', () => {
    renderStep()

    expect(screen.getByRole('radio', { name: 'Map the columns here' }).getAttribute('aria-checked')).toBe('true')
    expect(screen.getByRole<HTMLButtonElement>('radio', { name: 'Use a Data Importer configuration' }).disabled).toBe(false)
  })

  it('shows a row per column with its first value', () => {
    renderStep()

    expect(shownColumns()).toEqual(['Artikelnr', 'Name DE', 'Preis', 'Notiz'])
    expect(within(rowOf('Preis')).getByText('e.g. “12.50”')).toBeTruthy()
    expect(within(rowOf('Notiz')).getByText('e.g. “Größe M & L”')).toBeTruthy()
  })

  it('marks a sure suggestion as automatic, with its language', () => {
    renderStep()

    expect(within(rowOf('Name DE')).getByRole('button', { name: 'Field for Name DE' }).textContent).toContain('Name')
    expect(within(rowOf('Name DE')).getByText('auto')).toBeTruthy()
    expect(within(rowOf('Name DE')).getByText('de')).toBeTruthy()
  })

  it('marks what was mapped automatically with a sparkle, in the row and in the notice', () => {
    renderStep()

    expect(within(rowOf('Name DE')).getByText('auto').querySelector('[data-icon="sparkle"]')).not.toBeNull()
    expect(screen.getByText('1 column was mapped automatically').closest('div')?.querySelector('[data-icon="sparkle"]')).not.toBeNull()
  })

  it('offers a weaker suggestion to take at once', () => {
    renderStep()

    fireEvent.click(within(rowOf('Preis')).getByRole('button', { name: 'Use Price?' }))

    expect(within(rowOf('Preis')).getByRole('button', { name: 'Field for Preis' }).textContent).toContain('Price')
    expect(within(rowOf('Preis')).queryByRole('button', { name: 'Use Price?' })).toBeNull()
  })

  describe('a suggestion another column may have', () => {
    const suggestion = (sourceIndex: string, targetFieldName: string, targetFieldLabel: string, score: number, language: string | null = null): LoadedMapping['suggestions'][number] =>
      ({ sourceIndex, sourceLabel: sourceIndex, targetFieldName, targetFieldLabel, transformationResultType: 'default', score, language })

    const renderWith = (suggestions: LoadedMapping['suggestions'], columns: string[] = []): void => {
      const file = { ...inspected, columns: [...inspected.columns, ...columns.map((label) => ({ dataIndex: label, label }))] }

      render(<Stateful initial={ createMapping(file, objects, { ...loaded, suggestions }) } />)
    }

    it('is not offered when a column was mapped to its field on arrival', () => {
      renderWith([suggestion('Preis', 'price', 'Price', 100), suggestion('Notiz', 'price', 'Price', 55)])

      expect(within(rowOf('Preis')).getByText('auto')).toBeTruthy()
      expect(within(rowOf('Notiz')).queryByRole('button', { name: 'Use Price?' })).toBeNull()
    })

    it('goes away once another column takes its field, and comes back when that column gives it up', () => {
      renderWith([suggestion('Preis', 'price', 'Price', 55), suggestion('Notiz', 'price', 'Price', 40)])

      fireEvent.click(within(rowOf('Preis')).getByRole('button', { name: 'Use Price?' }))
      expect(within(rowOf('Notiz')).queryByRole('button', { name: 'Use Price?' })).toBeNull()

      fireEvent.click(screen.getByRole('button', { name: 'Don’t import Preis' }))
      expect(within(rowOf('Notiz')).getByRole('button', { name: 'Use Price?' })).toBeTruthy()
    })

    it('stays for a localized field with a language free, and takes that language', () => {
      renderWith([suggestion('Name DE', 'name', 'Name', 100, 'de'), suggestion('Notiz', 'name', 'Name', 55)])

      fireEvent.click(within(rowOf('Notiz')).getByRole('button', { name: 'Use Name?' }))

      expect(within(rowOf('Name DE')).getByText('de')).toBeTruthy()
      expect(within(rowOf('Notiz')).getByText('en')).toBeTruthy()
    })

    it('is not offered for a localized field with every language taken', () => {
      renderWith([
        suggestion('Name DE', 'name', 'Name', 100, 'de'),
        suggestion('Name EN', 'name', 'Name', 100, 'en'),
        suggestion('Name FR', 'name', 'Name', 100, 'fr'),
        suggestion('Notiz', 'name', 'Name', 55)
      ], ['Name EN', 'Name FR'])

      expect(within(rowOf('Notiz')).queryByRole('button', { name: 'Use Name?' })).toBeNull()
    })
  })

  it('shows the match column with the field it finds the objects by, which cannot be changed', () => {
    renderStep()

    expect(screen.queryByRole('button', { name: 'Field for Artikelnr' })).toBeNull()
    expect(within(matchRowOf('Artikelnr')).getByText('SKU')).toBeTruthy()
    expect(within(matchRowOf('Artikelnr')).queryByText('Finds the data objects')).toBeNull()
    expect(screen.queryByRole('button', { name: 'Don’t import Artikelnr' })).toBeNull()
  })

  it('offers Don\'t import on a column as a text button with its eye-off icon', () => {
    renderStep()

    const skip = within(rowOf('Preis')).getByRole('button', { name: 'Don’t import Preis' })
    expect(skip.textContent).toBe('Skip')
    expect(skip.querySelector('[data-icon="eye-off"]')).not.toBeNull()
  })

  it('shows the object ID for a match column when matching by it', () => {
    render(<Stateful initial={ createMapping(inspected, { ...objects, matchBy: 'id' }, loaded) } />)

    expect(within(matchRowOf('Artikelnr')).getByText('Data object ID')).toBeTruthy()
  })

  it('shows the key for a match column when matching by it', () => {
    render(<Stateful initial={ createMapping(inspected, { ...objects, matchField: 'key' }, loaded) } />)

    expect(within(matchRowOf('Artikelnr')).getByText('Key')).toBeTruthy()
    expect(within(matchRowOf('Artikelnr')).queryByText('Data object ID')).toBeNull()
  })

  it('takes the auto mark away once the field is changed by hand', () => {
    renderStep()

    choose('Name DE', 'Note & remark')

    expect(within(rowOf('Name DE')).getByRole('button', { name: 'Field for Name DE' }).textContent).toContain('Note & remark')
    expect(within(rowOf('Name DE')).queryByText('auto')).toBeNull()
    expect(within(rowOf('Name DE')).queryByText('de')).toBeNull()
  })

  it('can leave a column without a field again', () => {
    renderStep()

    openPanel('Name DE')
    fireEvent.click(within(panelOf('Name DE')).getByRole('button', { name: 'Remove field' }))

    expect(within(rowOf('Name DE')).getByRole('button', { name: 'Field for Name DE' }).textContent).toBe('Choose field')
    expect(within(rowOf('Name DE')).queryByText('auto')).toBeNull()
  })

  it('offers a field another column goes into only to that column', () => {
    renderStep()
    choose('Notiz', 'Price')

    openPanel('Preis')
    expect(within(panelOf('Preis')).getByRole<HTMLButtonElement>('treeitem', { name: 'Price' }).disabled).toBe(true)
    closePanel('Preis')
    openPanel('Notiz')
    expect(within(panelOf('Notiz')).getByRole<HTMLButtonElement>('treeitem', { name: 'Price' }).disabled).toBe(false)
  })

  it('names the fields the class requires, unescaped', () => {
    renderStep()
    openPanel('Notiz')

    expect(within(panelOf('Notiz')).getByRole('treeitem', { name: 'EAN (required)' })).toBeTruthy()
    expect(within(panelOf('Notiz')).getByRole('treeitem', { name: 'Note & remark' })).toBeTruthy()
  })

  it('shows whether each required field has a column', () => {
    renderStep()

    expect(screen.getByText('Required fields:')).toBeTruthy()
    expect(screen.getByText('✓ SKU')).toBeTruthy()
    expect(screen.getByText('✗ EAN')).toBeTruthy()

    choose('Notiz', 'EAN (required)')

    expect(screen.getByText('✓ EAN')).toBeTruthy()
    expect(screen.queryByText('✗ EAN')).toBeNull()
  })

  it('says how many columns go into a field and what was mapped automatically', () => {
    renderStep()

    expect(screen.getByText('2 of 4 columns go into a field')).toBeTruthy()
    expect(screen.getByText('1 column was mapped automatically')).toBeTruthy()
    expect(screen.getByText('when the file was read, marked “auto”. 1 more has a suggestion to confirm.')).toBeTruthy()
  })

  describe('with suggestions but nothing mapped automatically', () => {
    const suggest = (score: number, ...columns: string[]): LoadedMapping['suggestions'] => columns.map((column) =>
      ({ sourceIndex: column, sourceLabel: column, targetFieldName: 'note', targetFieldLabel: 'Note & remark', transformationResultType: 'default', score, language: null }))

    it('says only that one waits to be confirmed', () => {
      render(<Stateful initial={ createMapping(inspected, objects, { ...loaded, suggestions: suggest(55, 'Notiz') }) } />)

      expect(screen.getByText('1 column has a suggestion to confirm.')).toBeTruthy()
      expect(screen.queryByText(/mapped automatically/)).toBeNull()
      expect(screen.queryByText(/marked “auto”/)).toBeNull()
    })

    it('counts those waiting when there are several', () => {
      render(<Stateful initial={ createMapping(inspected, objects, { ...loaded, suggestions: [...suggest(55, 'Notiz'), ...loaded.suggestions.slice(1)] }) } />)

      expect(screen.getByText('2 columns have a suggestion to confirm.')).toBeTruthy()
      expect(screen.queryByText(/mapped automatically/)).toBeNull()
    })
  })

  describe('a column not to import', () => {
    it('moves to the area of columns not imported, and back', () => {
      renderStep()

      skip('Name DE')

      expect(shownColumns()).toEqual(['Artikelnr', 'Preis', 'Notiz'])
      fireEvent.click(screen.getByRole('button', { name: /Not imported \(1\)/ }))
      fireEvent.click(screen.getByRole('button', { name: 'Restore Name DE' }))

      expect(shownColumns()).toEqual(['Artikelnr', 'Name DE', 'Preis', 'Notiz'])
      expect(within(rowOf('Name DE')).getByRole('button', { name: 'Field for Name DE' }).textContent).toBe('Choose field')
      expect(screen.queryByRole('button', { name: /Not imported/ })).toBeNull()
    })

    it('frees its field for another column', () => {
      renderStep()
      choose('Notiz', 'Price')

      skip('Notiz')

      openPanel('Preis')
      expect(within(panelOf('Preis')).getByRole<HTMLButtonElement>('treeitem', { name: 'Price' }).disabled).toBe(false)
    })

    it('takes every open column at once, leaving the decided ones', () => {
      renderStep()

      fireEvent.click(screen.getByRole('button', { name: 'Don’t import the 2 not mapped' }))

      expect(shownColumns()).toEqual(['Artikelnr', 'Name DE'])
      expect(screen.getByRole('button', { name: /Not imported \(2\)/ })).toBeTruthy()
      expect(screen.queryByRole('button', { name: /not mapped$/ })).toBeNull()
    })

    it('closes the panel when its column goes with the others not mapped', () => {
      renderStep()
      openPanel('Notiz')

      fireEvent.click(screen.getByRole('button', { name: 'Don’t import the 2 not mapped' }))

      expect(screen.queryByRole('complementary')).toBeNull()
    })
  })

  describe('using all suggestions', () => {
    it('takes every suggestion waiting, marked as automatic', () => {
      renderStep()

      // the notice's one action, as compact as the filter buttons
      expect(screen.getByRole('button', { name: 'Use all 1 suggestions' }).getAttribute('data-size')).toBe('small')
      fireEvent.click(screen.getByRole('button', { name: 'Use all 1 suggestions' }))

      expect(within(rowOf('Preis')).getByRole('button', { name: 'Field for Preis' }).textContent).toContain('Price')
      expect(within(rowOf('Preis')).getByText('auto')).toBeTruthy()
      expect(screen.queryByRole('button', { name: /^Use all/ })).toBeNull()
    })

    it('leaves a column whose suggested field another column took by hand', () => {
      renderStep()
      choose('Notiz', 'Price')

      expect(screen.queryByRole('button', { name: /^Use all/ })).toBeNull()
    })
  })

  describe('filtering', () => {
    it('counts and shows the mapped and the open columns', () => {
      renderStep()

      expect(screen.getByRole('button', { name: 'To import 4' })).toBeTruthy()
      fireEvent.click(screen.getByRole('button', { name: 'Mapped 2' }))
      expect(shownColumns()).toEqual(['Artikelnr', 'Name DE'])

      fireEvent.click(screen.getByRole('button', { name: 'Not mapped 2' }))
      expect(shownColumns()).toEqual(['Preis', 'Notiz'])
    })
  })

  it('shows that it loads before there is a mapping', () => {
    render(
      <Stateful
        initial={ null }
        isLoading
      />
    )

    expect(document.querySelector('[aria-busy="true"]')).not.toBeNull()
    expect(screen.queryByRole('list', { name: 'Columns of the file' })).toBeNull()
  })
  describe('Escape in the import tab', () => {
    // what else in Studio listens for Escape, such as the tree
    const onCancel = jest.fn()

    const renderInDialog = (): void => {
      render(
        <div data-ad-hoc-import-tab>
          <Stateful initial={ createMapping(inspected, objects, loaded) } />
        </div>
      )
    }

    beforeAll(() => { window.addEventListener('keydown', onCancel) })
    afterAll(() => { window.removeEventListener('keydown', onCancel) })

    const pressEscape = (): void => {
      fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' })
    }

    const openFromItsButton = (column: string): void => {
      const button = screen.getByRole('button', { name: `Field for ${column}` })
      button.focus()
      fireEvent.click(button)
    }

    beforeEach(() => {
      onCancel.mockReset()
      mockPreview.mockReset()
      mockPreview.mockResolvedValue({ data: { values: [], steps: [], conversion: null, resultType: 'default', fits: true, results: [], offered: [] } })
    })

    it('closes only the panel, opened from the button of a row', () => {
      renderInDialog()
      openFromItsButton('Notiz')

      pressEscape()

      expect(screen.queryByRole('complementary')).toBeNull()
      expect(onCancel).not.toHaveBeenCalled()
    })

    it('closes only the panel after moving on to the next column', () => {
      renderInDialog()
      openFromItsButton('Name DE')
      fireEvent.click(within(panelOf('Name DE')).getByRole('button', { name: 'Next column' }))

      pressEscape()

      expect(screen.queryByRole('complementary')).toBeNull()
      expect(onCancel).not.toHaveBeenCalled()
    })

    it('closes only the panel with the focus on a row behind it', () => {
      renderInDialog()
      openFromItsButton('Notiz')

      const behind = screen.getByRole('button', { name: 'Field for Preis' })
      behind.focus()
      fireEvent.keyDown(behind, { key: 'Escape' })

      expect(screen.queryByRole('complementary')).toBeNull()
      expect(onCancel).not.toHaveBeenCalled()
    })
  })

  describe('with transformations', () => {
    const answer = (fits: boolean): unknown => ({
      data: { values: [], steps: [], conversion: null, resultType: 'default', fits, results: [], offered: ['loadAsset'] }
    })

    const settle = async (): Promise<void> => {
      await act(async () => {
        jest.advanceTimersByTime(300)
        await Promise.resolve()
        await Promise.resolve()
      })
    }

    beforeEach(() => {
      jest.useFakeTimers()
      mockPreview.mockReset()
    })

    afterEach(() => {
      jest.useRealTimers()
    })

    const transformationsOf = (column: string): HTMLElement => within(rowOf(column)).getByRole('button', { name: `Transformations of ${column}` })

    it('opens the transformations of a column with a field and applies them to it as they are made', async () => {
      mockPreview.mockResolvedValue(answer(true))
      renderStep()

      expect(within(rowOf('Notiz')).queryByRole('button', { name: 'Transformations of Notiz' })).toBeNull()
      choose('Notiz', 'Note & remark')
      await settle()
      fireEvent.click(transformationsOf('Notiz'))
      await settle()

      fireEvent.click(within(panelOf('Notiz')).getByRole('button', { name: '+ Load asset' }))
      await settle()
      closePanel('Notiz')

      expect(screen.queryByRole('complementary', { name: 'Column Notiz' })).toBeNull()
      expect(transformationsOf('Notiz').textContent).toBe('1 transformation')
    })

    it('marks a column whose field does not take it until its transformations fit', async () => {
      mockPreview.mockResolvedValue(answer(true))
      renderStep()

      openPanel('Notiz')
      fireEvent.click(within(panelOf('Notiz')).getByRole('treeitem', { name: 'Image' }))

      expect(unfit()).toEqual(['Notiz'])

      await settle()

      expect(unfit()).not.toContain('Notiz')
    })

    describe('a column left before the answer', () => {
      const canContinue = (): string | null => screen.getByTestId('can-continue').textContent

      const addStepInPanel = async (column: string, target: string): Promise<void> => {
        choose(column, target)
        await settle()
        fireEvent.click(transformationsOf(column))
        await settle()
        fireEvent.click(within(panelOf(column)).getByRole('button', { name: '+ Load asset' }))
      }

      it('still gets its answer after the panel closed, and cannot be continued with until then', async () => {
        mockPreview.mockResolvedValue(answer(true))
        renderStep()
        await addStepInPanel('Notiz', 'Note & remark')
        mockPreview.mockClear()
        mockPreview.mockResolvedValue(answer(false))

        closePanel('Notiz')
        expect(canContinue()).toBe('false')
        await settle()

        expect(mockPreview).toHaveBeenCalledTimes(1)
        expect(unfit()).toContain('Notiz')
        // the check would refuse the whole file for it: the step waits until the column fits or is left out
        expect(canContinue()).toBe('false')
      })

      it('still gets its answer after the panel is closed', async () => {
        mockPreview.mockResolvedValue(answer(true))
        renderStep()
        await addStepInPanel('Notiz', 'Note & remark')
        mockPreview.mockResolvedValue(answer(false))

        fireEvent.click(within(panelOf('Notiz')).getByRole('button', { name: 'OK' }))
        await settle()

        expect(screen.queryByRole('complementary')).toBeNull()

        expect(unfit()).toContain('Notiz')
      })

      it('fits a field that does not take it as it is, once the answer says so', async () => {
        mockPreview.mockResolvedValue(answer(true))
        renderStep()
        openPanel('Notiz')
        fireEvent.click(within(panelOf('Notiz')).getByRole('treeitem', { name: 'Image' }))
        await settle()
        fireEvent.click(within(panelOf('Notiz')).getByRole('tab', { name: 'Transformations' }))
        fireEvent.click(within(panelOf('Notiz')).getByRole('button', { name: '+ Load asset' }))

        closePanel('Notiz')
        await settle()

        expect(unfit()).not.toContain('Notiz')
        // "Preis" is still undecided
        expect(canContinue()).toBe('false')
        skip('Preis')
        expect(canContinue()).toBe('true')
      })

      it('does not count as fitting when the server gives no answer', async () => {
        mockPreview.mockResolvedValue(answer(true))
        renderStep()
        await addStepInPanel('Notiz', 'Note & remark')
        mockPreview.mockResolvedValue({ error: { status: 500 } })

        closePanel('Notiz')
        await settle()

        expect(unfit()).toContain('Notiz')
        // the check would refuse the whole file for it: the step waits until the column fits or is left out
        expect(canContinue()).toBe('false')
      })

      describe('and the file read again', () => {
        const steps = [{ type: 'loadAsset', settings: {} }]
        const answered = (fits: boolean): Mapping =>
          setTransformations(chooseField(skipColumn(createMapping(inspected, objects, loaded), 'Preis'), 'Notiz', 'note'), 'Notiz', steps, fits)

        it('is asked for again, as the answer was about the values read before', async () => {
          mockPreview.mockResolvedValue(answer(true))
          render(<Stateful initial={ withSamples(answered(false), inspected) } />)

          expect(canContinue()).toBe('false')
          await settle()

          expect(mockPreview).toHaveBeenCalledTimes(1)
          expect(unfit()).not.toContain('Notiz')
          expect(canContinue()).toBe('true')
        })

        it('drops an answer that arrives after the step was left', async () => {
          let late: (value: unknown) => void = () => {}
          mockPreview.mockImplementation(async () => await new Promise((resolve) => { late = resolve }))
          const onChange = jest.fn()
          const { unmount } = render(
            <MappingStep
              classId="PROD"
              configuration={ { isLoading: false, onChoose: () => {} } }
              fields={ loaded.fields }
              isLoading={ false }
              mapWith="here"
              mapping={ withSamples(answered(true), inspected) }
              onChange={ onChange }
              onMapWithChange={ () => {} }
              source={ source }
            />
          )
          expect(mockPreview).toHaveBeenCalledTimes(1)

          unmount()
          await act(async () => {
            late(answer(false))
            await Promise.resolve()
            await Promise.resolve()
          })

          expect(onChange).not.toHaveBeenCalled()
        })
      })

      it('keeps the answers of two columns that arrive together', async () => {
        const answers = new Map<string, (value: unknown) => void>()
        mockPreview.mockImplementation(async ({ bundleDataImporterAdHocImportTransformationParameters: { column, transformationPipeline } }: { bundleDataImporterAdHocImportTransformationParameters: { column: string, transformationPipeline: unknown[] } }) =>
          transformationPipeline.length === 0 ? answer(true) : await new Promise((resolve) => { answers.set(column, resolve) }))
        renderStep()
        await addStepInPanel('Notiz', 'Note & remark')
        closePanel('Notiz')
        fireEvent.click(transformationsOf('Name DE'))
        await settle()
        fireEvent.click(within(panelOf('Name DE')).getByRole('button', { name: '+ Load asset' }))
        closePanel('Name DE')

        await act(async () => {
          answers.get('Notiz')!(answer(false))
          answers.get('Name DE')!(answer(false))
          await Promise.resolve()
          await Promise.resolve()
        })

        expect(unfit()).toContain('Notiz')
        expect(unfit()).toContain('Name DE')
      })

      it('drops an answer to steps changed since', async () => {
        let answerFirst: (value: unknown) => void = () => {}
        mockPreview.mockResolvedValue(answer(true))
        renderStep()
        await addStepInPanel('Notiz', 'Note & remark')
        mockPreview.mockImplementationOnce(async () => await new Promise((resolve) => { answerFirst = resolve }))
        closePanel('Notiz')
        fireEvent.click(transformationsOf('Notiz'))
        fireEvent.click(within(panelOf('Notiz')).getByRole('button', { name: 'Remove Load asset' }))
        mockPreview.mockResolvedValue(answer(true))
        await settle()

        await act(async () => {
          answerFirst(answer(false))
          await Promise.resolve()
          await Promise.resolve()
        })

        expect(unfit()).not.toContain('Notiz')
      })
    })

    it('changes between the field and the transformations of a column', () => {
      mockPreview.mockResolvedValue(answer(true))
      renderStep()
      choose('Notiz', 'Note & remark')
      openPanel('Notiz')

      fireEvent.click(within(panelOf('Notiz')).getByRole('tab', { name: 'Transformations' }))
      expect(within(panelOf('Notiz')).getByRole('tab', { name: 'Transformations' }).getAttribute('aria-selected')).toBe('true')
    })

    it('offers none for the match column, or without a file to run them on', () => {
      renderStep()
      expect(within(rowOf('Artikelnr')).queryByRole('button', { name: 'Transformations of Artikelnr' })).toBeNull()
      cleanup()

      render(<Stateful
        initial={ createMapping(inspected, objects, loaded) }
        withSource={ null }
             />)
      expect(within(rowOf('Name DE')).queryByRole('button', { name: 'Transformations of Name DE' })).toBeNull()
    })

    it('offers none for a column going into a classification store key', () => {
      const store = field('attributes', 'Attributes', { classificationStore: true })
      const mapping = createMapping(inspected, objects, { ...loaded, fields: [...loaded.fields, store] })
      render(<Stateful initial={ chooseStoreKey(mapping, 'Notiz', 'attributes', { id: '2-4', label: 'Dimensions › Width' }) } />)

      expect(within(rowOf('Notiz')).getByRole('button', { name: 'Change the key for Notiz' })).toBeTruthy()
      expect(within(rowOf('Notiz')).queryByRole('button', { name: 'Transformations of Notiz' })).toBeNull()
    })
  })
})

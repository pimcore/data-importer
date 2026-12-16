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
import React from 'react'
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { AdHocImportWidget } from './ad-hoc-import-widget'
import { importTabState } from './import-tab'
import { type InspectedFile } from './file-step/file-step-state'
import { UploadAborted, UploadFailed } from './file-step/upload-file'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  ...jest.requireActual<object>('../../../../test/support/ad-hoc-import'),
  createStyles: () => () => ({ styles: {} })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => jest.requireActual<{ components: object }>('../../../../test/support/ad-hoc-import').components)
jest.mock('@pimcore/studio-ui-bundle/utils', () => ({ formatDataUnit: jest.requireActual<{ formatDataUnit: unknown }>('../../../../test/support/ad-hoc-import').formatDataUnit }))
jest.mock('@pimcore/studio-ui-bundle/modules/app', () => ({
  ApiError: class { constructor (readonly details: unknown) {} },
  GeneralError: class { constructor (readonly message: string) {} },
  trackError: (...args: unknown[]) => mockTrackError(...args),
  useSettings: () => ({ validLanguages: ['en', 'de'] })
}))
jest.mock('@pimcore/studio-ui-bundle/api', () => ({ getPrefix: () => '/pimcore-studio/api' }))
jest.mock('@pimcore/studio-ui-bundle/api/class-definition', () => ({
  api: { endpoints: { classDefinitionCollectionCreatable: { useQuery: () => mockClasses() } } }
}))
// loads its keys from the server, which the mapping step's own test stands in for
jest.mock('./mapping-step/store-key-dialog', () => ({ StoreKeyDialog: () => null }))
// picks a file at once: what the real one does with a dropped file has a test of its own
jest.mock('./file-step/file-drop-zone', () => ({
  FileDropZone: ({ onFile }: { onFile: (file: File) => void }) => (
    <input
      aria-label="drop zone"
      onChange={ (event) => { onFile(event.target.files![0]) } }
      type="file"
    />
  )
}))
jest.mock('./file-step/upload-file', () => ({
  ...jest.requireActual<object>('./file-step/upload-file'),
  uploadFile: (...args: unknown[]) => mockUploadFile(...args)
}))
jest.mock('../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterAdHocImportInspectFileMutation: () => [mockInspectFile],
  useBundleDataImporterAdHocImportDeleteFileMutation: () => [mockDeleteFile],
  useBundleDataImporterAdHocImportLoadMatchFieldsQuery: (...args: unknown[]) => mockLoadMatchFields(...args),
  useBundleDataImporterAdHocImportLoadMappingMutation: () => [mockLoadMapping],
  useBundleDataImporterAdHocImportListConfigurationsQuery: (...args: unknown[]) => mockListConfigurations(...args),
  useBundleDataImporterAdHocImportStartCheckMutation: () => [mockStartCheck],
  useLazyBundleDataImporterAdHocImportLoadCheckStatusQuery: () => [mockLoadCheckStatus],
  useBundleDataImporterAdHocImportLoadCheckSummaryQuery: (...args: unknown[]) => mockLoadCheckSummary(...args),
  useBundleDataImporterAdHocImportListCheckRowsQuery: (...args: unknown[]) => mockListCheckRows(...args),
  useAdHocImportAbortCheckMutation: () => [mockAbortCheck],
  useBundleDataImporterAdHocImportStartRunMutation: () => [mockStartRun],
  useBundleDataImporterAdHocImportDiscardRunMutation: () => [mockDiscardRun],
  useBundleDataImporterAdHocImportLoadRunQuery: (...args: unknown[]) => mockLoadRun(...args),
  useBundleDataImporterAdHocImportMergeLeavingOutMutation: () => [mockMergeLeavingOut],
  useBundleDataImporterAdHocImportWithdrawRunMutation: () => [mockWithdrawRun],
  useBundleDataImporterAdHocImportListWaitingRunsQuery: (...args: unknown[]) => mockListWaitingRuns(...args),
  // the side panel runs a column's values through the server; these tests stop before an answer counts
  useBundleDataImporterAdHocImportPreviewTransformationsMutation: () => [async () => await new Promise(() => {})],
  useBundleDataImporterAdHocImportPreviewStoredValuesMutation: () => [async () => await new Promise(() => {})]
}))
const mockRefreshTree = jest.fn()
jest.mock('@pimcore/studio-ui-bundle/modules/element', () => ({
  useElementHelper: () => ({ openElement: jest.fn() }),
  useRefreshTree: () => ({ refreshTree: mockRefreshTree })
}))
jest.mock('@pimcore/studio-ui-bundle/modules/widget-manager', () => ({
  useWidgetManager: () => ({ openMainWidget: mockOpenMainWidget, closeWidget: (id: string) => mockCloseWidget(id) })
}))

const mockTrackError = jest.fn()
const mockOpenMainWidget = jest.fn()
const mockCloseWidget = jest.fn()
const mockClasses = jest.fn()
const mockUploadFile = jest.fn()
const mockInspectFile = jest.fn()
const mockDeleteFile = jest.fn()
const mockLoadMatchFields = jest.fn()
const mockLoadMapping = jest.fn()
const mockListConfigurations = jest.fn()
const mockStartCheck = jest.fn()
const mockLoadCheckStatus = jest.fn()
const mockLoadCheckSummary = jest.fn()
const mockListCheckRows = jest.fn()
const mockAbortCheck = jest.fn()
const mockRefetchCheck = jest.fn()
const mockStartRun = jest.fn()
const mockDiscardRun = jest.fn()
const mockLoadRun = jest.fn()
const mockMergeLeavingOut = jest.fn()
const mockWithdrawRun = jest.fn()
const mockListWaitingRuns = jest.fn()
const mockRefetchRun = jest.fn()

const csv: InspectedFile = {
  maxRows: 0,
  fileId: 'file-1',
  type: 'csv',
  delimiter: ';',
  detectedDelimiter: ';',
  enclosure: '"',
  escape: '\\',
  hasHeaderRow: true,
  sheets: [],
  rowCount: 312,
  columns: [{ dataIndex: 'Artikelnr', label: 'Artikelnr', position: 0 }, { dataIndex: 'Bezeichnung', label: 'Bezeichnung', position: 1 }],
  firstRows: [['NH-1001', 'Trail jacket'], ['NH-1002', null]]
}

const xlsx: InspectedFile = {
  ...csv,
  type: 'xlsx',
  delimiter: null,
  detectedDelimiter: null,
  enclosure: null,
  escape: null,
  sheetName: 'Products',
  sheets: ['Products', 'Prices'],
  rowCount: 312,
  columns: Array.from({ length: 14 }, (_, position) => ({ dataIndex: String(position), label: `Column ${position}` })),
  firstRows: []
}

const refused = (given: Partial<InspectedFile>): InspectedFile => ({
  ...csv,
  fileId: null,
  delimiter: null,
  detectedDelimiter: null,
  rowCount: 0,
  columns: [],
  firstRows: [],
  ...given
})

interface Running {
  resolve: (inspected: InspectedFile) => void
  reject: (error: unknown) => void
  abort: jest.Mock
  progress: (loaded: number, total: number) => void
}

const TAB_ID = 'data-importer-ad-hoc-import-1'
let unmountTab = (): void => {}

// most tests find the objects by a field; the tab itself starts without matching
const renderTab = (folderPath = '/Products/Outdoor', { matchByField = true } = {}): void => {
  unmountTab = render(
    <AdHocImportWidget
      tabId={ TAB_ID }
      target={ { folderId: 77, folderPath, folderLabel: 'Home' } }
    />
  ).unmount
  // a tab that opens on a waiting import shows no file step
  const field = screen.queryByRole('radio', { name: 'Field' })
  if (matchByField && field !== null) {
    fireEvent.click(field)
  }
}

// Studio unmounts a tab's widget as the tab closes, from its title once confirmed where the import is in progress
const closeTab = (): void => { unmountTab() }

const dropFile = (name: string, size = 84000): Running => {
  const file = new File(['x'], name)
  Object.defineProperty(file, 'size', { value: size })

  let running: Running | undefined
  mockUploadFile.mockImplementationOnce((_: File, __: number, progress: Running['progress']) => {
    const abort = jest.fn()
    const result = new Promise<InspectedFile>((resolve, reject) => {
      running = { resolve, reject, abort, progress }
      abort.mockImplementation(() => { reject(new UploadAborted()) })
    })

    return { result, abort }
  })

  fireEvent.change(screen.getByLabelText('drop zone'), { target: { files: [file] } })

  return running!
}

const dropAndRead = async (inspected: InspectedFile, name = 'prices.csv', size = 21000): Promise<void> => {
  const running = dropFile(name, size)
  await act(async () => { running.resolve(inspected) })
}

const mappingAnswer = {
  fields: [
    { key: 'sku', title: 'SKU', localized: false, mandatory: false, transformationResultType: 'default', takesColumnAsIs: true, group: ['Product'], classificationStore: false },
    { key: 'title', title: 'Title', localized: false, mandatory: false, transformationResultType: 'default', takesColumnAsIs: true, group: ['Product'], classificationStore: false },
    { key: 'image', title: 'Image', localized: false, mandatory: false, transformationResultType: 'asset', takesColumnAsIs: false, group: ['Product'], classificationStore: false },
    { key: 'subtitle', title: 'Subtitle', localized: false, mandatory: false, transformationResultType: 'default', takesColumnAsIs: true, group: ['Product'], classificationStore: false }
  ],
  suggestions: [{
    sourceIndex: 'Bezeichnung',
    sourceLabel: 'Bezeichnung',
    targetFieldName: 'title',
    targetFieldLabel: 'Title',
    transformationResultType: 'default',
    score: 100,
    language: null
  }]
}

const productsConfiguration = {
  name: 'products',
  classId: 'PROD',
  className: 'Product',
  matchBy: 'field',
  matchField: 'sku',
  matchFieldTitle: null,
  matchLanguage: null,
  matchColumn: 'Artikelnr',
  newObjectsFolder: '/Products/Imported',
  columns: ['Artikelnr', 'Bezeichnung'],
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

const closedConfiguration = { ...productsConfiguration, name: 'closed', unusable: 'folder-not-allowed' }

const checkSummary = {
  matchColumn: 'Artikelnr',
  newObjectsFolder: '/Products/Outdoor',
  fields: [{ key: 'title', language: null, label: 'Title' }],
  rowCount: 4,
  withErrors: 2,
  counts: {
    skip: { updated: 1, created: 1, imported: 2, skipped: 2 },
    values: { updated: 2, created: 1, imported: 3, skipped: 1 }
  }
}

const checkedRows = {
  totalItems: 4,
  items: [
    { row: 2, matchValue: 'NH-1001', action: 'update', error: null, values: [{ old: 'Jacket', new: 'Trail jacket' }], invalid: [], blocked: false },
    { row: 3, matchValue: 'NH-1002', action: 'create', error: null, values: [{ old: null, new: 'Fleece' }], invalid: [], blocked: false },
    {
      row: 4,
      matchValue: 'NH-1003',
      action: 'update',
      error: null,
      values: [{ old: 'Cap', new: 'x'.repeat(300) }],
      invalid: [{ field: 0, label: 'Title', value: 'x'.repeat(300), message: 'Title is too long' }],
      blocked: false
    },
    { row: 5, matchValue: 'NH-1001', action: null, error: 'SKU NH-1001 is in the file twice (row 2)', values: [{ old: null, new: 'Again' }], invalid: [], blocked: false }
  ]
}

const checkStatus = (given: object = {}): object => ({ state: 'done', jobRunId: 41, processedRows: 4, totalRows: 4, error: null, ...given })

// as RTK Query: data keeps the last answer while skipped or loading, currentData only answers the arguments asked for
const cachedQuery = (answer: () => object | undefined) => {
  let last: object | undefined
  return (_: unknown, { skip }: { skip: boolean }): object => {
    const current = skip ? undefined : answer()
    last = current ?? last

    return { data: last, currentData: current, isFetching: !skip && current === undefined, refetch: mockRefetchCheck }
  }
}

const select = (label: string, value: string): void => {
  fireEvent.change(screen.getByLabelText(label), { target: { value } })
}

const pickField = (column: string, field: string): void => {
  fireEvent.click(screen.getByRole('button', { name: `Field for ${column}` }))
  const panel = screen.getByRole('complementary', { name: `Column ${column}` })
  fireEvent.click(within(panel).getByRole('treeitem', { name: field }))
  fireEvent.click(within(panel).getAllByRole('button', { name: 'Close' })[0])
}

const fieldOf = (column: string): string => screen.getByRole('button', { name: `Field for ${column}` }).textContent ?? ''

const nextButton = (): HTMLElement => screen.getByRole('button', { name: /^Next(: Preview)?$/ })

const chooseWhatToMatchBy = (): void => {
  select('Field', 'sku')
  select('from column', 'Artikelnr')
}

beforeEach(() => {
  mockCloseWidget.mockImplementation(() => { closeTab() })
  mockClasses.mockReturnValue({ data: { items: [{ id: 'PROD', name: 'Product' }] }, isLoading: false })
  mockLoadMatchFields.mockReturnValue({
    currentData: { attributes: [{ key: 'sku', title: 'SKU' }, { key: 'name', title: 'Name', localized: true }] },
    isFetching: false
  })
  mockDeleteFile.mockResolvedValue({ data: undefined })
  mockLoadMapping.mockResolvedValue({ data: mappingAnswer })
  mockStartCheck.mockResolvedValue({ data: { jobRunId: 41 } })
  mockLoadCheckStatus.mockResolvedValue({ data: checkStatus() })
  mockLoadCheckSummary.mockImplementation(cachedQuery(() => checkSummary))
  mockListCheckRows.mockImplementation(cachedQuery(() => checkedRows))
  mockAbortCheck.mockResolvedValue({ data: undefined })
  mockStartRun.mockResolvedValue({ data: {} })
  mockDiscardRun.mockResolvedValue({ data: undefined })
  mockLoadRun.mockImplementation(() => ({ data: undefined, refetch: mockRefetchRun }))
  mockMergeLeavingOut.mockResolvedValue({ data: {} })
  mockWithdrawRun.mockResolvedValue({ data: undefined })
  mockListWaitingRuns.mockReturnValue({ data: { items: [] } })
  mockListConfigurations.mockImplementation((_: unknown, { skip }: { skip: boolean }) => skip
    ? { data: undefined, isFetching: false, isError: false }
    : { data: { configurations: [productsConfiguration, closedConfiguration] }, isFetching: false, isError: false })
})

afterEach(() => {
  cleanup()
  jest.resetAllMocks()
})

describe('the file step without a file', () => {
  it('names the folder and shows the first step, the drop zone and the objects panel', () => {
    renderTab()

    expect(importTabState(TAB_ID)).toEqual({ inProgress: false, title: 'Import file into Products / Outdoor' })
    expect(screen.getByText('File', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
    expect(screen.getByLabelText('drop zone')).toBeTruthy()
    expect(screen.getByRole('region', { name: 'Data objects' })).toBeTruthy()
    expect(screen.getByText('Found data objects are updated where they are.')).toBeTruthy()
    expect(screen.getByText('Empty: the folder you clicked.')).toBeTruthy()
  })

  it('names the root folder by its label, as it has no path', () => {
    renderTab('/')

    expect(importTabState(TAB_ID).title).toBe('Import file into Home')
  })

  it('has no column to choose yet and cannot go on', () => {
    renderTab()

    const column = screen.getByLabelText<HTMLSelectElement>('from column')
    expect(column.disabled).toBe(true)
    expect(within(column).getByText('after the file')).toBeTruthy()
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })

  it('takes the only class there is', () => {
    renderTab()

    expect(screen.getByLabelText<HTMLSelectElement>('Class').value).toBe('PROD')
  })

  it('leaves the choice among several classes', () => {
    mockClasses.mockReturnValue({ data: { items: [{ id: 'PROD', name: 'Product' }, { id: 'CAT', name: 'Category' }] }, isLoading: false })

    renderTab()

    expect(screen.getByLabelText<HTMLSelectElement>('Class').value).toBe('')
  })

  it('offers the fields of the chosen class, without localized ones', () => {
    renderTab()

    expect(mockLoadMatchFields).toHaveBeenLastCalledWith({ classId: 'PROD' }, { skip: false })
    const field = screen.getByLabelText<HTMLSelectElement>('Field')
    expect(within(field).getByText('SKU')).toBeTruthy()
    expect(within(field).queryByText('Name')).toBeNull()
  })

  it('loads no fields before a class is chosen', () => {
    mockClasses.mockReturnValue({ data: { items: [] }, isLoading: false })

    renderTab()

    expect(mockLoadMatchFields).toHaveBeenLastCalledWith({ classId: '' }, { skip: true })
  })

  it('forgets the field when another class is chosen', () => {
    mockClasses.mockReturnValue({ data: { items: [{ id: 'PROD', name: 'Product' }, { id: 'CAT', name: 'Category' }] }, isLoading: false })
    renderTab()
    select('Class', 'PROD')
    select('Field', 'sku')

    select('Class', 'CAT')

    expect(screen.getByLabelText<HTMLSelectElement>('Field').value).toBe('')
  })
})

describe('while the fields of another class load', () => {
  it('offers none of the previous class, so none of them can be chosen', () => {
    mockLoadMatchFields.mockReturnValue({
      data: { attributes: [{ key: 'sku', title: 'SKU' }] },
      currentData: undefined,
      isFetching: true
    })

    renderTab()

    expect(within(screen.getByLabelText('Field')).queryByText('SKU')).toBeNull()
  })
})

describe('uploading', () => {
  it('posts to the folder and shows the progress, without the objects panel', () => {
    renderTab()

    const running = dropFile('northhike-autumn.xlsx')
    act(() => { running.progress(54000, 84000) })

    expect(mockUploadFile.mock.calls[0][1]).toBe(77)
    expect(screen.getByText('northhike-autumn.xlsx')).toBeTruthy()
    expect(screen.getByText('XLSX')).toBeTruthy()
    expect(screen.getByText('64 % · 54 of 84 KB')).toBeTruthy()
    expect(screen.getByRole<HTMLProgressElement>('progressbar').value).toBe(64)
    expect(screen.queryByRole('region', { name: 'Data objects' })).toBeNull()
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })

  it('can be cancelled, which leaves nothing to delete', async () => {
    renderTab()
    const running = dropFile('prices.csv')

    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Cancel upload' })) })

    expect(running.abort).toHaveBeenCalled()
    expect(mockDeleteFile).not.toHaveBeenCalled()
    expect(mockTrackError).not.toHaveBeenCalled()
    expect(screen.getByLabelText('drop zone')).toBeTruthy()
  })

  it('is aborted when the tab closes', async () => {
    renderTab()
    const running = dropFile('prices.csv')

    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Cancel' })) })

    expect(running.abort).toHaveBeenCalled()
    expect(mockCloseWidget).toHaveBeenCalledWith(TAB_ID)
  })

  it('is aborted when the tab goes away', async () => {
    renderTab()
    const running = dropFile('prices.csv')

    await act(async () => { cleanup() })

    expect(running.abort).toHaveBeenCalled()
  })

  it('ignores an answer that arrives after it was cancelled', async () => {
    renderTab()
    const running = dropFile('prices.csv')
    running.abort.mockImplementation(() => undefined)

    fireEvent.click(screen.getByRole('button', { name: 'Cancel upload' }))
    await act(async () => { running.resolve(csv) })

    expect(screen.getByLabelText('drop zone')).toBeTruthy()
    expect(screen.queryByText('prices.csv')).toBeNull()
  })

  it('reports a refusal of the server and starts over', async () => {
    renderTab()
    const running = dropFile('prices.csv')

    await act(async () => { running.reject(new UploadFailed({ message: 'Access denied' })) })

    expect(mockTrackError.mock.calls[0][0].details).toEqual({ status: 500, data: { message: 'Access denied' } })
    expect(screen.getByLabelText('drop zone')).toBeTruthy()
  })

  it('reports a broken connection and starts over', async () => {
    renderTab()
    const running = dropFile('prices.csv')

    await act(async () => { running.reject(new UploadFailed(null)) })

    expect(mockTrackError.mock.calls[0][0].message).toBe('The file could not be uploaded')
    expect(screen.getByLabelText('drop zone')).toBeTruthy()
  })
})

describe('a CSV the server read', () => {
  it('shows its numbers, its settings and its first rows', async () => {
    renderTab()

    await dropAndRead(csv)

    expect(screen.getByText('312 rows · 2 columns · 21 KB')).toBeTruthy()
    expect(within(screen.getByLabelText('Delimiter')).getByText('; Semicolon (detected)')).toBeTruthy()
    expect(within(screen.getByLabelText('Delimiter')).getByText(', Comma')).toBeTruthy()
    expect(screen.getByLabelText<HTMLSelectElement>('Delimiter').value).toBe(';')
    expect(screen.getByLabelText<HTMLInputElement>('Enclosure').value).toBe('"')
    expect(screen.getByLabelText<HTMLInputElement>('Escape').value).toBe('\\')
    expect(screen.getByLabelText<HTMLInputElement>('in the first row').checked).toBe(true)
    expect(screen.getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual(['Artikelnr', 'Bezeichnung'])
    expect(screen.getAllByRole('cell').map((cell) => cell.textContent)).toEqual(['NH-1001', 'Trail jacket', 'NH-1002', ''])
  })

  it('goes on once the class and what to match by are chosen', async () => {
    renderTab()
    await dropAndRead(csv)
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)

    chooseWhatToMatchBy()

    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
  })

  it('matches by the object id with a column and no field', async () => {
    renderTab()
    await dropAndRead(csv)

    fireEvent.click(screen.getByRole('radio', { name: 'Data object ID' }))
    expect(screen.queryByLabelText('Field')).toBeNull()
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)

    select('from column', 'Artikelnr')

    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
  })

  it('cannot go on without rows', async () => {
    renderTab()
    await dropAndRead({ ...csv, rowCount: 0, firstRows: [] })

    chooseWhatToMatchBy()

    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })

  it('moves on to the mapping and back, keeping what was chosen', async () => {
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()

    await act(async () => { fireEvent.click(nextButton()) })

    expect(screen.getByText('Mapping', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
    expect(screen.queryByRole('region', { name: 'File' })).toBeNull()

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))

    expect(screen.getByText('File', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
    expect(screen.getByLabelText<HTMLSelectElement>('from column').value).toBe('Artikelnr')
    expect(screen.getByText('312 rows · 2 columns · 21 KB')).toBeTruthy()
    expect(mockDeleteFile).not.toHaveBeenCalled()
  })

  it('keeps the chosen folder for new objects', async () => {
    renderTab()
    await dropAndRead(csv)

    fireEvent.change(screen.getByLabelText('folder'), { target: { value: '/Products/New' } })

    expect(screen.getByLabelText<HTMLInputElement>('folder').value).toBe('/Products/New')
  })
})

describe('changing the settings', () => {
  it('reads the file again with them', async () => {
    mockInspectFile.mockResolvedValue({ data: { ...csv, delimiter: ',' } })
    renderTab()
    await dropAndRead(csv)

    await act(async () => { select('Delimiter', ',') })

    expect(mockInspectFile).toHaveBeenCalledWith({
      fileId: 'file-1',
      bundleDataImporterAdHocImportFileSettings: { delimiter: ',', enclosure: '"', escape: '\\', hasHeaderRow: true, sheetName: undefined }
    })
    expect(screen.getByLabelText<HTMLSelectElement>('Delimiter').value).toBe(',')
  })

  it('reads again for an enclosure, an empty escape and the first row', async () => {
    mockInspectFile.mockResolvedValue({ data: csv })
    renderTab()
    await dropAndRead(csv)

    await act(async () => { fireEvent.change(screen.getByLabelText('Enclosure'), { target: { value: "'" } }) })
    expect(mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings.enclosure).toBe("'")

    await act(async () => { fireEvent.change(screen.getByLabelText('Escape'), { target: { value: '' } }) })
    expect(mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings.escape).toBe('')

    await act(async () => { fireEvent.click(screen.getByLabelText('in the first row')) })
    expect(mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings.hasHeaderRow).toBe(false)
  })

  it('does not read again while the enclosure is empty', async () => {
    renderTab()
    await dropAndRead(csv)

    await act(async () => { fireEvent.change(screen.getByLabelText('Enclosure'), { target: { value: '' } }) })

    expect(mockInspectFile).not.toHaveBeenCalled()
    expect(screen.getByLabelText<HTMLInputElement>('Enclosure').value).toBe('')
  })

  it('shows the enclosure again when it is left empty', async () => {
    renderTab()
    await dropAndRead(csv)

    await act(async () => { fireEvent.change(screen.getByLabelText('Enclosure'), { target: { value: '' } }) })
    await act(async () => { fireEvent.blur(screen.getByLabelText('Enclosure')) })

    expect(screen.getByLabelText<HTMLInputElement>('Enclosure').value).toBe('"')
    expect(mockInspectFile).not.toHaveBeenCalled()
  })

  it('keeps a change another one follows before the answer came, and shows what the server read', async () => {
    const answers: Array<(value: unknown) => void> = []
    mockInspectFile.mockImplementation(async () => await new Promise((resolve) => { answers.push(resolve) }))
    renderTab()
    await dropAndRead(csv)

    await act(async () => { fireEvent.change(screen.getByLabelText('Enclosure'), { target: { value: "'" } }) })
    await act(async () => { fireEvent.click(screen.getByLabelText('in the first row')) })

    const settings = mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings
    expect(settings.enclosure).toBe("'")
    expect(settings.hasHeaderRow).toBe(false)

    await act(async () => { answers[0]({ data: csv }) })
    expect(screen.getByLabelText<HTMLInputElement>('Enclosure').value).toBe("'")

    await act(async () => { answers[1]({ data: { ...csv, enclosure: '~', hasHeaderRow: false } }) })
    expect(screen.getByLabelText<HTMLInputElement>('Enclosure').value).toBe('~')
  })

  it('builds the next change on the answer, once it came', async () => {
    mockInspectFile.mockResolvedValue({ data: { ...csv, enclosure: '~' } })
    renderTab()
    await dropAndRead(csv)

    await act(async () => { fireEvent.change(screen.getByLabelText('Enclosure'), { target: { value: "'" } }) })
    await act(async () => { select('Delimiter', ',') })

    expect(mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings.enclosure).toBe('~')
  })

  it('forgets a pending change with the file it was for', async () => {
    mockInspectFile.mockReturnValueOnce(new Promise(() => undefined))
    renderTab()
    await dropAndRead(csv)
    await act(async () => { fireEvent.change(screen.getByLabelText('Enclosure'), { target: { value: "'" } }) })

    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Remove file' })) })
    await dropAndRead(csv)

    mockInspectFile.mockResolvedValue({ data: csv })
    await act(async () => { select('Delimiter', ',') })
    expect(mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings.enclosure).toBe('"')
  })

  it('cannot go on while the file is being read', async () => {
    let answer: (value: unknown) => void = () => undefined
    mockInspectFile.mockReturnValue(new Promise((resolve) => { answer = resolve }))
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()

    await act(async () => { select('Delimiter', ',') })

    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
    expect(screen.getByRole('table').getAttribute('aria-busy')).toBe('true')

    await act(async () => { answer({ data: csv }) })

    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
  })

  it('takes only the answer to the latest settings', async () => {
    const answers: Array<(value: unknown) => void> = []
    mockInspectFile.mockImplementation(async () => await new Promise((resolve) => { answers.push(resolve) }))
    renderTab()
    await dropAndRead(csv)

    await act(async () => { select('Delimiter', ',') })
    await act(async () => { select('Delimiter', '|') })

    await act(async () => { answers[1]({ data: { ...csv, delimiter: '|' } }) })
    await act(async () => { answers[0]({ data: { ...csv, delimiter: ',' } }) })

    expect(screen.getByLabelText<HTMLSelectElement>('Delimiter').value).toBe('|')
  })

  it('forgets a matched column the file no longer has', async () => {
    mockInspectFile.mockResolvedValue({ data: { ...csv, hasHeaderRow: false, columns: [{ dataIndex: '0', label: '0' }], firstRows: [] } })
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()

    await act(async () => { fireEvent.click(screen.getByLabelText('in the first row')) })

    expect(screen.getByLabelText<HTMLSelectElement>('from column').value).toBe('')
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })

  it('keeps the settings of a file they make unreadable, so they can be changed back', async () => {
    mockInspectFile.mockResolvedValue({ data: { ...csv, refusal: 'unreadable', columns: [], firstRows: [] } })
    renderTab()
    await dropAndRead(csv)

    await act(async () => { select('Delimiter', ',') })

    expect(within(screen.getByRole('alert')).getByText('This file cannot be read as CSV.')).toBeTruthy()
    expect(screen.getByLabelText('Delimiter')).toBeTruthy()
    expect(screen.queryByRole('table')).toBeNull()
    expect(screen.queryByRole('region', { name: 'Data objects' })).toBeNull()
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })

  it('ignores an answer that arrives after the file was removed', async () => {
    let answer: (value: unknown) => void = () => undefined
    mockInspectFile.mockReturnValue(new Promise((resolve) => { answer = resolve }))
    renderTab()
    await dropAndRead(csv)
    await act(async () => { select('Delimiter', ',') })

    fireEvent.click(screen.getByRole('button', { name: 'Remove file' }))
    await act(async () => { answer({ data: csv }) })

    expect(screen.getByLabelText('drop zone')).toBeTruthy()
  })

  it('starts over when the file is gone', async () => {
    mockInspectFile.mockResolvedValue({ error: { status: 404, data: {} } })
    renderTab()
    await dropAndRead(csv)

    await act(async () => { select('Delimiter', ',') })

    expect(mockTrackError).toHaveBeenCalled()
    expect(screen.getByLabelText('drop zone')).toBeTruthy()
  })
})

describe('a read that fails while the file may still be there', () => {
  const failingRead = async (): Promise<void> => {
    renderTab()
    await dropAndRead(csv)
    mockInspectFile.mockResolvedValue({ error: { status: 500, data: {} } })
  }

  it('keeps the file, its settings and its first rows, and reports the error', async () => {
    await failingRead()

    select('Delimiter', ',')
    await act(async () => {})

    expect(mockTrackError).toHaveBeenCalledTimes(1)
    expect(screen.getByText('prices.csv')).toBeTruthy()
    expect(screen.getByLabelText<HTMLSelectElement>('Delimiter').value).toBe(';')
    expect(screen.getByText('NH-1001')).toBeTruthy()
    expect(screen.queryByLabelText('drop zone')).toBeNull()
  })

  it('keeps it after a broken connection as well', async () => {
    renderTab()
    await dropAndRead(csv)
    mockInspectFile.mockResolvedValue({ error: { status: 'FETCH_ERROR', error: 'offline' } })

    select('Delimiter', ',')
    await act(async () => {})

    expect(screen.getByText('prices.csv')).toBeTruthy()
    expect(screen.queryByLabelText('drop zone')).toBeNull()
  })

  it('brings a typed character back to the one last read', async () => {
    await failingRead()

    fireEvent.change(screen.getByLabelText('Enclosure'), { target: { value: '~' } })
    await act(async () => {})

    expect(screen.getByLabelText<HTMLInputElement>('Enclosure').value).toBe('"')
  })

  it('reads again from the settings last read, and deletes the file on leaving', async () => {
    await failingRead()
    select('Delimiter', ',')
    await act(async () => {})

    mockInspectFile.mockResolvedValue({ data: csv })
    fireEvent.change(screen.getByLabelText('Enclosure'), { target: { value: '~' } })
    await act(async () => {})

    const settings = mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings
    expect(settings.delimiter).toBe(';')
    expect(settings.enclosure).toBe('~')

    closeTab()

    expect(mockDeleteFile).toHaveBeenCalledWith({ fileId: 'file-1' })
  })
})

describe('an XLSX the server read', () => {
  it('offers its sheets and shows every column of the first rows', async () => {
    renderTab()

    await dropAndRead(xlsx, 'northhike-autumn.xlsx', 84000)

    expect(screen.getByText('312 rows · 14 columns · 84 KB')).toBeTruthy()
    expect(screen.queryByLabelText('Delimiter')).toBeNull()
    expect(screen.getByLabelText<HTMLSelectElement>('Sheet').value).toBe('Products')
    expect(screen.getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual([
      ...Array.from({ length: 14 }, (_, position) => `Column ${position}`)
    ])
  })

  it('shows the values of the first rows in every column', async () => {
    const values = Array.from({ length: 14 }, (_, position) => `value ${position}`)
    renderTab()

    await dropAndRead({ ...xlsx, firstRows: [values] }, 'northhike-autumn.xlsx', 84000)

    expect(within(screen.getAllByRole('row')[1]).getAllByRole('cell').map((cell) => cell.textContent)).toEqual([
      ...values
    ])
  })

  it('reads the chosen sheet', async () => {
    mockInspectFile.mockResolvedValue({ data: { ...xlsx, sheetName: 'Prices' } })
    renderTab()
    await dropAndRead(xlsx, 'northhike-autumn.xlsx')

    await act(async () => { select('Sheet', 'Prices') })

    expect(mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings.sheetName).toBe('Prices')
    expect(screen.getByLabelText<HTMLSelectElement>('Sheet').value).toBe('Prices')
  })

  it('reads the first row with its switch', async () => {
    mockInspectFile.mockResolvedValue({ data: { ...xlsx, hasHeaderRow: false } })
    renderTab()
    await dropAndRead(xlsx, 'northhike-autumn.xlsx')

    await act(async () => { fireEvent.click(screen.getByLabelText('in the first row')) })

    expect(mockInspectFile.mock.lastCall[0].bundleDataImporterAdHocImportFileSettings.hasHeaderRow).toBe(false)
  })

  describe('with a column chosen to match by', () => {
    const chooseFirstColumn = async (first: InspectedFile): Promise<void> => {
      renderTab()
      await dropAndRead(first, 'northhike-autumn.xlsx')
      select('Field', 'sku')
      select('from column', '0')
    }

    it('forgets it when the chosen sheet has another column at its position', async () => {
      mockInspectFile.mockResolvedValue({ data: { ...xlsx, sheetName: 'Prices', columns: [{ dataIndex: '0', label: 'price' }] } })
      await chooseFirstColumn({ ...xlsx, columns: [{ dataIndex: '0', label: 'sku' }] })

      await act(async () => { select('Sheet', 'Prices') })

      expect(screen.getByLabelText<HTMLSelectElement>('from column').value).toBe('')
      expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
    })

    it('keeps it when the chosen sheet has the same column at its position', async () => {
      mockInspectFile.mockResolvedValue({ data: { ...xlsx, sheetName: 'Prices', columns: [{ dataIndex: '0', label: 'sku' }] } })
      await chooseFirstColumn({ ...xlsx, columns: [{ dataIndex: '0', label: 'sku' }] })

      await act(async () => { select('Sheet', 'Prices') })

      expect(screen.getByLabelText<HTMLSelectElement>('from column').value).toBe('0')
      expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
    })

    it('forgets it on another sheet when the columns have no names', async () => {
      const columns = [{ dataIndex: '0', label: '0' }]
      mockInspectFile.mockResolvedValue({ data: { ...xlsx, hasHeaderRow: false, sheetName: 'Prices', columns } })
      await chooseFirstColumn({ ...xlsx, hasHeaderRow: false, columns })

      await act(async () => { select('Sheet', 'Prices') })

      expect(screen.getByLabelText<HTMLSelectElement>('from column').value).toBe('')
    })

    it('does not offer it for the next file after the file was removed', async () => {
      await chooseFirstColumn(xlsx)

      fireEvent.click(screen.getByRole('button', { name: 'Remove file' }))
      await dropAndRead(xlsx, 'another.xlsx')

      expect(screen.getByLabelText<HTMLSelectElement>('from column').value).toBe('')
      expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
    })

    it('does not offer it for the next file after the file was gone', async () => {
      mockInspectFile.mockResolvedValue({ error: { status: 404, data: {} } })
      await chooseFirstColumn(xlsx)

      await act(async () => { select('Sheet', 'Prices') })
      await dropAndRead(xlsx, 'another.xlsx')

      expect(screen.getByLabelText<HTMLSelectElement>('from column').value).toBe('')
    })
  })

  it('keeps the sheets of a workbook whose first sheet reaches too far', async () => {
    renderTab()

    await dropAndRead({ ...xlsx, refusal: 'too-many-cells', rowCount: 0, columns: [] }, 'catalogue.xlsx')

    expect(within(screen.getByRole('alert')).getByText('This sheet reaches too far for an ad hoc import.')).toBeTruthy()
    expect(screen.getByLabelText('Sheet')).toBeTruthy()
  })
})

describe('a refused file', () => {
  it('that reaches too far shows its size and offers nothing else', async () => {
    renderTab()

    await dropAndRead(refused({ type: 'xlsx', refusal: 'too-many-cells' }), 'northhike-full-catalogue.xlsx', 2100000)

    expect(screen.getByText('2.1 MB')).toBeTruthy()
    expect(screen.getByRole('alert').textContent).toContain('This sheet reaches too far for an ad hoc import.')
    expect(screen.queryByLabelText('Sheet')).toBeNull()
    expect(screen.queryByRole('table')).toBeNull()
    expect(screen.queryByRole('region', { name: 'Data objects' })).toBeNull()
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })

  it('that reaches too far says so and points to a configuration', async () => {
    renderTab()
    await dropAndRead(refused({ type: 'xlsx', refusal: 'too-many-cells' }), 'sparse.xlsx')

    expect(screen.getByRole('alert').textContent).toContain('This sheet reaches too far for an ad hoc import.')
    expect(screen.getByRole('alert').textContent).toContain('Split the file, or import it with a Data Importer configuration in the Data Hub.')
  })

  it('that cannot be read names its type', async () => {
    renderTab()

    await dropAndRead(refused({ type: 'xlsx', refusal: 'unreadable' }), 'broken.xlsx', 2100000)

    expect(screen.getByText('2.1 MB')).toBeTruthy()
    expect(within(screen.getByRole('alert')).getByText('This file cannot be read as XLSX.')).toBeTruthy()
  })

  it('of another format the server found says which ones are taken', async () => {
    renderTab()

    await dropAndRead(refused({ type: null, refusal: 'wrong-format' }))

    expect(within(screen.getByRole('alert')).getByText('Only XLSX and CSV files can be imported.')).toBeTruthy()
  })

  it('of another format is refused without uploading it', () => {
    renderTab()

    fireEvent.change(screen.getByLabelText('drop zone'), { target: { files: [new File(['x'], 'catalogue.pdf')] } })

    expect(mockUploadFile).not.toHaveBeenCalled()
    expect(within(screen.getByRole('alert')).getByText('Only XLSX and CSV files can be imported.')).toBeTruthy()
    expect(screen.getByText('PDF')).toBeTruthy()
  })

  it('can be removed without a delete, as nothing was kept, to try another', async () => {
    renderTab()
    await dropAndRead(refused({ type: 'xlsx', refusal: 'too-many-cells' }), 'big.xlsx')

    fireEvent.click(screen.getByRole('button', { name: 'Remove file' }))

    expect(mockDeleteFile).not.toHaveBeenCalled()
    expect(screen.getByLabelText('drop zone')).toBeTruthy()
    expect(screen.getByRole('region', { name: 'Data objects' })).toBeTruthy()
  })
})

describe('leaving', () => {
  it('removing the file deletes it and starts over', async () => {
    renderTab()
    await dropAndRead(csv)

    fireEvent.click(screen.getByRole('button', { name: 'Remove file' }))

    expect(mockDeleteFile).toHaveBeenCalledWith({ fileId: 'file-1' })
    expect(screen.getByLabelText('drop zone')).toBeTruthy()
    expect(mockCloseWidget).not.toHaveBeenCalled()
  })

  it('Cancel closes the tab and deletes the file', async () => {
    renderTab()
    await dropAndRead(csv)

    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }))

    expect(mockCloseWidget).toHaveBeenCalledWith(TAB_ID)
    expect(mockDeleteFile).toHaveBeenCalledWith({ fileId: 'file-1' })
  })

  it('closing the tab deletes the file', async () => {
    renderTab()
    await dropAndRead(csv)

    closeTab()

    expect(mockDeleteFile).toHaveBeenCalledWith({ fileId: 'file-1' })
  })

  it('reports a file that could not be deleted', async () => {
    mockDeleteFile.mockResolvedValue({ error: { status: 500, data: {} } })
    renderTab()
    await dropAndRead(csv)

    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }))

    await waitFor(() => { expect(mockTrackError).toHaveBeenCalled() })
  })

  it('closing without a file deletes nothing', () => {
    renderTab()

    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }))

    expect(mockDeleteFile).not.toHaveBeenCalled()
    expect(mockCloseWidget).toHaveBeenCalledWith(TAB_ID)
  })

  // the tab's title asks before it closes while the import is in progress
  it('is in progress from the upload on', async () => {
    renderTab()
    expect(importTabState(TAB_ID).inProgress).toBe(false)

    const running = dropFile('prices.csv')
    expect(importTabState(TAB_ID).inProgress).toBe(true)

    await act(async () => { running.resolve(csv) })
    expect(importTabState(TAB_ID).inProgress).toBe(true)
  })

  it('is not in progress with a file the server refused, which it does not keep', async () => {
    renderTab()
    await dropAndRead(refused({ type: null, refusal: 'wrong-format' }))

    expect(importTabState(TAB_ID).inProgress).toBe(false)
  })

  it('is no longer in progress once the file is removed', async () => {
    renderTab()
    await dropAndRead(csv)

    fireEvent.click(screen.getByRole('button', { name: 'Remove file' }))

    expect(importTabState(TAB_ID).inProgress).toBe(false)
  })

  it('aborts an upload as the tab closes', () => {
    renderTab()
    const running = dropFile('prices.csv')

    closeTab()

    expect(running.abort).toHaveBeenCalled()
    expect(importTabState(TAB_ID)).toEqual({ inProgress: false })
  })
})

describe('the mapping step', () => {
  const toMapping = async (): Promise<void> => {
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()
    await act(async () => { fireEvent.click(nextButton()) })
  }

  it('says in the footer whether every column is decided', async () => {
    await toMapping()

    expect(screen.getByText('Every column is decided')).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'Field for Bezeichnung' }))
    fireEvent.click(within(screen.getByRole('complementary', { name: 'Column Bezeichnung' })).getByRole('button', { name: 'Remove field' }))

    expect(screen.getByText('1 column not decided yet: choose a field or “Skip”')).toBeTruthy()
  })

  it('names the file in the title from the mapping on', async () => {
    await toMapping()

    expect(importTabState(TAB_ID).title).toBe('Import prices.csv into Products / Outdoor')
  })

  it('asks for the mapping of the class with the columns of the file and shows a row per column', async () => {
    await toMapping()

    expect(mockLoadMapping).toHaveBeenCalledWith({
      bundleDataImporterMappingSuggestionParameters: {
        classId: 'PROD',
        columns: [{ index: 'Artikelnr', label: 'Artikelnr' }, { index: 'Bezeichnung', label: 'Bezeichnung' }]
      }
    })
    expect(within(screen.getByRole('list', { name: 'Columns of the file' })).getAllByRole('listitem')).toHaveLength(2)
    expect(fieldOf('Bezeichnung')).toContain('Title')
    expect(screen.getByText('auto')).toBeTruthy()
  })

  it('shows that it loads until the answer comes', async () => {
    let answer: (value: unknown) => void = () => {}
    mockLoadMapping.mockReturnValue(new Promise((resolve) => { answer = resolve }))
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()
    fireEvent.click(nextButton())

    expect(document.querySelector('[aria-busy="true"]')).not.toBeNull()
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)

    await act(async () => { answer({ data: mappingAnswer }) })

    // the table is there; only what a column is stored as may still load, in its own cell
    const rows = screen.getByRole('list', { name: 'Columns of the file' })
    expect([...document.querySelectorAll('[aria-busy="true"]')].filter((busy) => !rows.contains(busy))).toEqual([])
  })

  it('goes on to the preview once a column is imported', async () => {
    await toMapping()

    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
    fireEvent.click(screen.getByRole('button', { name: 'Don’t import Bezeichnung' }))
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)

    fireEvent.click(screen.getByRole('button', { name: /Not imported \(1\)/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Restore Bezeichnung' }))
    pickField('Bezeichnung', 'Title')
    await act(async () => { fireEvent.click(nextButton()) })

    expect(screen.getByText('Preview', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
  })

  // the check refuses the whole file for such a column, so the step holds until it fits or is left out
  it('holds on a column whose values do not fit its field, marks it and offers its transformations', async () => {
    await toMapping()

    pickField('Bezeichnung', 'Image')

    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
    expect(screen.getByRole('img', { name: 'Cannot go into its field yet' })).toBeTruthy()
    expect(screen.getByText('1 column cannot go into its field: add a transformation, choose another field or “Skip”')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Transformations of Bezeichnung' })).toBeTruthy()

    pickField('Bezeichnung', 'Title')

    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
    expect(screen.queryByRole('img', { name: 'Cannot go into its field yet' })).toBeNull()
  })

  it('keeps the mapping when going back and on with nothing changed', async () => {
    await toMapping()
    fireEvent.click(screen.getByRole('button', { name: 'Don’t import Bezeichnung' }))

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    await act(async () => { fireEvent.click(nextButton()) })

    expect(mockLoadMapping).toHaveBeenCalledTimes(1)
    expect(screen.getByRole('button', { name: /Not imported \(1\)/ })).toBeTruthy()
  })

  it('makes a new mapping for another column to match by', async () => {
    await toMapping()
    fireEvent.click(screen.getByRole('button', { name: 'Don’t import Bezeichnung' }))

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    select('from column', 'Bezeichnung')
    await act(async () => { fireEvent.click(nextButton()) })

    expect(mockLoadMapping).toHaveBeenCalledTimes(2)
    expect(screen.queryByRole('button', { name: /Not imported \(1\)/ })).toBeNull()
    // the column that finds the objects has no field to change and cannot be left out
    expect(screen.queryByRole('button', { name: 'Field for Bezeichnung' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Don’t import Bezeichnung' })).toBeNull()
  })

  describe('of a workbook read again from another sheet', () => {
    const sku = { dataIndex: '0', label: 'sku' }
    const name = { dataIndex: '1', label: 'name' }
    const toSheetMapping = async (first: InspectedFile): Promise<void> => {
      renderTab()
      await dropAndRead(first, 'northhike-autumn.xlsx')
      select('Field', 'sku')
      select('from column', '0')
      await act(async () => { fireEvent.click(nextButton()) })
      pickField('name', 'Title')
      fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    }

    it('keeps the choices for the same column names and shows the values of that sheet', async () => {
      const products = { ...xlsx, columns: [sku, name], firstRows: [['NH-1', 'Trail jacket']] }
      mockInspectFile.mockResolvedValue({ data: { ...products, sheetName: 'Prices', firstRows: [['NH-1', 'Rain coat']] } })
      await toSheetMapping(products)

      await act(async () => { select('Sheet', 'Prices') })
      await act(async () => { fireEvent.click(nextButton()) })

      expect(mockLoadMapping).toHaveBeenCalledTimes(1)
      expect(fieldOf('name')).toContain('Title')
      expect(screen.getByText('e.g. “Rain coat”')).toBeTruthy()
      expect(screen.queryByText('e.g. “Trail jacket”')).toBeNull()
    })

    it('makes a new mapping when the columns have no names, even for the same match column', async () => {
      const headerless = { ...xlsx, hasHeaderRow: false, columns: [{ dataIndex: '0', label: '0' }, { dataIndex: '1', label: '1' }] }
      mockInspectFile.mockResolvedValue({ data: { ...headerless, sheetName: 'Prices' } })
      renderTab()
      await dropAndRead(headerless, 'northhike-autumn.xlsx')
      select('Field', 'sku')
      select('from column', '0')
      await act(async () => { fireEvent.click(nextButton()) })
      pickField('1', 'Title')
      fireEvent.click(screen.getByRole('button', { name: 'Back' }))

      await act(async () => { select('Sheet', 'Prices') })
      select('from column', '0')
      await act(async () => { fireEvent.click(nextButton()) })

      expect(mockLoadMapping).toHaveBeenCalledTimes(2)
      expect(fieldOf('1')).toBe('Choose field')
    })
  })

  it('takes only the answer to the mapping asked for last', async () => {
    const answers: Array<(value: unknown) => void> = []
    mockLoadMapping.mockImplementation(async () => await new Promise((resolve) => { answers.push(resolve) }))
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()
    fireEvent.click(nextButton())
    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    select('from column', 'Bezeichnung')
    fireEvent.click(nextButton())

    await act(async () => { answers[1]({ data: { fields: mappingAnswer.fields, suggestions: [] } }) })
    await act(async () => { answers[0]({ data: mappingAnswer }) })

    expect(screen.queryByText('auto')).toBeNull()
    expect(fieldOf('Artikelnr')).toBe('Choose field')
    // as the design: a plus before the label
    expect(screen.getByRole('button', { name: 'Field for Artikelnr' }).querySelector('[data-icon="new"]')).not.toBeNull()
  })

  it('reports a mapping that could not be loaded and cannot go on', async () => {
    mockLoadMapping.mockResolvedValue({ error: { status: 403, data: {} } })
    await toMapping()

    expect(mockTrackError).toHaveBeenCalled()
    expect(screen.queryByRole('list', { name: 'Columns of the file' })).toBeNull()
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })
})

describe('the mapping step with a configuration', () => {
  const chooseConfiguration = (name: string): void => {
    fireEvent.click(screen.getByRole('radio', { name }))
  }

  const toConfiguration = async (inspected: InspectedFile = csv): Promise<void> => {
    renderTab()
    await dropAndRead(inspected)
    chooseWhatToMatchBy()
    await act(async () => { fireEvent.click(nextButton()) })
    fireEvent.click(screen.getByRole('radio', { name: 'Use a Data Importer configuration' }))
  }

  it('loads the configurations only once they are to be used', async () => {
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()
    await act(async () => { fireEvent.click(nextButton()) })

    expect(mockListConfigurations).toHaveBeenLastCalledWith(undefined, { skip: true, refetchOnMountOrArgChange: true })

    fireEvent.click(screen.getByRole('radio', { name: 'Use a Data Importer configuration' }))

    expect(mockListConfigurations).toHaveBeenLastCalledWith(undefined, { skip: false, refetchOnMountOrArgChange: true })
    expect(screen.getByRole('radiogroup', { name: /^Data Importer configurations/ })).toBeTruthy()
  })

  it('names the preview as the next step on the mapping step', async () => {
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()

    expect(screen.getByRole('button', { name: 'Next' })).toBeTruthy()
    await act(async () => { fireEvent.click(nextButton()) })
    expect(screen.getByRole('button', { name: 'Next: Preview' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Next' })).toBeNull()
  })

  it('goes on to the preview only once one it can use is chosen', async () => {
    await toConfiguration()

    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
    chooseConfiguration('closed')
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)

    chooseConfiguration('products')
    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
    await act(async () => { fireEvent.click(nextButton()) })

    expect(screen.getByText('Preview', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
  })

  it('cannot go on with the chosen one while the list is refreshed or after the refresh failed', async () => {
    await toConfiguration()
    chooseConfiguration('products')
    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)

    const kept = { data: { configurations: [productsConfiguration, closedConfiguration] } }
    mockListConfigurations.mockImplementation(() => ({ ...kept, isFetching: true, isError: false }))
    fireEvent.click(screen.getByRole('radio', { name: 'Map the columns here' }))
    fireEvent.click(screen.getByRole('radio', { name: 'Use a Data Importer configuration' }))
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)

    mockListConfigurations.mockImplementation(() => ({ ...kept, error: { status: 500 }, isFetching: false, isError: true }))
    fireEvent.click(screen.getByRole('radio', { name: 'Map the columns here' }))
    fireEvent.click(screen.getByRole('radio', { name: 'Use a Data Importer configuration' }))
    expect(screen.getByText('The configurations could not be loaded.')).toBeTruthy()
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })

  it('cannot go on with one whose match column the file does not have', async () => {
    await toConfiguration({ ...csv, columns: [{ dataIndex: 'SKU', label: 'SKU', position: 0 }, { dataIndex: 'Bezeichnung', label: 'Bezeichnung', position: 1 }] })
    chooseConfiguration('products')

    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })

  it('keeps the chosen one when going back and on', async () => {
    await toConfiguration()
    chooseConfiguration('products')

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    await act(async () => { fireEvent.click(nextButton()) })

    expect(screen.getByRole('radio', { name: 'products' }).getAttribute('aria-checked')).toBe('true')
    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
  })

  it('goes on with the columns mapped here after a switch back', async () => {
    await toConfiguration()
    fireEvent.click(screen.getByRole('radio', { name: 'Map the columns here' }))

    expect(fieldOf('Bezeichnung')).toContain('Title')
    expect((nextButton() as HTMLButtonElement).disabled).toBe(false)
  })

  it('shows and reports a failed listing instead of saying there is none', async () => {
    const failure = { status: 500, data: { message: 'listing failed' } }
    mockListConfigurations.mockImplementation((_: unknown, { skip }: { skip: boolean }) => skip
      ? { data: undefined, isFetching: false, isError: false }
      : { data: undefined, error: failure, isFetching: false, isError: true })

    await toConfiguration()

    expect(screen.getByText('The configurations could not be loaded.')).toBeTruthy()
    expect(screen.queryByText('There is no data object import configuration you may use.')).toBeNull()
    expect(mockTrackError).toHaveBeenCalledWith(expect.objectContaining({ details: failure }))
    expect((nextButton() as HTMLButtonElement).disabled).toBe(true)
  })
})

describe('the preview step', () => {
  // the check starts, its state is asked for: each answer a tick later
  const settle = async (): Promise<void> => {
    await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)) })
  }

  const toPreview = async (): Promise<void> => {
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()
    await act(async () => { fireEvent.click(nextButton()) })
    await act(async () => { fireEvent.click(nextButton()) })
    await settle()
  }

  const importButton = (): HTMLButtonElement => screen.getByRole<HTMLButtonElement>('button', { name: /^Import \d+ data objects$/ })

  it('checks every row of the file in the background with the mapping as it stands and shows what the import would do', async () => {
    await toPreview()

    expect(mockStartCheck).toHaveBeenCalledWith({
      fileId: 'file-1',
      bundleDataImporterAdHocImportDryRunParameters: {
        delimiter: ';',
        enclosure: '"',
        escape: '\\',
        hasHeaderRow: true,
        sheetName: undefined,
        folderId: 77,
        classId: 'PROD',
        matchBy: 'field',
        matchColumn: 'Artikelnr',
        matchField: 'sku',
        matchLanguage: null,
        newObjectsFolder: null,
        publishNewObjects: false,
        columns: [
          { column: 'Artikelnr', field: 'sku', language: null, transformationPipeline: [] },
          { column: 'Bezeichnung', field: 'title', language: null, transformationPipeline: [] }
        ]
      }
    })
    expect(mockLoadCheckStatus).toHaveBeenCalledWith({ fileId: 'file-1' })
    expect(mockLoadCheckSummary).toHaveBeenLastCalledWith({ fileId: 'file-1' }, { skip: false, refetchOnMountOrArgChange: true })
    expect(mockListCheckRows).toHaveBeenLastCalledWith(
      { fileId: 'file-1', errorsOnly: false, page: 1, pageSize: 100 },
      { skip: false, refetchOnMountOrArgChange: true }
    )
    expect(screen.getByText('Preview', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
    expect(screen.getByText('All 4 rows checked')).toBeTruthy()
    expect(screen.getByText('SKU NH-1001 is in the file twice (row 2)')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Next' })).toBeNull()
    expect(importButton().textContent).toBe('Import 2 data objects')
    expect(importButton().disabled).toBe(false)
  })

  it('imports the rows with invalid values without them when so chosen, as the check counted', async () => {
    await toPreview()
    expect(screen.getByLabelText<HTMLSelectElement>('Rows with errors').value).toBe('skip')

    select('Rows with errors', 'values')

    expect(importButton().textContent).toBe('Import 3 data objects')
    expect(screen.getByText('update, without Title')).toBeTruthy()
  })

  it('checks with the chosen configuration instead of the columns mapped here', async () => {
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()
    await act(async () => { fireEvent.click(nextButton()) })
    fireEvent.click(screen.getByRole('radio', { name: 'Use a Data Importer configuration' }))
    fireEvent.click(screen.getByRole('radio', { name: 'products' }))
    await act(async () => { fireEvent.click(nextButton()) })

    expect(mockStartCheck.mock.calls[0][0].bundleDataImporterAdHocImportDryRunParameters).toMatchObject({
      configuration: 'products',
      configurationColumns: { Artikelnr: 'Artikelnr', Bezeichnung: 'Bezeichnung' },
      newObjectsFolder: '/Products/Imported'
    })
  })

  it('shows the check going on with its progress and cannot import until it is done', async () => {
    mockLoadCheckStatus.mockResolvedValue({ data: checkStatus({ state: 'running', processedRows: 1500, totalRows: 6000 }) })

    await toPreview()

    expect(screen.getByText('Checking file…')).toBeTruthy()
    expect(screen.getAllByText('1,500 of 6,000 rows')).toHaveLength(2)
    expect(screen.getByRole<HTMLProgressElement>('progressbar').value).toBe(25)
    expect(screen.queryByRole('table')).toBeNull()
    expect(importButton().disabled).toBe(true)
    expect(mockLoadCheckSummary).toHaveBeenLastCalledWith({ fileId: 'file-1' }, { skip: true, refetchOnMountOrArgChange: true })
  })

  it('reads the file before it counts its rows', async () => {
    mockLoadCheckStatus.mockResolvedValue({ data: checkStatus({ state: 'running', processedRows: 0, totalRows: null }) })

    await toPreview()

    expect(screen.getAllByText('Reading the file…')).toHaveLength(2)
    expect(screen.getByRole('progressbar').getAttribute('data-status')).toBe('active')
  })

  it('cancels the check through its job run and offers to check again', async () => {
    mockLoadCheckStatus.mockResolvedValue({ data: checkStatus({ state: 'running', processedRows: 10, totalRows: 6000 }) })
    await toPreview()

    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Cancel check' })) })

    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 41 })
    expect(screen.getByRole('alert').textContent).toContain('The check was cancelled.')
    expect(importButton().disabled).toBe(true)

    mockLoadCheckStatus.mockResolvedValue({ data: checkStatus() })
    fireEvent.click(screen.getByRole('button', { name: 'Check again' }))
    await settle()

    expect(mockStartCheck).toHaveBeenCalledTimes(2)
    expect(screen.getByText('All 4 rows checked')).toBeTruthy()
  })

  it('reports a check that failed with the server\'s reason and imports nothing', async () => {
    mockLoadCheckStatus.mockResolvedValue({ data: checkStatus({ state: 'failed', processedRows: 0, totalRows: null, error: 'Field color cannot be imported into.' }) })

    await toPreview()

    const alert = screen.getByRole('alert')
    expect(alert.textContent).toContain('The file could not be checked.')
    expect(alert.textContent).toContain('Field color cannot be imported into.')
    expect(importButton().textContent).toBe('Import 0 data objects')
    expect(importButton().disabled).toBe(true)
    expect(within(alert).getByRole('button', { name: 'Check again' })).toBeTruthy()

    // most often the mapping is what fails: the way back to it comes first
    fireEvent.click(within(alert).getByRole('button', { name: 'Back to mapping' }))
    expect(screen.getByText('Mapping', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
  })

  it('says in words when the server does not answer the start, instead of an empty step', async () => {
    mockStartCheck.mockResolvedValue({ error: { status: 504, data: '<html>Gateway Timeout</html>' } })

    await toPreview()

    expect(screen.getByRole('alert').textContent).toContain('The server answered with error 504. Try again in a moment.')
    expect(importButton().disabled).toBe(true)
  })

  it('sends settings the server refused to start with back to the mapping with its reason, instead of a retry', async () => {
    mockStartCheck.mockResolvedValue({ error: { status: 422, data: { message: 'Column Artikelnr is not in the file' } } })

    await toPreview()

    const alert = screen.getByRole('alert')
    expect(alert.textContent).toContain('The check could not start with these settings.')
    expect(alert.textContent).toContain('Column Artikelnr is not in the file')
    expect(alert.textContent).not.toContain('Try again in a moment')

    fireEvent.click(within(alert).getByRole('button', { name: 'Back to mapping' }))

    expect(screen.getByText('Mapping', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
    expect(mockStartCheck).toHaveBeenCalledTimes(1)
  })

  it('starts over when the file is gone before the check starts', async () => {
    mockStartCheck.mockResolvedValue({ error: { status: 404, data: { message: 'File file-1 not found' } } })

    await toPreview()

    const alert = screen.getByRole('alert')
    expect(alert.textContent).toContain('The file is no longer on the server. Upload it again.')

    fireEvent.click(within(alert).getByRole('button', { name: 'Start over' }))

    expect(screen.getByText('File', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
    expect(screen.getByLabelText('drop zone')).toBeTruthy()
  })

  it('shows nothing of the check before while the summary of a new one loads', async () => {
    let summary: object | undefined = checkSummary
    mockLoadCheckSummary.mockImplementation(cachedQuery(() => summary))
    await toPreview()
    expect(importButton().textContent).toBe('Import 2 data objects')

    summary = undefined
    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    pickField('Bezeichnung', 'Subtitle')
    await act(async () => { fireEvent.click(nextButton()) })
    await settle()

    expect(mockStartCheck).toHaveBeenCalledTimes(2)
    expect(screen.queryByText('All 4 rows checked')).toBeNull()
    expect(importButton().textContent).toBe('Import 0 data objects')
    expect(importButton().disabled).toBe(true)
  })

  it('says in words when the summary cannot be loaded, and asks for it again', async () => {
    mockLoadCheckSummary.mockImplementation((_: unknown, { skip }: { skip: boolean }) => ({
      data: undefined,
      error: skip ? undefined : { status: 'FETCH_ERROR', error: 'TypeError: Failed to fetch' },
      refetch: mockRefetchCheck
    }))

    await toPreview()

    expect(screen.getByRole('alert').textContent).toContain('The server did not answer. Try again in a moment.')
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
    expect(mockRefetchCheck).toHaveBeenCalled()
    expect(importButton().disabled).toBe(true)
  })

  it('opens an earlier step from the steps on top, and none past the current one', async () => {
    await toPreview()

    expect(within(screen.getByText('Import', { selector: 'li' })).queryByRole('button')).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'File' }))

    expect(screen.getByText('File', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
  })

  it('keeps the check of an unchanged mapping on the way back and on, and checks a changed one anew', async () => {
    await toPreview()
    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    await act(async () => { fireEvent.click(nextButton()) })
    await settle()

    expect(mockStartCheck).toHaveBeenCalledTimes(1)
    expect(screen.getByText('All 4 rows checked')).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    fireEvent.click(screen.getByRole('button', { name: 'Don’t import Bezeichnung' }))
    fireEvent.click(screen.getByRole('button', { name: /Not imported \(1\)/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Restore Bezeichnung' }))
    pickField('Bezeichnung', 'Subtitle')
    await act(async () => { fireEvent.click(nextButton()) })
    await settle()

    expect(mockStartCheck).toHaveBeenCalledTimes(2)
  })

  it('goes on asking after a check left running on the way back and on, without starting it again', async () => {
    let answer: (value: unknown) => void = () => {}
    mockStartCheck.mockReturnValueOnce(new Promise((resolve) => { answer = resolve }))
    renderTab()
    await dropAndRead(csv)
    chooseWhatToMatchBy()
    await act(async () => { fireEvent.click(nextButton()) })
    fireEvent.click(nextButton())

    expect(screen.getByText('Checking file…')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    await act(async () => { answer({ data: { jobRunId: 41 } }) })

    expect(mockLoadCheckStatus).not.toHaveBeenCalled()
    expect(screen.getByText('Mapping', { selector: 'li' }).getAttribute('aria-current')).toBe('step')

    await act(async () => { fireEvent.click(nextButton()) })
    await settle()

    expect(mockStartCheck).toHaveBeenCalledTimes(1)
    expect(screen.getByText('All 4 rows checked')).toBeTruthy()
  })

  it('cancels a check still going when the tab is closed', async () => {
    mockLoadCheckStatus.mockResolvedValue({ data: checkStatus({ state: 'running', processedRows: 10, totalRows: 6000 }) })
    await toPreview()

    closeTab()

    expect(mockAbortCheck).toHaveBeenCalledWith({ jobRunId: 41 })
    expect(mockDeleteFile).toHaveBeenCalledWith({ fileId: 'file-1' })
  })

  describe('importing', () => {
    const runAnswer = (given: object): object => ({
      state: 'running',
      total: 2,
      processed: 1,
      updated: 1,
      created: 0,
      failed: 0,
      skipped: 1,
      errorMode: 'skip',
      fileName: 'prices.csv',
      matchColumn: 'Artikelnr',
      newObjectsFolder: '/Products',
      newObjectsFolderId: 7,
      userName: 'Jo Doe',
      finishedAt: null,
      throughBranch: false,
      mergeTotal: 0,
      mergeDone: 0,
      notice: null,
      failures: [],
      ...given
    })

    const startImport = async (): Promise<void> => {
      await toPreview()
      await act(async () => { fireEvent.click(importButton()) })
    }

    it('imports the file with the mapping as it stands and shows the run', async () => {
      await startImport()

      expect(mockStartRun).toHaveBeenCalledWith({
        fileId: 'file-1',
        bundleDataImporterAdHocImportRunParameters: expect.objectContaining({ errorMode: 'skip', fileName: 'prices.csv', settings: expect.objectContaining({ folderId: 77, matchField: 'sku' }) })
      })
      expect(screen.getByText('Importing 2 data objects')).toBeTruthy()
      expect(mockLoadRun).toHaveBeenLastCalledWith({ fileId: 'file-1' }, { skip: false, pollingInterval: 1000 })
      expect(screen.getByRole('button', { name: 'Close, keep running' })).toBeTruthy()
    })

    it('is no longer in progress once the run started', async () => {
      await toPreview()
      expect(importTabState(TAB_ID).inProgress).toBe(true)

      await act(async () => { fireEvent.click(importButton()) })

      expect(importTabState(TAB_ID).inProgress).toBe(false)
    })

    describe('closed while the server has not answered the start', () => {
      let answer: (result: unknown) => void = () => {}

      const startUnanswered = async (): Promise<void> => {
        mockStartRun.mockReturnValue(new Promise((resolve) => { answer = resolve }))
        await startImport()
      }

      it('stays in progress until the server took the run', async () => {
        await startUnanswered()

        expect(importTabState(TAB_ID).inProgress).toBe(true)

        await act(async () => { answer({ data: {} }) })

        expect(importTabState(TAB_ID).inProgress).toBe(false)
      })

      it('keeps the file for a run the server takes', async () => {
        await startUnanswered()

        closeTab()
        await act(async () => { answer({ data: {} }) })

        expect(mockDeleteFile).not.toHaveBeenCalled()
      })

      it('deletes the file once the server refuses the run', async () => {
        await startUnanswered()

        closeTab()
        expect(mockDeleteFile).not.toHaveBeenCalled()
        await act(async () => { answer({ error: { status: 500 } }) })

        expect(mockDeleteFile).toHaveBeenCalledWith({ fileId: 'file-1' })
      })
    })

    it('goes on in the background when its tab is closed, keeping the file', async () => {
      mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: runAnswer({}) })
      await startImport()

      closeTab()

      expect(mockDeleteFile).not.toHaveBeenCalled()
      expect(mockDiscardRun).not.toHaveBeenCalled()
      expect(mockAbortCheck).not.toHaveBeenCalled()
    })

    it('goes on in the background on “Close, keep running”, keeping the file', async () => {
      mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: runAnswer({}) })
      await startImport()

      fireEvent.click(screen.getByRole('button', { name: 'Close, keep running' }))

      expect(mockCloseWidget).toHaveBeenCalledWith(TAB_ID)
      expect(mockDeleteFile).not.toHaveBeenCalled()
      expect(mockDiscardRun).not.toHaveBeenCalled()
    })

    it('stops asking once the run ended, and forgets it on close', async () => {
      mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: runAnswer({ state: 'done', processed: 2, updated: 2, finishedAt: 1_800_000_000 }) })
      await startImport()

      expect(mockLoadRun).toHaveBeenLastCalledWith({ fileId: 'file-1' }, { skip: false, pollingInterval: 0 })
      expect(screen.getByText('Import complete')).toBeTruthy()

      fireEvent.click(screen.getByRole('button', { name: 'Close' }))

      expect(mockDiscardRun).toHaveBeenCalledWith({ fileId: 'file-1' })
      expect(mockDeleteFile).not.toHaveBeenCalled()
      expect(mockCloseWidget).toHaveBeenCalledWith(TAB_ID)
    })

    it('refreshes the folder in the tree and the one new objects went into once the run ended', async () => {
      mockRefreshTree.mockClear()
      mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: runAnswer({ state: 'done', processed: 2, updated: 2, finishedAt: 1_800_000_000 }) })
      await startImport()

      expect(mockRefreshTree.mock.calls).toEqual([[77], [7]])
    })

    it('leaves the tree while the run goes on', async () => {
      mockRefreshTree.mockClear()
      mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: runAnswer({ state: 'running' }) })
      await startImport()

      expect(mockRefreshTree).not.toHaveBeenCalled()
    })

    it('opens the objects the run updated in a tab of their own, keeping the run for it', async () => {
      mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: runAnswer({ state: 'done', processed: 2, updated: 2, finishedAt: 1_800_000_000 }) })
      await startImport()

      fireEvent.click(screen.getByRole('button', { name: 'Show in a list' }))

      expect(mockOpenMainWidget).toHaveBeenCalledWith(expect.objectContaining({
        id: 'data-importer-ad-hoc-import-objects-file-1',
        component: 'data-importer-ad-hoc-import-objects',
        config: expect.objectContaining({ label: 'Import · prices.csv', fileId: 'file-1', kind: 'updated', updated: 2 })
      }))
      expect(mockCloseWidget).toHaveBeenCalledWith(TAB_ID)
      expect(mockDiscardRun).not.toHaveBeenCalled()
    })

    it('tells the user when forgetting the run fails', async () => {
      mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: runAnswer({ state: 'done', processed: 2, updated: 2, finishedAt: 1_800_000_000 }) })
      mockDiscardRun.mockResolvedValue({ error: { status: 500 } })
      await startImport()

      await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Close' })) })

      expect(mockTrackError).toHaveBeenCalled()
      expect(mockCloseWidget).toHaveBeenCalledWith(TAB_ID)
    })

    it('offers the failed rows for download', async () => {
      mockLoadRun.mockReturnValue({
        refetch: mockRefetchRun,
        data: runAnswer({
          state: 'done',
          processed: 2,
          failed: 1,
          finishedAt: 1_800_000_000,
          failures: [{ row: 3, matchValue: 'NH-1077', action: 'create', message: 'Saving failed; the application log has the details' }]
        })
      })
      await startImport()

      expect(screen.getByText('1 row was not saved.')).toBeTruthy()
      expect(screen.getByRole('link', { name: 'Download failed rows (1)' }).getAttribute('href'))
        .toBe('/pimcore-studio/api/bundle/data-importer/ad-hoc-import/file/file-1/failed-rows')
    })

    describe('through a branch', () => {
      const deciding = (): object => runAnswer({
        state: 'decision',
        processed: 2,
        updated: 1,
        failed: 1,
        throughBranch: true,
        failures: [{ row: 3, matchValue: 'NH-1077', action: 'update', message: 'You may not save data objects in /Products/Archive' }]
      })

      it('shows the rows that cannot be saved and stops asking while the user decides', async () => {
        mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: deciding() })
        await startImport()

        expect(screen.getByText('1 row cannot be saved.')).toBeTruthy()
        expect(screen.getByText('You may not save data objects in /Products/Archive')).toBeTruthy()
        expect(mockLoadRun).toHaveBeenLastCalledWith({ fileId: 'file-1' }, { skip: false, pollingInterval: 0 })
        expect(screen.getByRole('link', { name: 'Download failed rows (1)' })).toBeTruthy()
      })

      it('counts several rows to merge in the plural', async () => {
        mockLoadRun.mockReturnValue({
          refetch: mockRefetchRun,
          data: runAnswer({
            state: 'decision',
            processed: 5,
            updated: 4,
            failed: 1,
            throughBranch: true,
            failures: [{ row: 3, matchValue: 'NH-1077', action: 'create', message: 'You may not save data objects in /Products/Archive' }]
          })
        })
        await startImport()

        expect(screen.getByRole('button', { name: 'Merge 4 rows, leave out 1' })).toBeTruthy()
        expect(screen.getByText('1 row cannot be saved.')).toBeTruthy()
        expect(screen.getByRole('cell', { name: 'create' })).toBeTruthy()
      })

      it('merges the other rows and follows the merge again', async () => {
        mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: deciding() })
        await startImport()

        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Merge 1 row, leave out 1' })) })

        expect(mockMergeLeavingOut).toHaveBeenCalledWith({ fileId: 'file-1' })
        expect(mockRefetchRun).toHaveBeenCalled()
        expect(mockLoadRun).toHaveBeenLastCalledWith({ fileId: 'file-1' }, { skip: false, pollingInterval: 1000 })
      })

      it('stops asking again when the merge is refused once more', async () => {
        let answeredAt = 1
        mockRefetchRun.mockImplementation(() => { answeredAt += 1 })
        mockLoadRun.mockImplementation(() => ({ refetch: mockRefetchRun, data: deciding(), fulfilledTimeStamp: answeredAt }))
        await startImport()

        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Merge 1 row, leave out 1' })) })

        expect(mockRefetchRun).toHaveBeenCalled()
        expect(mockLoadRun).toHaveBeenLastCalledWith({ fileId: 'file-1' }, { skip: false, pollingInterval: 0 })
        expect(screen.getByText('1 row cannot be saved.')).toBeTruthy()
      })

      it('goes back to the mapping with the file, the branch taken back', async () => {
        mockLoadRun.mockImplementation(({ fileId }: { fileId: string }, { skip }: { skip: boolean }) => ({
          refetch: mockRefetchRun,
          data: skip || fileId === '' ? undefined : deciding()
        }))
        await startImport()

        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Back to mapping' })) })

        expect(mockWithdrawRun).toHaveBeenCalledWith({ fileId: 'file-1' })
        expect(screen.getByText('Mapping', { selector: 'li' }).getAttribute('aria-current')).toBe('step')
        expect(mockDeleteFile).not.toHaveBeenCalled()
      })

      it('discards the import and closes', async () => {
        mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: deciding() })
        await startImport()

        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Discard import' })) })

        expect(mockDiscardRun).toHaveBeenCalledWith({ fileId: 'file-1' })
        expect(mockCloseWidget).toHaveBeenCalledWith(TAB_ID)
        expect(mockDeleteFile).not.toHaveBeenCalled()
      })

      it('tells the user when a decision cannot be carried out, and stays', async () => {
        mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: deciding() })
        mockDiscardRun.mockResolvedValue({ error: { status: 500 } })
        await startImport()

        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Discard import' })) })

        expect(mockTrackError).toHaveBeenCalled()
        expect(mockCloseWidget).not.toHaveBeenCalled()
      })

      it('stays on the decision when merging or going back fails', async () => {
        mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: deciding() })
        mockMergeLeavingOut.mockResolvedValue({ error: { status: 422 } })
        mockWithdrawRun.mockResolvedValue({ error: { status: 422 } })
        await startImport()

        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Merge 1 row, leave out 1' })) })
        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Back to mapping' })) })

        expect(mockTrackError).toHaveBeenCalledTimes(2)
        expect(mockRefetchRun).not.toHaveBeenCalled()
        expect(screen.getByText('1 row cannot be saved.')).toBeTruthy()
      })

      it('keeps the import waiting when the tab is closed', async () => {
        mockLoadRun.mockReturnValue({ refetch: mockRefetchRun, data: deciding() })
        await startImport()

        closeTab()

        expect(mockDiscardRun).not.toHaveBeenCalled()
        expect(mockDeleteFile).not.toHaveBeenCalled()
      })

      it('opens on an import into the folder that waits for a decision', () => {
        mockListWaitingRuns.mockReturnValue({ data: { items: [{ fileId: 'waiting-1', fileName: 'autumn.xlsx' }] } })
        mockLoadRun.mockImplementation(({ fileId }: { fileId: string }) => ({
          refetch: mockRefetchRun,
          data: fileId === 'waiting-1' ? deciding() : undefined
        }))

        renderTab()

        expect(mockListWaitingRuns).toHaveBeenCalledWith({ folderId: 77 }, { refetchOnMountOrArgChange: true })
        expect(screen.getByText('An import of autumn.xlsx into this folder is waiting for your decision.')).toBeTruthy()
        expect(screen.getByRole('button', { name: 'Merge 1 row, leave out 1' })).toBeTruthy()
        expect(screen.queryByRole('button', { name: 'Back to mapping' })).toBeNull()
      })

      it('does not open on a waiting import from an earlier answer while the list is asked anew', () => {
        mockListWaitingRuns.mockReturnValue({
          data: { items: [{ fileId: 'waiting-1', fileName: 'autumn.xlsx' }] },
          isFetching: true
        })

        renderTab()

        expect(mockListWaitingRuns).toHaveBeenCalledWith({ folderId: 77 }, { refetchOnMountOrArgChange: true })
        expect(mockLoadRun).not.toHaveBeenCalledWith({ fileId: 'waiting-1' }, expect.anything())
        expect(screen.queryByText('An import of autumn.xlsx into this folder is waiting for your decision.')).toBeNull()
      })
    })

    it('stays on the preview when the import cannot start', async () => {
      mockStartRun.mockResolvedValue({ error: { status: 500 } })
      await startImport()

      expect(mockTrackError).toHaveBeenCalled()
      expect(screen.queryByText('Importing 2 data objects')).toBeNull()
      expect(importButton()).toBeTruthy()
    })

    it('says why the import did not start on the check, and checks again', async () => {
      mockStartRun.mockResolvedValue({ error: { status: 422, data: { message: 'File file-1 has no finished check with these settings; check it again.' } } })
      await startImport()

      const alert = screen.getByRole('alert')
      expect(alert.textContent).toContain('The import could not start on this check. Check the file again.')
      expect(alert.textContent).toContain('File file-1 has no finished check with these settings; check it again.')
      expect(mockTrackError).not.toHaveBeenCalled()
      expect(screen.getByText('All 4 rows checked')).toBeTruthy()

      fireEvent.click(within(alert).getByRole('button', { name: 'Check again' }))
      await settle()

      expect(mockStartCheck).toHaveBeenCalledTimes(2)
      expect(screen.queryByRole('alert')).toBeNull()
    })
  })
})

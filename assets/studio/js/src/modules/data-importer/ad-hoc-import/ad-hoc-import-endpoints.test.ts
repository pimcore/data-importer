/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { configureStore } from '@reduxjs/toolkit'
import * as enhanced from '../data-importer-api-slice-enhanced'
import * as generated from '../data-importer-api-slice.gen'
import type * as RtkQuery from '@reduxjs/toolkit/query/react'

const { api } = enhanced

const FILE_URL = '/pimcore-studio/api/bundle/data-importer/ad-hoc-import/file'

const sent: unknown[] = []

// Studio's base api, with a base query that records the request instead of sending it
jest.mock('@pimcore/studio-ui-bundle/api', () => {
  const { createApi } = jest.requireActual<typeof RtkQuery>('@reduxjs/toolkit/query/react')

  return {
    api: createApi({
      baseQuery: async (args: unknown) => {
        sent.push(args)
        return await Promise.resolve({ data: {} })
      },
      endpoints: () => ({})
    })
  }
})

const store = configureStore({
  reducer: { [api.reducerPath]: api.reducer },
  middleware: (getDefaultMiddleware) => getDefaultMiddleware().concat(api.middleware)
})

beforeEach(() => {
  sent.length = 0
})

// the cache's removal timers of the queries asked for would outlive the suite
afterAll(() => {
  store.dispatch(api.util.resetApiState())
})

describe('the ad hoc import endpoints', () => {
  it('post the file', async () => {
    const body = { file: new Blob(['sku\n']), folderId: 5 }

    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportUploadFile.initiate({ body }))

    expect(sent).toEqual([{ url: FILE_URL, method: 'POST', body }])
  })

  it('post the settings to inspect a file by', async () => {
    const settings = { hasHeaderRow: false }

    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportInspectFile.initiate({
      fileId: 'id-1',
      bundleDataImporterAdHocImportFileSettings: settings
    }))

    expect(sent).toEqual([{ url: `${FILE_URL}/id-1/inspect`, method: 'POST', body: settings }])
  })

  it('delete a file by its id', async () => {
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportDeleteFile.initiate({ fileId: 'id-1' }))

    expect(sent).toEqual([{ url: `${FILE_URL}/id-1`, method: 'DELETE' }])
  })

  it('ask for the fields to match by per class', async () => {
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportLoadMatchFields.initiate({ classId: 'CAR' }))

    expect(sent).toEqual([{
      url: '/pimcore-studio/api/bundle/data-importer/ad-hoc-import/match-fields',
      params: { classId: 'CAR' }
    }])
  })

  it('post the columns to load the mapping of a class for', async () => {
    const parameters = { classId: 'CAR', columns: [{ index: 'Name DE', label: 'Name DE' }] }

    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportLoadMapping.initiate({
      bundleDataImporterMappingSuggestionParameters: parameters
    }))

    expect(sent).toEqual([{
      url: '/pimcore-studio/api/bundle/data-importer/ad-hoc-import/mapping',
      method: 'POST',
      body: parameters
    }])
  })

  it('ask for a page of the keys of a classification store', async () => {
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportLoadClassificationStoreKeys.initiate({
      classId: 'CAR',
      fieldName: 'attributes',
      searchfilter: 'wid',
      start: 10,
      limit: 10
    }))

    expect(sent).toEqual([{
      url: '/pimcore-studio/api/bundle/data-importer/ad-hoc-import/classification-store-keys',
      params: { classId: 'CAR', fieldName: 'attributes', searchfilter: 'wid', start: 10, limit: 10 }
    }])
  })

  it('get the configurations to map with', async () => {
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportListConfigurations.initiate())

    expect(sent).toEqual([{ url: '/pimcore-studio/api/bundle/data-importer/ad-hoc-import/configurations' }])
  })

  it('get the configurations again once a configuration is saved', async () => {
    const listed = store.dispatch(api.endpoints.bundleDataImporterAdHocImportListConfigurations.initiate())
    await listed
    sent.length = 0

    store.dispatch(api.util.invalidateTags(['DataHubConfigs']))
    for (let tick = 0; tick < 10 && sent.length === 0; tick++) {
      await new Promise((resolve) => setTimeout(resolve, 0))
    }
    listed.unsubscribe()

    expect(sent).toEqual([{ url: '/pimcore-studio/api/bundle/data-importer/ad-hoc-import/configurations' }])
  })

  it('post a column\'s transformations with the file\'s settings to the file', async () => {
    const parameters = {
      classId: 'CAR',
      column: 'Images',
      field: 'gallery',
      transformationPipeline: [{ type: 'explode', settings: { delimiter: ',' } }],
      delimiter: ';',
      hasHeaderRow: true
    }

    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportPreviewTransformations.initiate({
      fileId: 'id-1',
      bundleDataImporterAdHocImportTransformationParameters: parameters
    }))

    expect(sent).toEqual([{
      url: `${FILE_URL}/id-1/transformations`,
      method: 'POST',
      body: parameters
    }])
  })

  it('post the mapping to check every row of a file by', async () => {
    const parameters = { folderId: 7, classId: 'CAR', matchBy: 'field' as const, matchColumn: '0', matchField: 'sku' }

    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportDryRun.initiate({
      fileId: 'id-1',
      bundleDataImporterAdHocImportDryRunParameters: parameters
    }))

    expect(sent).toEqual([{ url: `${FILE_URL}/id-1/dry-run`, method: 'POST', body: parameters }])
  })

  it('start a check of a file in the background, ask after it, page its rows and load its summary', async () => {
    const parameters = { folderId: 7, classId: 'CAR', matchBy: 'field' as const, matchColumn: '0', matchField: 'sku' }

    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportStartCheck.initiate({
      fileId: 'id-1',
      bundleDataImporterAdHocImportDryRunParameters: parameters
    }))
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportLoadCheckStatus.initiate({ fileId: 'id-1' }))
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportListCheckRows.initiate({ fileId: 'id-1', errorsOnly: true, page: 2, pageSize: 100 }))
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportLoadCheckSummary.initiate({ fileId: 'id-1' }))

    expect(sent).toEqual([
      { url: `${FILE_URL}/id-1/check`, method: 'POST', body: parameters },
      { url: `${FILE_URL}/id-1/check` },
      { url: `${FILE_URL}/id-1/check/rows`, params: { errorsOnly: true, page: 2, pageSize: 100 } },
      { url: `${FILE_URL}/id-1/check/summary` }
    ])
  })

  it('cancel a check through the execution engine\'s abort of its job run', async () => {
    await store.dispatch(api.endpoints.adHocImportAbortCheck.initiate({ jobRunId: 41 }))

    expect(sent).toEqual([{ url: '/pimcore-studio/api/execution-engine/abort/41', method: 'POST' }])
  })

  it('load the summary of a file again once a new check of it starts', async () => {
    const summary = store.dispatch(api.endpoints.bundleDataImporterAdHocImportLoadCheckSummary.initiate({ fileId: 'id-2' }))
    await summary
    sent.length = 0

    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportStartCheck.initiate({
      fileId: 'id-2',
      bundleDataImporterAdHocImportDryRunParameters: { folderId: 7, classId: 'CAR', matchBy: 'id', matchColumn: '0' }
    }))
    for (let tick = 0; tick < 10 && sent.length < 2; tick++) {
      await new Promise((resolve) => setTimeout(resolve, 0))
    }
    summary.unsubscribe()

    expect(sent).toContainEqual({ url: `${FILE_URL}/id-2/check/summary` })
  })

  it('start, ask after and forget the run of a file', async () => {
    const settings = {
      folderId: 7,
      classId: 'PROD',
      matchBy: 'field' as const,
      matchColumn: '0',
      columns: [],
      configurationColumns: {},
      hasHeaderRow: true
    }

    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportStartRun.initiate({
      fileId: 'id-1',
      bundleDataImporterAdHocImportRunParameters: { settings, errorMode: 'skip', fileName: 'autumn.csv' }
    }))
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportLoadRun.initiate({ fileId: 'id-1' }))
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportDiscardRun.initiate({ fileId: 'id-1' }))

    expect(sent).toEqual([
      { url: `${FILE_URL}/id-1/run`, method: 'POST', body: { settings, errorMode: 'skip', fileName: 'autumn.csv' } },
      { url: `${FILE_URL}/id-1/run` },
      { url: `${FILE_URL}/id-1/run`, method: 'DELETE' }
    ])
  })

  it('are exported as hooks', () => {
    const inspect = api.endpoints.bundleDataImporterAdHocImportInspectFile.useMutation
    const remove = api.endpoints.bundleDataImporterAdHocImportDeleteFile.useMutation
    const matchFields = api.endpoints.bundleDataImporterAdHocImportLoadMatchFields.useQuery
    const mapping = api.endpoints.bundleDataImporterAdHocImportLoadMapping.useMutation
    const storeKeys = api.endpoints.bundleDataImporterAdHocImportLoadClassificationStoreKeys.useQuery
    const configurations = api.endpoints.bundleDataImporterAdHocImportListConfigurations.useQuery
    const transformations = api.endpoints.bundleDataImporterAdHocImportPreviewTransformations.useMutation
    const dryRun = api.endpoints.bundleDataImporterAdHocImportDryRun.useMutation
    const startRun = api.endpoints.bundleDataImporterAdHocImportStartRun.useMutation
    const loadRun = api.endpoints.bundleDataImporterAdHocImportLoadRun.useQuery
    const discardRun = api.endpoints.bundleDataImporterAdHocImportDiscardRun.useMutation
    const startCheck = api.endpoints.bundleDataImporterAdHocImportStartCheck.useMutation
    const checkRows = api.endpoints.bundleDataImporterAdHocImportListCheckRows.useQuery
    const checkSummary = api.endpoints.bundleDataImporterAdHocImportLoadCheckSummary.useQuery

    expect(generated.useBundleDataImporterAdHocImportUploadFileMutation).toBe(api.endpoints.bundleDataImporterAdHocImportUploadFile.useMutation)
    expect(enhanced.useBundleDataImporterConnectionListQuery).toBe(api.endpoints.bundleDataImporterConnectionList.useQuery)
    for (const hooks of [generated, enhanced]) {
      expect(hooks.useBundleDataImporterAdHocImportInspectFileMutation).toBe(inspect)
      expect(hooks.useBundleDataImporterAdHocImportDeleteFileMutation).toBe(remove)
      expect(hooks.useBundleDataImporterAdHocImportLoadMatchFieldsQuery).toBe(matchFields)
      expect(hooks.useBundleDataImporterAdHocImportLoadMappingMutation).toBe(mapping)
      expect(hooks.useBundleDataImporterAdHocImportLoadClassificationStoreKeysQuery).toBe(storeKeys)
      expect(hooks.useBundleDataImporterAdHocImportListConfigurationsQuery).toBe(configurations)
      expect(hooks.useBundleDataImporterAdHocImportPreviewTransformationsMutation).toBe(transformations)
      expect(hooks.useBundleDataImporterAdHocImportDryRunMutation).toBe(dryRun)
      expect(hooks.useBundleDataImporterAdHocImportStartRunMutation).toBe(startRun)
      expect(hooks.useBundleDataImporterAdHocImportLoadRunQuery).toBe(loadRun)
      expect(hooks.useBundleDataImporterAdHocImportDiscardRunMutation).toBe(discardRun)
      expect(hooks.useBundleDataImporterAdHocImportStartCheckMutation).toBe(startCheck)
      expect(hooks.useBundleDataImporterAdHocImportListCheckRowsQuery).toBe(checkRows)
      expect(hooks.useBundleDataImporterAdHocImportLoadCheckSummaryQuery).toBe(checkSummary)
    }
    expect(enhanced.useLazyBundleDataImporterAdHocImportLoadCheckStatusQuery).toBe(api.endpoints.bundleDataImporterAdHocImportLoadCheckStatus.useLazyQuery)
    expect(enhanced.useAdHocImportAbortCheckMutation).toBe(api.endpoints.adHocImportAbortCheck.useMutation)
  })

  it('ask for a page of the objects a run saved, of one kind', async () => {
    await store.dispatch(api.endpoints.bundleDataImporterAdHocImportListRunObjects.initiate({ fileId: 'id-1', kind: 'created', page: 2, pageSize: 50 }))

    expect(sent).toEqual([{ url: `${FILE_URL}/id-1/run/objects`, params: { kind: 'created', page: 2, pageSize: 50 } }])
  })
})

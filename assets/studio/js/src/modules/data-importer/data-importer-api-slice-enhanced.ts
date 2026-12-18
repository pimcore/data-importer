/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { api as baseApi } from './data-importer-api-slice.gen'

// a new check of a file replaces the rows and summary of the one before
const CHECK_TAG = 'AdHocImportCheck'

const enhancedApi = baseApi.enhanceEndpoints({
  addTagTypes: ['DataHubConfigs', CHECK_TAG],
  endpoints: {
    // Classification store helpers are read-only and should never trigger unrelated refetches
    bundleDataImporterClassificationstoreLoadAttributes: {
      providesTags: []
    },
    bundleDataImporterClassificationstoreLoadKeyName: {
      providesTags: []
    },
    bundleDataImporterClassificationstoreLoadKeys: {
      providesTags: []
    },

    // Execution actions are handled optimistically in UI; no global invalidation
    bundleDataImporterConfigCancelExecution: {
      invalidatesTags: []
    },
    bundleDataImporterConfigCheckImportProgress: {
      providesTags: []
    },
    bundleDataImporterConfigCalculateTransformationResultType: {
      providesTags: []
    },

    // Preview endpoints are transient operations and must not invalidate caches
    bundleDataImporterConfigCopyPreview: {
      invalidatesTags: []
    },
    bundleDataImporterConfigLoadColumnHeaders: {
      providesTags: []
    },
    bundleDataImporterConfigLoadPreview: {
      providesTags: []
    },
    bundleDataImporterConfigLoadTransformationResult: {
      providesTags: []
    },

    bundleDataImporterConfigGet: {
      // Keep detail endpoint out of tag invalidation flow.
      // Saving should refresh list views, but must not auto-refetch this detail query.
      providesTags: []
    },

    // A suggestion changes nothing on the server
    bundleDataImporterMappingSuggestionSuggest: {
      invalidatesTags: []
    },

    // Every request has its own id, and nothing refetches it but its own polling
    bundleDataImporterMappingSuggestionLoadAi: {
      providesTags: []
    },

    // Saving a config should only refresh config lists, not detail/preview/helper endpoints
    bundleDataImporterConfigSave: {
      invalidatesTags: ['DataHubConfigs']
    },

    // Upload/import file helpers are explicitly refetched by caller where needed
    bundleDataImporterConfigHasImportFileUploaded: {
      providesTags: []
    },
    bundleDataImporterConfigUploadImportFile: {
      invalidatesTags: []
    },
    bundleDataImporterConfigUploadPreview: {
      invalidatesTags: []
    },

    // Start import is handled in UI with optimistic status updates and polling
    bundleDataImporterConfigStartImport: {
      invalidatesTags: []
    },

    // Static helper collections should not participate in invalidation
    bundleDataImporterConnectionList: {
      providesTags: []
    },
    bundleDataImporterDataTypeLoadClassAttributes: {
      providesTags: []
    },
    bundleDataImporterDataTypeLoadUnitData: {
      providesTags: []
    },
    bundleDataImporterUtilityCheckCrontab: {
      providesTags: []
    },

    // The file of an ad hoc import belongs to its dialog; nothing else depends on it
    bundleDataImporterAdHocImportInspectFile: {
      invalidatesTags: []
    },
    bundleDataImporterAdHocImportDeleteFile: {
      invalidatesTags: []
    },
    bundleDataImporterAdHocImportLoadMatchFields: {
      providesTags: []
    },
    bundleDataImporterAdHocImportLoadMapping: {
      invalidatesTags: []
    },
    bundleDataImporterAdHocImportLoadClassificationStoreKeys: {
      providesTags: []
    },
    // what a relation field can find objects by changes with the classes only
    bundleDataImporterAdHocImportLoadByFieldOptions: {
      providesTags: []
    },
    // a saved configuration changes what the list says about it
    bundleDataImporterAdHocImportListConfigurations: {
      providesTags: ['DataHubConfigs']
    },
    bundleDataImporterAdHocImportPreviewTransformations: {
      invalidatesTags: []
    },
    bundleDataImporterAdHocImportPreviewStoredValues: {
      invalidatesTags: []
    },
    bundleDataImporterAdHocImportStartCheck: {
      invalidatesTags: [CHECK_TAG]
    },
    // polled while a check goes on
    bundleDataImporterAdHocImportLoadCheckStatus: {
      providesTags: []
    },
    bundleDataImporterAdHocImportListCheckRows: {
      providesTags: [CHECK_TAG]
    },
    bundleDataImporterAdHocImportLoadCheckSummary: {
      providesTags: [CHECK_TAG]
    },
    bundleDataImporterAdHocImportStartRun: {
      invalidatesTags: []
    },
    // polled while a run goes on; nothing else depends on it
    bundleDataImporterAdHocImportLoadRun: {
      providesTags: []
    },
    bundleDataImporterAdHocImportDiscardRun: {
      invalidatesTags: []
    },
    bundleDataImporterAdHocImportMergeLeavingOut: {
      invalidatesTags: []
    },
    bundleDataImporterAdHocImportWithdrawRun: {
      invalidatesTags: []
    },
    // asked once as the dialog opens
    bundleDataImporterAdHocImportListWaitingRuns: {
      providesTags: []
    },
    // what an ended run saved does not change
    bundleDataImporterAdHocImportListRunObjects: {
      providesTags: []
    }
  }
})

// Studio's SDK does not export its execution engine API; a check is cancelled through its abort endpoint
export const api = enhancedApi.injectEndpoints({
  endpoints: (build) => ({
    adHocImportAbortCheck: build.mutation<unknown, { jobRunId: number }>({
      query: ({ jobRunId }) => ({
        url: `/pimcore-studio/api/execution-engine/abort/${jobRunId}`,
        method: 'POST'
      })
    })
  })
})

export const {
  useBundleDataImporterConfigGetQuery,
  useBundleDataImporterConfigSaveMutation,
  useBundleDataImporterConfigHasImportFileUploadedQuery,
  useBundleDataImporterConfigCheckImportProgressQuery,
  useBundleDataImporterConfigStartImportMutation,
  useBundleDataImporterConfigCancelExecutionMutation,
  useBundleDataImporterConnectionListQuery,
  useBundleDataImporterMappingSuggestionSuggestMutation,
  useBundleDataImporterMappingSuggestionLoadAiQuery,
  useBundleDataImporterAdHocImportInspectFileMutation,
  useBundleDataImporterAdHocImportDeleteFileMutation,
  useBundleDataImporterAdHocImportLoadMatchFieldsQuery,
  useBundleDataImporterAdHocImportLoadMappingMutation,
  useBundleDataImporterAdHocImportLoadClassificationStoreKeysQuery,
  useBundleDataImporterAdHocImportLoadByFieldOptionsQuery,
  useBundleDataImporterAdHocImportListConfigurationsQuery,
  useBundleDataImporterAdHocImportPreviewTransformationsMutation,
  useBundleDataImporterAdHocImportPreviewStoredValuesMutation,
  useBundleDataImporterAdHocImportStartCheckMutation,
  useLazyBundleDataImporterAdHocImportLoadCheckStatusQuery,
  useBundleDataImporterAdHocImportListCheckRowsQuery,
  useBundleDataImporterAdHocImportLoadCheckSummaryQuery,
  useAdHocImportAbortCheckMutation,
  useBundleDataImporterAdHocImportStartRunMutation,
  useBundleDataImporterAdHocImportLoadRunQuery,
  useBundleDataImporterAdHocImportDiscardRunMutation,
  useBundleDataImporterAdHocImportMergeLeavingOutMutation,
  useBundleDataImporterAdHocImportWithdrawRunMutation,
  useBundleDataImporterAdHocImportListWaitingRunsQuery,
  useBundleDataImporterAdHocImportListRunObjectsQuery
} = api

export type * from './data-importer-api-slice.gen'

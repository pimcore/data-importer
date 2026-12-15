/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { type BackendConfiguration } from '../../../../../utils/transformers'
import { type MappingConfigItem, type ClassAttribute } from '../../../../../types'
import { type SourceRow } from '../sources-panel/sources-panel'

export interface ColumnHeaderEntry {
  id?: string
  dataIndex?: string
  label?: string
}

export interface UseMappingStepLoaderResult {
  columnHeaderOptions: Array<{ value: string, label: string }>
  initialLoadDone: boolean
  sourceRows: SourceRow[]
  hasPreviewError: boolean
  /** why reading the preview data failed, undefined after an answer */
  previewLoadError: unknown
  /** reads the preview file again after it was uploaded or copied */
  reloadPreviewData: () => void
  attributesMap: Record<string, ClassAttribute[]>
  setAttributesMap: React.Dispatch<React.SetStateAction<Record<string, ClassAttribute[]>>>
  classId: string | undefined
  mappingAttrMapKeyList: string[] | undefined
  getMappingConfig: () => MappingConfigItem[]
  getSourcePreviewConfig: () => BackendConfiguration
  /** the form as the backend would store it — what a preview request should describe */
  getBackendConfig: () => BackendConfiguration
}

export function parseClassAttribute (raw: object): ClassAttribute {
  const obj = raw as Record<string, any>
  return {
    key: obj.key ?? obj.name ?? '',
    title: obj.title ?? obj.name ?? obj.key ?? '',
    localized: Boolean(obj.localized ?? false)
  }
}

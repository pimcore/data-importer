/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { useEffect, useMemo } from 'react'
import { container } from '@pimcore/studio-ui-bundle'
import { bundleServiceIds } from '../../../../../../../config/service-ids'
import { type DynamicTypeDataTargetRegistry } from '../../../../../dynamic-types/data-target/dynamic-type-data-target-registry'
import { useResultPreviewContext } from '../result-preview/result-preview-context'
import { resolveAttrMapKey } from '../../../../../types'
import { type StepTargetProps } from './step-target'

export function useClassAttributes ({
  attributesMap,
  transformationResultType,
  dataTarget,
  onDataTargetChange
}: StepTargetProps): { classFieldOptions: Array<{ value: string, label: string }>, isLocalized: boolean } {
  const { isFetchingAttributes, calculateTypeError } = useResultPreviewContext()
  const attributes = useMemo(
    () => attributesMap[resolveAttrMapKey(transformationResultType, dataTarget?.type)] ?? [],
    [attributesMap, transformationResultType, dataTarget?.type]
  )
  const classFieldOptions = useMemo(
    () => ((calculateTypeError ?? '') !== '' ? [] : attributes.map((a) => ({ value: a.key, label: a.title }))),
    [calculateTypeError, attributes]
  )
  const isLocalized = useMemo(
    () => attributes.find((a) => a.key === dataTarget?.settings?.fieldName)?.localized ?? false,
    [attributes, dataTarget?.settings?.fieldName]
  )

  const usesClassFieldName = useMemo(
    () => container.get<DynamicTypeDataTargetRegistry>(bundleServiceIds['DataImporter/DynamicTypes/DataTarget/Registry'])
      .getDynamicType(dataTarget?.type ?? '', false)
      ?.usesClassFieldName?.() ?? true,
    [dataTarget?.type]
  )

  // Reset fieldName when it no longer exists in the loaded attributes or when type calculation failed.
  // A target whose fieldName is not a result-type-compatible class field (e.g. a classification store
  // field) opts out, otherwise switching the transformation result type would wrongly clear it.
  useEffect(() => {
    const currentFieldName = dataTarget?.settings?.fieldName
    if (!usesClassFieldName || isFetchingAttributes || currentFieldName === undefined) {
      return
    }

    if (!classFieldOptions.some((a) => a.value === currentFieldName)) {
      onDataTargetChange({
        ...dataTarget,
        settings: {
          ...dataTarget?.settings,
          fieldName: undefined,
          language: undefined
        }
      })
    }
  }, [classFieldOptions, isFetchingAttributes, usesClassFieldName])

  return { classFieldOptions, isLocalized }
}

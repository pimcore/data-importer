/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { type MappingItemProps } from './mapping-item'
import { mappingWarningOf } from './mapping-warning'

export function areMappingItemPropsEqual (prev: MappingItemProps, next: MappingItemProps): boolean {
  const bothCollapsed = !prev.expanded && !next.expanded

  if (bothCollapsed) {
    return (
      prev.expanded === next.expanded &&
      prev.fieldIndex === next.fieldIndex &&
      prev.mappingId === next.mappingId &&
      prev.itemLabel === next.itemLabel &&
      // a drop or a new destination label on a collapsed mapping changes its warning (title icon, Preview row)
      mappingWarningOf(prev.dataSourceIndex, prev.destinationLabel ?? prev.selectedFieldName) === mappingWarningOf(next.dataSourceIndex, next.destinationLabel ?? next.selectedFieldName) &&
      prev.onToggle === next.onToggle &&
      prev.onRemoveItem === next.onRemoveItem &&
      prev.remove === next.remove
    )
  }

  const prevSrc = prev.dataSourceIndex
  const nextSrc = next.dataSourceIndex
  const dataSourceIndexEqual =
    prevSrc === nextSrc ||
    (prevSrc !== undefined &&
      prevSrc.length === nextSrc?.length &&
      prevSrc.every((v, i) => v === nextSrc[i]))

  return (
    prev.fieldIndex === next.fieldIndex &&
    prev.mappingId === next.mappingId &&
    prev.remove === next.remove &&
    prev.onRemoveItem === next.onRemoveItem &&
    prev.columnHeaderOptions === next.columnHeaderOptions &&
    prev.classId === next.classId &&
    prev.expanded === next.expanded &&
    prev.onToggle === next.onToggle &&
    prev.itemLabel === next.itemLabel &&
    dataSourceIndexEqual &&
    prev.transformationResultType === next.transformationResultType &&
    prev.dataTargetType === next.dataTargetType &&
    prev.destinationLabel === next.destinationLabel &&
    prev.selectedFieldName === next.selectedFieldName &&
    prev.language === next.language &&
    prev.attributesMap === next.attributesMap
  )
}

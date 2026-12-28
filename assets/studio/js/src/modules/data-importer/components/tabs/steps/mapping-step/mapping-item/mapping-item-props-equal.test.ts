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
import { areMappingItemPropsEqual } from './mapping-item-props-equal'

const noop = (): void => undefined
const columnHeaderOptions: MappingItemProps['columnHeaderOptions'] = []
const attributesMap: MappingItemProps['attributesMap'] = {}
const dataSourceIndex = ['code']

const row = (expanded: boolean, destinationLabel: string | undefined): MappingItemProps => ({
  fieldIndex: 0,
  mappingId: 'm1',
  remove: noop,
  onRemoveItem: noop,
  columnHeaderOptions,
  classId: 'Product',
  expanded,
  onToggle: noop,
  itemLabel: 'Code',
  dataSourceIndex,
  transformationResultType: 'default',
  dataTargetType: 'property',
  destinationLabel,
  selectedFieldName: undefined,
  language: undefined,
  attributesMap
})

describe('re-rendering a mapping when its destination label changes', () => {
  it('re-renders a collapsed mapping whose label goes missing, as its warning appears', () => {
    expect(areMappingItemPropsEqual(row(false, 'Property: code'), row(false, ''))).toBe(false)
  })

  it('skips a collapsed mapping whose label only changes text, as it shows no destination', () => {
    expect(areMappingItemPropsEqual(row(false, 'Property: code'), row(false, 'Property: sku'))).toBe(true)
  })

  it('re-renders an expanded mapping whose label changes', () => {
    expect(areMappingItemPropsEqual(row(true, 'Property: code'), row(true, 'Property: sku'))).toBe(false)
  })
})

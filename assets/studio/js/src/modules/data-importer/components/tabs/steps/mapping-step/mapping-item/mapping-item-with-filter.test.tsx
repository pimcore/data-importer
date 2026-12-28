/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React from 'react'
import { Form } from 'antd'
import { cleanup, render, screen } from '@testing-library/react'
import { MappingItemContextProvider } from '../mapping-item-context'
import { MappingItemWithFilter } from './mapping-item-with-filter'

let mockTarget: object | undefined

jest.mock('@pimcore/studio-ui-bundle', () => ({
  container: { get: () => ({ getDynamicType: () => mockTarget }) }
}))
jest.mock('./mapping-drop-zone', () => ({
  MappingDropZone: () => null
}))
// the row's editor is out of scope; its stand-in shows what the row hands it
jest.mock('./mapping-item', () => ({
  MappingItem: ({ classId, columnHeaderOptions, itemLabel, destinationLabel }: { classId?: string, columnHeaderOptions: Array<{ value: string }>, itemLabel?: string, destinationLabel?: string }) => (
    <>
      <span data-testid="item">{ `${itemLabel}@${classId}:${columnHeaderOptions.map(o => o.value).join(',')}` }</span>
      <span data-testid="destination">{ String(destinationLabel) }</span>
    </>
  )
}))

const renderRow = (mapping: object): void => {
  render(
    <Form initialValues={ { mappingConfig: [mapping] } }>
      <MappingItemContextProvider value={ { classId: 'Product', columnHeaderOptions: [{ value: 'sku', label: 'SKU' }], attributesMap: {}, sourceRows: [] } }>
        <MappingItemWithFilter
          activeFilter={ null }
          add={ () => undefined }
          expanded={ false }
          fieldIndex={ 0 }
          insertIndex={ 0 }
          isNew={ false }
          mappingId="m1"
          onDropped={ () => undefined }
          onInsertItem={ () => undefined }
          onRemoveItem={ () => undefined }
          onToggle={ () => undefined }
          remove={ () => undefined }
        />
      </MappingItemContextProvider>
    </Form>
  )
}

afterEach(() => {
  cleanup()
  mockTarget = undefined
})

describe('MappingItemWithFilter', () => {
  it('hands its row the class and the source columns of the mapping step', () => {
    renderRow({ label: 'SKU', dataSourceIndex: ['sku'] })

    expect(screen.getByTestId('item').textContent).toBe('SKU@Product:sku')
  })

  it('hands its row the destination its data target describes', () => {
    mockTarget = { getDestinationLabel: (settings: { propertyName?: string }) => `Property: ${settings.propertyName}` }
    renderRow({ label: 'Code', dataSourceIndex: ['code'], dataTarget: { type: 'property', settings: { propertyName: 'externalCode' } } })

    expect(screen.getByTestId('destination').textContent).toBe('Property: externalCode')
  })

  it('hands no destination for a data target that does not describe one', () => {
    mockTarget = {}
    renderRow({ label: 'Code', dataSourceIndex: ['code'], dataTarget: { type: 'property', settings: { propertyName: 'externalCode' } } })

    expect(screen.getByTestId('destination').textContent).toBe('undefined')
  })
})

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import type { ReactElement } from 'react'
import { act, render, renderHook, screen } from '@testing-library/react'
import type { TreeNodeProps } from '@pimcore/studio-ui-bundle/components'
import { useImportFileDivider, useImportFileMenuItem, AD_HOC_IMPORT_PERMISSION } from './use-import-file-menu-item'

jest.mock('@pimcore/studio-ui-bundle/app', () => jest.requireActual<object>('../../../../test/support/ad-hoc-import'))
jest.mock('@pimcore/studio-ui-bundle/components', () => ({
  Icon: () => null,
  useTreePermission: () => ({ isTreeActionAllowed: (action: string) => action !== mockDeniedTreeAction })
}))
jest.mock('@pimcore/studio-ui-bundle/modules/auth', () => ({ isAllowed: (permission: string) => mockIsAllowed(permission) }))
jest.mock('@pimcore/studio-ui-bundle/modules/element', () => ({
  checkElementPermission: (permissions: Record<string, boolean>, key: string) => permissions[key]
}))
jest.mock('@pimcore/studio-ui-bundle/modules/perspectives', () => ({ TreePermission: { AddObject: 'addObject' } }))
jest.mock('@pimcore/studio-ui-bundle/modules/widget-manager', () => ({ useWidgetManager: () => ({ openMainWidget: mockOpenMainWidget }) }))

let mockDeniedTreeAction: string | undefined
const mockIsAllowed = jest.fn()
const mockOpenMainWidget = jest.fn()

const folder = (given: object = {}): TreeNodeProps => ({
  id: '77',
  type: 'folder',
  label: 'Outdoor',
  permissions: { create: true, save: true },
  metaData: { dataObject: { fullPath: '/Products/Outdoor' } },
  ...given
}) as unknown as TreeNodeProps

const item = (node: TreeNodeProps): { hidden: boolean, label: ReactElement, onClick: () => void } =>
  renderHook(() => useImportFileMenuItem(node)).result.current as unknown as { hidden: boolean, label: ReactElement, onClick: () => void }

beforeEach(() => {
  mockDeniedTreeAction = undefined
  mockIsAllowed.mockReturnValue(true)
})

afterEach(() => {
  mockOpenMainWidget.mockReset()
})

describe('the menu item', () => {
  it('shows on a folder for a user with the right and create and save on it', () => {
    const shown = item(folder())
    expect(shown.hidden).toBe(false)
    render(shown.label)
    expect(screen.getByText('Import File')).toBeTruthy()
    expect(mockIsAllowed).toHaveBeenCalledWith(AD_HOC_IMPORT_PERMISSION)
  })

  it('marks its label so its entry gets its own hover', () => {
    render(item(folder()).label)
    expect(screen.getByText('Import File').className).toBe('label')
  })

  it('does not show on an object', () => {
    expect(item(folder({ type: 'object' })).hidden).toBe(true)
  })

  it('does not show without the right', () => {
    mockIsAllowed.mockReturnValue(false)

    expect(item(folder()).hidden).toBe(true)
  })

  it.each([
    ['create', { create: false, save: true }],
    ['save', { create: true, save: false }]
  ])('does not show without %s on the folder', (_, permissions) => {
    expect(item(folder({ permissions })).hidden).toBe(true)
  })

  it('does not show where the perspective forbids adding objects', () => {
    mockDeniedTreeAction = 'addObject'

    expect(item(folder()).hidden).toBe(true)
  })

  it('does not show where the perspective switched it off', () => {
    mockDeniedTreeAction = 'importFile'

    expect(item(folder()).hidden).toBe(true)
  })

  it('opens the import of the folder in a main tab', () => {
    const menuItem = item(folder())
    act(() => { menuItem.onClick() })

    expect(mockOpenMainWidget).toHaveBeenCalledTimes(1)
    const [tab] = mockOpenMainWidget.mock.calls[0]
    expect(tab).toEqual({
      name: 'Import file into Outdoor',
      id: tab.config.tabId,
      component: 'data-importer-ad-hoc-import',
      config: {
        label: 'Import file into Outdoor',
        icon: { type: 'name', value: 'upload-import' },
        tabId: tab.config.tabId,
        target: { folderId: 77, folderPath: '/Products/Outdoor', folderLabel: 'Outdoor' }
      }
    })
  })

  it('opens a tab of its own for every import, also into the same folder', () => {
    const menuItem = item(folder())
    act(() => { menuItem.onClick() })
    act(() => { menuItem.onClick() })

    const [[first], [second]] = mockOpenMainWidget.mock.calls
    expect(first.id).not.toBe(second.id)
  })

  it('falls back to the label for a node without its object', () => {
    const menuItem = item(folder({ label: 'home', metaData: {} }))
    act(() => { menuItem.onClick() })

    const [tab] = mockOpenMainWidget.mock.calls[0]
    expect(tab.config.target).toEqual({ folderId: 77, folderPath: '/home', folderLabel: 'home' })
    expect(tab.name).toBe('Import file into home')
  })

  it('sets the entry off with a divider where it shows', () => {
    expect(renderHook(() => useImportFileDivider(folder(), 'before')).result.current).toEqual({ type: 'divider', key: 'before', className: 'divider' })
  })

  it('leaves out the divider where the entry does not show', () => {
    expect(renderHook(() => useImportFileDivider(folder({ type: 'object' }), 'before')).result.current).toBeNull()

    mockIsAllowed.mockReturnValue(false)
    expect(renderHook(() => useImportFileDivider(folder(), 'before')).result.current).toBeNull()
  })
})

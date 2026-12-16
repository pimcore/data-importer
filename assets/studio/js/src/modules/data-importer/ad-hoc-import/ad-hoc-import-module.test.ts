/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { AdHocImportModule } from '.'
import type { Widget } from '@pimcore/studio-ui-bundle/modules/widget-manager'
import { AdHocImportWidget } from './ad-hoc-import-widget'
import { ImportObjectsWidget } from './import-objects/import-objects-widget'
import { forgetImportTab, setImportTabState } from './import-tab'
import { ImportTabTitle } from './import-tab-title'

const mockContextMenu = { registerToSlot: jest.fn() }
const mockWidgets = { registerWidget: jest.fn() }
const mockTreePermissions = { registerItem: jest.fn() }
const mockGet = jest.fn()

jest.mock('@pimcore/studio-ui-bundle', () => ({
  container: {
    get: (id: string) => mockGet(id)
  }
}))
jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  serviceIds: {
    'App/ContextMenuRegistry/ContextMenuRegistry': 'context-menu',
    widgetManager: 'widgets',
    elementTreeWidgetPermissionRegistry: 'tree-permissions',
    widgetRestorerRegistry: 'widget-restorers'
  }
}))
jest.mock('@pimcore/studio-ui-bundle/modules/app', () => ({
  contextMenuConfig: { dataObjectTree: { name: 'data-object.tree', priority: { addFolder: 120, rename: 200 } } }
}))
jest.mock('./ad-hoc-import-widget', () => ({ AdHocImportWidget: () => null }))
jest.mock('./import-tab-title', () => ({ ImportTabTitle: () => null }))
jest.mock('./import-objects/import-objects-widget', () => ({ ImportObjectsWidget: () => null }))
jest.mock('./use-import-file-menu-item', () => ({
  IMPORT_FILE_TREE_PERMISSION: 'importFile',
  useImportFileMenuItem: () => ({ key: 'importFile' }),
  useImportFileDivider: (_node: unknown, key: string) => ({ type: 'divider', key })
}))

interface Entry { slot: string, name: string, priority: number, useMenuItem: (context: object) => unknown }

const registeredEntries = (): Entry[] => mockContextMenu.registerToSlot.mock.calls
  .map(([slot, entry]: [string, Omit<Entry, 'slot'>]) => ({ slot, ...entry }))
  .sort((a: Entry, b: Entry) => a.priority - b.priority)

beforeEach(() => {
  mockGet.mockImplementation((id: string) => ({ 'context-menu': mockContextMenu, widgets: mockWidgets, 'tree-permissions': mockTreePermissions })[id])
  mockWidgets.registerWidget.mockClear()
})

type TabNode = Parameters<NonNullable<Widget['isModified']>>[0]

const registeredWidget = (name: string): Widget =>
  mockWidgets.registerWidget.mock.calls.map(([widget]) => widget).find((widget: { name: string }) => widget.name === name)

describe('AdHocImportModule', () => {
  it('adds the menu item to the data object tree between two dividers, after adding and before renaming', () => {
    mockContextMenu.registerToSlot.mockClear()
    AdHocImportModule.onInit()

    const entries = registeredEntries()
    expect(entries.map(({ slot }) => slot)).toEqual(['data-object.tree', 'data-object.tree', 'data-object.tree'])
    expect(entries.map(({ useMenuItem }) => useMenuItem({ target: {} }))).toEqual([
      { type: 'divider', key: 'importFileDividerBefore' },
      { key: 'importFile' },
      { type: 'divider', key: 'importFileDividerAfter' }
    ])
    expect(entries[0].priority).toBeGreaterThan(120)
    expect(entries[2].priority).toBeLessThan(200)
  })

  it('lets a perspective switch the menu item off for its data object tree', () => {
    mockTreePermissions.registerItem.mockClear()
    AdHocImportModule.onInit()

    expect(mockTreePermissions.registerItem).toHaveBeenCalledWith('data-object', { key: 'importFile', priority: 350 })
  })

  it('registers the import as a tab whose title asks before an import in progress is closed', () => {
    AdHocImportModule.onInit()

    const widget = registeredWidget('data-importer-ad-hoc-import')
    expect(widget.component).toBe(AdHocImportWidget)
    expect(widget.titleComponent).toBe(ImportTabTitle)

    const node = { getId: () => 'data-importer-ad-hoc-import-1' } as unknown as TabNode
    expect(widget.isModified!(node)).toBe(false)
    setImportTabState('data-importer-ad-hoc-import-1', { inProgress: true })
    expect(widget.isModified!(node)).toBe(true)
    forgetImportTab('data-importer-ad-hoc-import-1')
  })

  // Studio drops a tab no restorer supports from the saved layout and closes it on restore
  it('registers no restorer, so a reload does not bring an import tab back', () => {
    AdHocImportModule.onInit()

    expect(mockGet).not.toHaveBeenCalledWith('widget-restorers')
  })

  it('registers the tab that lists the objects an import saved', () => {
    AdHocImportModule.onInit()

    expect(registeredWidget('data-importer-ad-hoc-import-objects').component).toBe(ImportObjectsWidget)
  })
})

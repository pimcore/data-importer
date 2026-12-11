/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import type React from 'react'
import { container, type AbstractModule } from '@pimcore/studio-ui-bundle'
import { serviceIds } from '@pimcore/studio-ui-bundle/app'
import {
  componentConfig,
  contextMenuConfig,
  type ComponentRegistryInterface,
  type ContextMenuRegistry,
  type DataObjectTreeContextMenuProps
} from '@pimcore/studio-ui-bundle/modules/app'
import { type WidgetRegistry } from '@pimcore/studio-ui-bundle/modules/widget-manager'
import { AdHocImportHost } from './ad-hoc-import-host'
import { ImportObjectsWidget } from './import-objects/import-objects-widget'
import { IMPORT_OBJECTS_WIDGET } from './import-objects/open-import-objects'
import { useImportFileDivider, useImportFileMenuItem } from './use-import-file-menu-item'

export const AdHocImportModule: AbstractModule = {
  onInit () {
    const config = contextMenuConfig.dataObjectTree

    const contextMenu = container.get<ContextMenuRegistry>(serviceIds['App/ContextMenuRegistry/ContextMenuRegistry'])
    // after what else adds to the folder, between two dividers
    contextMenu.registerToSlot(config.name, {
      name: 'importFileDividerBefore',
      priority: config.priority.addFolder + 1,
      useMenuItem: (context: DataObjectTreeContextMenuProps) => useImportFileDivider(context.target, 'importFileDividerBefore')
    })
    contextMenu.registerToSlot(config.name, {
      name: 'importFile',
      priority: config.priority.addFolder + 2,
      useMenuItem: (context: DataObjectTreeContextMenuProps) => useImportFileMenuItem(context.target)
    })
    contextMenu.registerToSlot(config.name, {
      name: 'importFileDividerAfter',
      priority: config.priority.addFolder + 3,
      useMenuItem: (context: DataObjectTreeContextMenuProps) => useImportFileDivider(context.target, 'importFileDividerAfter')
    })

    // always mounted, so the dialog outlives the menu; it renders nothing until opened
    container.get<ComponentRegistryInterface>(serviceIds['App/ComponentRegistry/ComponentRegistry']).registerToSlot(componentConfig.leftSidebar.slot.name, {
      name: 'dataImporterAdHocImport',
      component: AdHocImportHost
    })

    // the objects an import saved, in a tab of their own
    container.get<WidgetRegistry>(serviceIds.widgetManager).registerWidget({
      name: IMPORT_OBJECTS_WIDGET,
      component: ImportObjectsWidget as React.ComponentType
    })
  }
}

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
import { createStyles, useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Icon, useTreePermission, type ItemType, type TreeNodeProps } from '@pimcore/studio-ui-bundle/components'
import { isAllowed } from '@pimcore/studio-ui-bundle/modules/auth'
import { checkElementPermission } from '@pimcore/studio-ui-bundle/modules/element'
import { TreePermission } from '@pimcore/studio-ui-bundle/modules/perspectives'
import { useWidgetManager } from '@pimcore/studio-ui-bundle/modules/widget-manager'
import { BOLD } from './dialog-layout'
import { adHocImportTab, titleFolder, type AdHocImportTarget } from './import-tab'

export const AD_HOC_IMPORT_PERMISSION = 'plugin_data_importer_ad_hoc_import'
// the server adds it to every data object tree, on by default
export const IMPORT_FILE_TREE_PERMISSION = 'importFile'

// Studio's menu item replaces the item's className, so the hover is styled from the label up to its entry;
// one selector per rule: emotion leaves the & in :has() unresolved inside a selector list
const useStyles = createStyles(({ token, css }) => {
  const hovered = `
    background-color: ${token.purple1} !important;
    color: ${token.purple9};
    font-weight: ${BOLD};
  `

  return {
    label: css`
      .ant-dropdown-menu .ant-dropdown-menu-item:has(&):hover {
        ${hovered}
      }

      .ant-dropdown-menu .ant-dropdown-menu-item-active:has(&) {
        ${hovered}
      }
    `,
    // the menu leaves out hidden items, so a divider without a shown item on its side sits at an edge or by another divider
    divider: css`
      &:first-child {
        display: none;
      }

      &:last-child {
        display: none;
      }

      [role=separator] + & {
        display: none;
      }

      &:has(+ [role=separator]) {
        display: none;
      }
    `
  }
})

const useCanImportFile = (node: TreeNodeProps): boolean => {
  const { isTreeActionAllowed } = useTreePermission()

  return node.type === 'folder' &&
    isAllowed(AD_HOC_IMPORT_PERMISSION) &&
    isTreeActionAllowed(TreePermission.AddObject) &&
    isTreeActionAllowed(IMPORT_FILE_TREE_PERMISSION) &&
    checkElementPermission(node.permissions, 'create') &&
    checkElementPermission(node.permissions, 'save')
}

export const useImportFileMenuItem = (node: TreeNodeProps): ItemType => {
  const { t } = useTranslation()
  const { styles } = useStyles()
  const { openMainWidget } = useWidgetManager()

  return {
    label: <span className={ styles.label }>{t('data-importer.ad-hoc-import.menu-item')}</span>,
    key: 'importFile',
    icon: <Icon value="upload-import" />,
    hidden: !useCanImportFile(node),
    onClick: () => {
      const target: AdHocImportTarget = {
        folderId: Number.parseInt(node.id),
        folderPath: node.metaData?.dataObject?.fullPath ?? `/${node.label}`,
        folderLabel: node.label
      }
      openMainWidget(adHocImportTab(target, t('data-importer.ad-hoc-import.title', {
        path: titleFolder(target),
        interpolation: { escapeValue: false }
      })))
    }
  }
}

// sets the entry off from adding above and editing below; only where the entry shows, its styles drop a divider with nothing beside it
export const useImportFileDivider = (node: TreeNodeProps, key: string): ItemType => {
  const { styles } = useStyles()

  return useCanImportFile(node) ? { type: 'divider', key, className: styles.divider } : null
}

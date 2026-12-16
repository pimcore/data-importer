/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { useSyncExternalStore } from 'react'
import { type WidgetManagerTabConfig } from '@pimcore/studio-ui-bundle/modules/widget-manager'

export interface AdHocImportTarget {
  folderId: number
  // the folder's path; shown in the title and where new objects go by default
  folderPath: string
  // for the title of the root folder, whose path is empty
  folderLabel: string
}

export interface AdHocImportWidgetProps {
  tabId: string
  target: AdHocImportTarget
}

// no widget restorer is registered for it: Studio drops the tab from the saved layout, so a reload does not bring it back
export const AD_HOC_IMPORT_WIDGET = 'data-importer-ad-hoc-import'

// the tab names the folder alone, its path would crowd the tab; the root has no name of its own and keeps its label
export const titleFolder = ({ folderPath, folderLabel }: AdHocImportTarget): string => {
  const parts = folderPath.split('/').filter((part) => part !== '')

  return parts.length === 0 ? folderLabel : parts[parts.length - 1]
}

let opened = 0

// every import opened is a tab of its own, so several run side by side
export const adHocImportTab = (target: AdHocImportTarget, title: string): WidgetManagerTabConfig => {
  opened += 1
  const tabId = `${AD_HOC_IMPORT_WIDGET}-${Date.now()}-${opened}`
  const props: AdHocImportWidgetProps = { tabId, target }

  return {
    name: title,
    id: tabId,
    component: AD_HOC_IMPORT_WIDGET,
    config: {
      label: title,
      icon: { type: 'name', value: 'upload-import' },
      ...props
    }
  }
}

export interface ImportTabState {
  // closing the tab would lose an upload, a stored file or a check not imported yet
  inProgress: boolean
  title?: string
}

const IDLE: ImportTabState = { inProgress: false }

// what the tab's title, rendered outside the widget, shows of the import in it
const states = new Map<string, ImportTabState>()
const listeners = new Set<() => void>()

const notify = (): void => { listeners.forEach((listener) => { listener() }) }

export const setImportTabState = (tabId: string, state: ImportTabState): void => {
  const current = states.get(tabId)
  if (current?.inProgress === state.inProgress && current.title === state.title) {
    return
  }
  states.set(tabId, state)
  notify()
}

export const forgetImportTab = (tabId: string): void => {
  if (states.delete(tabId)) {
    notify()
  }
}

export const importTabState = (tabId: string): ImportTabState => states.get(tabId) ?? IDLE

const subscribe = (listener: () => void): (() => void) => {
  listeners.add(listener)

  return () => { listeners.delete(listener) }
}

export const useImportTabState = (tabId: string): ImportTabState => useSyncExternalStore(subscribe, () => importTabState(tabId))

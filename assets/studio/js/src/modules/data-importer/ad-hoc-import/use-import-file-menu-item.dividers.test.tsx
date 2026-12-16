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
import { Menu } from 'antd'
import { render, renderHook } from '@testing-library/react'
import type { TreeNodeProps } from '@pimcore/studio-ui-bundle/components'
import { useImportFileDivider } from './use-import-file-menu-item'

// antd-style injects the real rules into the page, so the computed display is what the menu shows
jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  createStyles: jest.requireActual<{ createStyles: unknown }>('antd-style').createStyles,
  useTranslation: () => ({ t: (key: string) => key })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => ({ Icon: () => null, useTreePermission: () => ({ isTreeActionAllowed: () => true }) }))
jest.mock('@pimcore/studio-ui-bundle/modules/auth', () => ({ isAllowed: () => true }))
jest.mock('@pimcore/studio-ui-bundle/modules/element', () => ({ checkElementPermission: () => true }))
jest.mock('@pimcore/studio-ui-bundle/modules/perspectives', () => ({ TreePermission: { AddObject: 'addObject' } }))

const folder = { id: '77', type: 'folder', label: 'Outdoor', permissions: {} } as unknown as TreeNodeProps

const divider = (key: string): { type: 'divider', key: string, className?: string } =>
  renderHook(() => useImportFileDivider(folder, key)).result.current as { type: 'divider', key: string, className?: string }

// as Studio's menu does: hidden items are left out before the menu renders
const shownDividers = (above: string[], below: string[]): string[] => {
  const items = [
    ...above.map(key => key === '-' ? { type: 'divider' as const, key: `${key}${Math.random()}` } : { key, label: key }),
    divider('before'),
    { key: 'importFile', label: 'Import file' },
    divider('after'),
    ...below.map(key => key === '-' ? { type: 'divider' as const, key: `${key}${Math.random()}` } : { key, label: key })
  ]
  const { container, unmount } = render(<Menu items={ items } />)
  const shown = Array.from(container.querySelectorAll('[role=separator]'))
    .filter(line => window.getComputedStyle(line).display !== 'none')
    .map(line => items.find(item => 'className' in item && item.className !== undefined && line.classList.contains(item.className)) === undefined ? 'other' : 'ours')
  unmount()

  return shown
}

describe('the dividers around the menu entry', () => {
  it('show where the menu has an item on both sides', () => {
    expect(shownDividers(['addFolder'], ['rename'])).toEqual(['ours', 'ours'])
  })

  it('leave out the one above when no item above shows', () => {
    expect(shownDividers([], ['rename'])).toEqual(['ours'])
  })

  it('leave out the one below when no item below shows', () => {
    expect(shownDividers(['addFolder'], [])).toEqual(['ours'])
  })

  it('leave out both when the entry is the only item', () => {
    expect(shownDividers([], [])).toEqual([])
  })

  it('leave out ours where another divider already sits beside it', () => {
    expect(shownDividers(['addFolder', '-'], ['rename'])).toEqual(['other', 'ours'])
    expect(shownDividers(['addFolder'], ['-', 'rename'])).toEqual(['ours', 'other'])
  })
})

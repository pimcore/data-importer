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
import { act, render, screen } from '@testing-library/react'
import type { TabTitleOuterContainerProps } from '@pimcore/studio-ui-bundle/modules/widget-manager'
import { forgetImportTab, setImportTabState } from './import-tab'
import { ImportTabTitle } from './import-tab-title'

// Studio's title asks before it closes a modified tab
jest.mock('@pimcore/studio-ui-bundle/modules/widget-manager', () => ({
  TabTitleContainer: ({ modified, title }: { modified?: boolean, title?: string }) => (
    <span data-modified={ String(modified) }>{ title ?? 'from the config' }</span>
  )
}))

const TAB_ID = 'data-importer-ad-hoc-import-1'
const node = { getId: () => TAB_ID } as unknown as TabTitleOuterContainerProps['node']

afterEach(() => {
  act(() => { forgetImportTab(TAB_ID) })
})

describe('the title of an import tab', () => {
  it('shows the label it opened with until the import names its own', () => {
    render(<ImportTabTitle node={ node } />)

    expect(screen.getByText('from the config').dataset.modified).toBe('false')
  })

  it('marks the tab modified while the import is in progress, and follows its title', () => {
    render(<ImportTabTitle node={ node } />)

    act(() => { setImportTabState(TAB_ID, { inProgress: true, title: 'Import prices.csv into Products' }) })
    expect(screen.getByText('Import prices.csv into Products').dataset.modified).toBe('true')

    act(() => { setImportTabState(TAB_ID, { inProgress: false, title: 'Import prices.csv into Products' }) })
    expect(screen.getByText('Import prices.csv into Products').dataset.modified).toBe('false')
  })
})

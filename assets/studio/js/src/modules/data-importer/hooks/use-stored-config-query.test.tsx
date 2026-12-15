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
import { cleanup, render } from '@testing-library/react'
import { PreviewScopeProvider } from '../components/preview-scope'
import { useStoredConfigQuery } from './use-stored-config-query'

const getQuery = jest.fn()

jest.mock('../data-importer-api-slice-enhanced', () => ({
  useBundleDataImporterConfigGetQuery: (...args: unknown[]) => getQuery(...args)
}))

const Probe = (): React.JSX.Element => {
  useStoredConfigQuery('car-import')

  return <span />
}

afterEach(() => {
  cleanup()
  getQuery.mockClear()
})

describe('the stored configuration', () => {
  it('reaches the editor as it is stored', () => {
    render(<Probe />)

    expect(getQuery.mock.calls).toEqual([[{ name: 'car-import' }]])
  })

  it('reaches a review without its loader credentials', () => {
    render(<PreviewScopeProvider scope="cs-1"><Probe /></PreviewScopeProvider>)

    expect(getQuery.mock.calls).toEqual([[{ name: 'car-import', maskCredentials: true }]])
  })
})

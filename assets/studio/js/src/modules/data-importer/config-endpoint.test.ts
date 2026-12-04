/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { configureStore } from '@reduxjs/toolkit'
import { api } from './data-importer-api-slice.gen'
import type * as RtkQuery from '@reduxjs/toolkit/query/react'

const sent: unknown[] = []

// Studio's base api, with a base query that records the request instead of sending it
jest.mock('@pimcore/studio-ui-bundle/api', () => {
  const { createApi } = jest.requireActual<typeof RtkQuery>('@reduxjs/toolkit/query/react')

  return {
    api: createApi({
      baseQuery: async (args: unknown) => {
        sent.push(args)
        return await Promise.resolve({ data: {} })
      },
      endpoints: () => ({})
    })
  }
})

const store = configureStore({
  reducer: { [api.reducerPath]: api.reducer },
  middleware: (getDefaultMiddleware) => getDefaultMiddleware().concat(api.middleware)
})

// the client is generated: a schema without the parameter would drop it without an error
it('asks for masked credentials when a read-only view does', async () => {
  await store.dispatch(api.endpoints.bundleDataImporterConfigGet.initiate({ name: 'products', maskCredentials: true }))

  expect(sent).toEqual([{ url: '/pimcore-studio/api/bundle/data-importer/config/products', params: { maskCredentials: true } }])
})

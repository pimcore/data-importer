/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

// a module of its own, so its names do not clash with the other style tests'
export {}

type StyleFactory = (utils: { token: Record<string, unknown>, css: typeof String.raw }) => Record<string, string>

let mockStyleFactory: StyleFactory | undefined

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  createStyles: (factory: StyleFactory) => {
    mockStyleFactory = factory
    return () => ({ styles: {} })
  },
  useTranslation: () => ({ t: (key: string) => key })
}))
jest.mock('@pimcore/studio-ui-bundle/api', () => ({ getPrefix: () => '/pimcore-studio/api' }))
jest.mock('@pimcore/studio-ui-bundle/components', () => ({}))
jest.mock('../../data-importer-api-slice-enhanced', () => ({}))

describe('the import\'s objects list', () => {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  require('./import-objects-widget')
  const styles = mockStyleFactory!({
    token: { fontWeightStrong: 600, marginSM: 12 },
    css: String.raw
  })

  it('writes the chosen kind in bold (700) as the board does, not the theme\'s strong weight', () => {
    expect(styles.kinds).toMatch(/\.ant-segmented-item-selected \{\s*font-weight: bold;/)
  })
})

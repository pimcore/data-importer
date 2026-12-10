/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

type StyleFactory = (utils: { token: Record<string, unknown>, css: typeof String.raw }) => Record<string, string>

let mockStyleFactory: StyleFactory | undefined

jest.mock('@pimcore/studio-ui-bundle/app', () => ({
  createStyles: (factory: StyleFactory) => {
    mockStyleFactory = factory
    return () => ({ styles: {} })
  },
  useTranslation: () => ({ t: (key: string) => key })
}))
jest.mock('@pimcore/studio-ui-bundle/components', () => ({ Steps: () => null }))

describe('the dialog steps', () => {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  require('./dialog-steps')
  const styles = mockStyleFactory!({
    token: {
      fontSize: 12,
      fontSizeSM: 10,
      fontSizeLG: 16,
      colorPrimary: 'purple',
      colorPrimaryBg: 'light-purple'
    },
    css: String.raw
  })

  it('writes the step numbers at the body size, not antd\'s smaller one', () => {
    expect(styles.steps).toMatch(/\.ant-steps-item-icon \{\s*font-size: 12px;\s*line-height: 1;/)
    expect(styles.steps).toMatch(/\.ant-steps-item-icon \.ant-steps-icon \{\s*font-size: inherit;\s*line-height: inherit;/)
  })

  it('draws a finished step as a light circle with the check in the primary colour', () => {
    expect(styles.steps).toMatch(/\.ant-steps-item-finish \.ant-steps-item-icon \{\s*background-color: light-purple;\s*border-color: light-purple;/)
    expect(styles.steps).toMatch(/\.ant-steps-item-finish \.ant-steps-item-icon \.ant-steps-icon \{\s*color: purple !important;/)
  })
})

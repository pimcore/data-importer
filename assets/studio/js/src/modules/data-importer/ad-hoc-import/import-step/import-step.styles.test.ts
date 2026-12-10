/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { theme } from 'antd'
import { useStyles } from './import-step.styles'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({ createStyles: (build: unknown) => build }))

type Build = (theme: { token: Record<string, unknown>, css: typeof String.raw }) => Record<string, string>

const luminance = (hex: string): number => {
  const [r, g, b] = [1, 3, 5]
    .map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
    .map((v) => v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)

  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

const contrast = (a: string, b: string): number => {
  const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x)

  return (light + 0.05) / (dark + 0.05)
}

describe('the result card', () => {
  const token = theme.getDesignToken({ token: { colorPrimary: '#722ed1', fontSize: 12 } })
  const styles = (useStyles as unknown as Build)({ token: { ...token, Table: {} }, css: String.raw })

  // 12px bold is not large text, so WCAG AA needs 4.5:1 on the white card
  it('shows "Import complete" readable on white', () => {
    const colour = /\bcolor: (#[0-9a-f]{6});/i.exec(styles.complete)?.[1] ?? ''

    expect(colour).toBe(token.green8)
    expect(contrast(colour, token.colorBgContainer)).toBeGreaterThanOrEqual(4.5)
  })
})

describe('the result card\'s footnote', () => {
  const token = theme.getDesignToken({ token: { colorPrimary: '#722ed1', fontSize: 12 } })
  const styles = (useStyles as unknown as Build)({ token: { ...token, Table: {} }, css: String.raw })

  it('keeps 10px above and below its line and the card\'s 32px at the sides', () => {
    expect(styles.resultFootnote).toMatch(new RegExp(`padding: 10px ${token.paddingXL}px;`))
    expect(token.paddingXL).toBe(32)
  })
})

describe('the table of rows not saved', () => {
  const token = theme.getDesignToken({ token: { colorPrimary: '#722ed1', fontSize: 12 } })
  const styles = (useStyles as unknown as Build)({ token: { ...token, Table: {} }, css: String.raw })
  const rule = (selector: string): string => {
    const start = styles.failures.indexOf(`${selector} {`)

    return start === -1 ? '' : styles.failures.slice(start, styles.failures.indexOf('}', start))
  }

  it('draws lines between the rows only, none between the columns but the table\'s own left edge', () => {
    expect(rule('&& .ant-table-cell:not(:first-child)')).toMatch(/border-left: 0;/)
  })

  it('draws no split lines between the header cells', () => {
    expect(rule('&& .ant-table-thead > tr > th:not(:last-child):not(.ant-table-selection-column):not(.ant-table-row-expand-icon-cell):not([colspan])::before'))
      .toMatch(/display: none;/)
  })

  it('makes each row one 20px line with 4px above and below and its divider, 29px', () => {
    expect(rule('&& td')).toMatch(/line-height: 20px;/)
    expect(rule('&& .ant-table-row')).toMatch(/height: 29px;/)
  })
})

describe('the import step\'s spacing', () => {
  const token = theme.getDesignToken({ token: { colorPrimary: '#722ed1', fontSize: 12 } })
  const styles = (useStyles as unknown as Build)({ token: { ...token, Table: {} }, css: String.raw })

  // the steps band leaves 12px (marginSM) and the modal's footer 16px: 8px and 4px more make the board's 20px
  it('keeps 20px to the steps\' line above and the footer\'s line below', () => {
    expect(styles.body).toMatch(new RegExp(`padding: ${20 - token.marginSM}px 0 ${20 - 16}px;`))
  })

  it('keeps 16px between a notice and the counts below it', () => {
    expect(styles.notSaved).toMatch(/margin-bottom: 16px;/)
  })
})

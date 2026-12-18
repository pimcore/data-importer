/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { useStyles } from './preview-step.styles'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({ createStyles: (build: unknown) => build }))

type Build = (theme: { token: Record<string, unknown>, css: typeof String.raw }) => Record<string, string>

describe('the preview grid', () => {
  const styles = (useStyles as unknown as Build)({
    token: {
      red7: 'dark-red',
      colorErrorText: 'light-red',
      colorWarningText: 'light-gold',
      colorTextTertiary: 'grey',
      colorBorderContainer: 'light-grey',
      lineWidth: 1,
      fontSizeHeading3: 20,
      lineHeightHeading3: 1.4,
      Colors: { Brand: { Warning: { colorWarningText: 'dark-gold' } } }
    },
    css: String.raw
  })

  // the lighter text tokens stay below 4.5:1 on the tinted rows
  it('writes the message of a skipped row in the dark red the tinted row stays readable on', () => {
    expect(styles.error).toMatch(/color: dark-red;/)
  })

  it('writes the message of a row imported without its invalid values in Studio\'s warning text colour', () => {
    expect(styles.warning).toMatch(/color: dark-gold;/)
  })

  // Studio's fourth heading is 16px on its 12px base, the board's counts are 20px on 28px
  it('sets the counts in the size of the board\'s figures', () => {
    expect(styles.number).toMatch(/font-size: 20px;\s*line-height: 1.4;/)
  })

  it('writes the row number in the tertiary text colour', () => {
    expect(styles.rowNumber).toMatch(/color: grey;/)
  })

  // Studio's grid as it is: only the tint of a row is the preview's own
  it('keeps the grid\'s own lines and only tints the rows that are skipped or incomplete', () => {
    expect(styles.grid).not.toMatch(/border/)
    // the grid gives its cells a background of their own: the tint must be more specific
    expect(styles.grid).toMatch(/\.ant-table-tbody > tr\.ant-table-row:has\(\.ad-hoc-import-row-error\) > td \{/)
    expect(styles.grid).toMatch(/\.ant-table-tbody > tr\.ant-table-row:has\(\.ad-hoc-import-row-warning\) > td \{/)
  })

  it('shows a value on one line, cut off at its column, the whole of it on hover', () => {
    expect(styles.cell).toMatch(/text-overflow: ellipsis;/)
    expect(styles.cell).toMatch(/white-space: nowrap;/)
  })

  // the step fills the tab and the rows take what the counts and the pager leave
  it('gives the rows the height the tab leaves', () => {
    expect(styles.step).toMatch(/flex: 1 1 auto;/)
    expect(styles.tableFrame).toMatch(/flex: 1 1 0;/)
    expect(styles.tableFrame).toMatch(/overflow: hidden;/)
    expect(styles.table).toMatch(/overflow: auto;/)
    expect(styles.table).not.toMatch(/clamp/)
  })

  it('leaves the pager as Studio draws it', () => {
    expect(styles.total).toMatch(/border-right: 1px solid light-grey;/)
    expect(styles.pagination).not.toMatch(/ant-/)
  })
})

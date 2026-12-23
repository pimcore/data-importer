/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { createStyles } from '@pimcore/studio-ui-bundle/app'

export const ROW_ERROR_MARK = 'ad-hoc-import-row-error'
export const ROW_WARNING_MARK = 'ad-hoc-import-row-warning'

export const useStyles = createStyles(({ token, css }) => ({
  // the rows take the height the tab leaves
  step: css`
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
    min-height: 0;
  `,
  counts: css`
    display: flex;
    gap: ${token.marginSM}px;
    margin-bottom: ${token.margin}px;
  `,
  count: css`
    flex: 1 1 0;
    border: 1px solid ${token.colorBorderSecondary};
    border-radius: ${token.borderRadiusLG}px;
    padding: ${token.paddingXS}px ${token.paddingSM}px;
    display: flex;
    flex-direction: column;
  `,
  countWithErrors: css`
    border-color: ${token.colorErrorBorder};
    background: ${token.colorErrorBg};
  `,
  number: css`
    font-size: ${token.fontSizeHeading3}px;
    line-height: ${token.lineHeightHeading3};
    font-weight: ${token.fontWeightStrong};
  `,
  label: css`
    color: ${token.colorTextSecondary};
  `,
  checked: css`
    display: flex;
    align-items: center;
    gap: ${token.marginXS}px;
    margin-bottom: ${token.marginXS}px;
  `,
  checkedTitle: css`
    font-weight: ${token.fontWeightStrong};
  `,
  // the grid's flex box around a cell's text, padded as its own cells are
  cellBox: css`
    align-items: center;
    min-width: 0;
    padding: 0 ${token.paddingXS}px;
  `,
  // one line, cut off at the column's edge; the whole value on hover
  cell: css`
    display: block;
    width: 100%;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  `,
  matchValue: css`
    font-weight: ${token.fontWeightStrong};
  `,
  rowNumber: css`
    color: ${token.colorTextTertiary};
  `,
  // the error text tokens fail AA contrast on the tinted rows, these darker shades of the same hues pass
  error: css`
    color: ${token.red7};
  `,
  warning: css`
    color: ${token.Colors.Brand.Warning.colorWarningText};
  `,
  // the rows scroll in the height left, so the footer stays in view
  // the frame does not scroll, so the pointer's anchor never widens what the table scrolls over
  tableFrame: css`
    position: relative;
    display: flex;
    flex: 1 1 0;
    min-height: 160px;
    overflow: hidden;
  `,
  table: css`
    flex: 1 1 auto;
    min-width: 0;
    overflow: auto;
    transition: opacity ${token.motionDurationMid};
  `,
  // the rows shown while the next page loads
  pending: css`
    opacity: 0.45;
  `,
  pointer: css`
    position: absolute;
    top: 0;
    left: 0;
    pointer-events: none;
  `,
  // Studio's grid takes no class per row, a row is tinted through what its cells hold;
  // as specific as the grid's own cell background, plus the mark, so the tint wins
  grid: css`
    .ant-table-tbody > tr.ant-table-row:has(.${ROW_ERROR_MARK}) > td {
      background: ${token.colorErrorBg};
    }

    .ant-table-tbody > tr.ant-table-row:has(.${ROW_WARNING_MARK}) > td {
      background: ${token.colorWarningBg};
    }
  `,
  pagination: css`
    margin-top: ${token.marginXS}px;
  `,

  total: css`
    padding-right: ${token.paddingXS}px;
    border-right: ${token.lineWidth}px solid ${token.colorBorderContainer};
    white-space: nowrap;
  `
}))

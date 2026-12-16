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
import { ROW_COLUMNS, ROW_MIN_WIDTH } from './mapping-row.styles'

const BAR_WIDTH = 220

export const useStyles = createStyles(({ token, css }) => ({
  summary: css`
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: ${token.marginSM}px;
    padding: ${token.paddingSM}px ${token.paddingLG}px;
    margin: 0 -${token.paddingLG}px;
    border-block: 1px solid ${token.colorBorderSecondary};
    background: ${token.colorFillAdditional};
  `,
  summaryCount: css`
    display: flex;
    flex-direction: column;
    min-width: ${BAR_WIDTH}px;
    font-weight: ${token.fontWeightStrong};
  `,
  bar: css`
    display: flex;
    width: ${BAR_WIDTH}px;
    height: 6px;
    overflow: hidden;
    border-radius: 3px;
    background: ${token.colorBorderSecondary};
  `,
  barMapped: css`
    background: ${token.colorSuccess};
  `,
  // Studio has no token for the design's #bfbfbf; its disabled text (0.55 black) is far darker, its border grey is closest
  barSkipped: css`
    background: ${token.colorBorder};
  `,
  spacer: css`
    flex-grow: 1;
  `,
  note: css`
    display: flex;
    align-items: center;
    gap: ${token.marginSM}px;
    padding: ${token.paddingXS}px ${token.paddingLG}px;
    margin: 0 -${token.paddingLG}px;
    border-bottom: 1px solid ${token.colorBorderSecondary};
  `,
  noteIcon: css`
    color: ${token.colorPrimary};
  `,
  // the table takes the height left and scrolls itself
  fill: css`
    flex: 1 1 auto;
    min-height: 0;
  `,
  // a row scrolled into view never sits under the sticky head
  table: css`
    flex: 1 1 auto;
    min-height: 120px;
    overflow: auto;
    scroll-padding-top: ${token.paddingXXS * 2 + Math.round(token.fontSize * token.lineHeight)}px;
  `,
  // the filters and the skip button of the design are one height
  summaryButton: css`
    &.ant-btn {
      height: ${token.controlHeight - token.paddingXXS}px;
      padding-inline: 10px;
    }
  `,
  // the required fields' tags keep their success or error fill with the text colour, readable at AA
  requiredTag: css`
    &.ant-tag {
      color: ${token.colorText};
    }
  `,
  rows: css`
    min-width: ${ROW_MIN_WIDTH}px;
    margin: 0;
    padding: 0;
    list-style: none;
  `,
  head: css`
    display: grid;
    grid-template-columns: ${ROW_COLUMNS};
    min-width: ${ROW_MIN_WIDTH}px;
    position: sticky;
    top: 0;
    z-index: 1;
    border-bottom: 1px solid ${token.colorBorderSecondary};
    background: ${token.Table.headerBg};
    font-weight: ${token.fontWeightStrong};
  `,
  headCell: css`
    min-width: 0;
    padding: ${token.paddingXXS}px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  `
}))

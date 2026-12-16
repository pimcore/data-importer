/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React, { useMemo } from 'react'
import { type ColumnDef } from '@tanstack/react-table'
import { createStyles } from '@pimcore/studio-ui-bundle/app'
import { Grid } from '@pimcore/studio-ui-bundle/components'
import { type InspectedFile } from './file-step-state'

// every column of the file; the grid scrolls sideways once they pass the tab's width
const COLUMN_WIDTH = 160

type Row = Array<string | null>

// only the grid scrolls sideways, not the step around it; each value keeps to one line, the whole on hover. The grid
// makes a cell's child a flex box, where no ellipsis works: the text sits in a span of its own
const useStyles = createStyles(({ token, css }) => ({
  scroller: css`
    max-width: 100%;
    min-width: 0;
    overflow-x: auto;
  `,
  cellBox: css`
    align-items: center;
    min-width: 0;
    padding: 0 ${token.paddingXS}px;
  `,
  cell: css`
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  `
}))

export interface FirstRowsProps {
  inspected: InspectedFile
  isLoading: boolean
}

export const FirstRows = ({ inspected, isLoading }: FirstRowsProps): React.JSX.Element => {
  const { styles } = useStyles()
  const columns = useMemo<Array<ColumnDef<Row>>>(() => inspected.columns.map(({ label }, position) => ({
    id: `column-${position}`,
    header: label,
    accessorFn: (row) => row[position] ?? '',
    cell: ({ getValue }) => (
      <span className={ styles.cellBox }>
        <span
          className={ styles.cell }
          title={ getValue<string>() }
        >
          { getValue<string>() }
        </span>
      </span>
    ),
    size: COLUMN_WIDTH
  })), [inspected.columns, styles])

  return (
    <div className={ styles.scroller }>
      <Grid
        columns={ columns }
        data={ inspected.firstRows }
        isLoading={ isLoading }
        resizable
        size="small"
      />
    </div>
  )
}

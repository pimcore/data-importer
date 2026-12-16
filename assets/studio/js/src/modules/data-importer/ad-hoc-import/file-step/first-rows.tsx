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

// only the grid scrolls sideways, not the step around it
const useStyles = createStyles(({ css }) => ({
  scroller: css`
    max-width: 100%;
    min-width: 0;
    overflow-x: auto;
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
    size: COLUMN_WIDTH
  })), [inspected.columns])

  return (
    <div className={ styles.scroller }>
      <Grid
        columns={ columns }
        data={ inspected.firstRows }
        isLoading={ isLoading }
        size="small"
      />
    </div>
  )
}

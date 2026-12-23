/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React, { useEffect, useMemo, useRef, useState } from 'react'
import { type ColumnDef } from '@tanstack/react-table'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Flex, Grid, Pagination, Skeleton, Switch } from '@pimcore/studio-ui-bundle/components'
import { useBundleDataImporterAdHocImportListCheckRowsQuery } from '../../data-importer-api-slice-enhanced'
import { CheckProblem } from './check-problem'
import { messageOf, statusCodeOf, type CheckSummary, type RequestError } from './check-state'
import {
  cellText,
  errorsText,
  isSkipped,
  PAGE_SIZE,
  rowTone,
  type CheckRow,
  type ErrorMode
} from './preview-state'
import { ROW_ERROR_MARK, ROW_WARNING_MARK, useStyles } from './preview-step.styles'
import { useFormatCount } from '../format-count'
import { useSteadyLoading } from '../mapping-step/use-steady-loading'
import { CellText, RowMessageFrame } from './preview-cells'

// every field in a column of its own; the grid scrolls sideways once they pass the tab's width
const COLUMN_WIDTH = { row: 64, match: 180, action: 150, field: 180, message: 240 }

// while loading the grid shows empty placeholder rows; one id for all of them would leave them behind on the next page
const rowId = (row: Partial<CheckRow>, index: number): string => row.row === undefined ? `loading-${index}` : String(row.row)

export interface PreviewStepProps {
  // the file whose finished check the rows come from
  fileId: string
  // undefined until the server has answered
  summary: CheckSummary | undefined
  errorMode: ErrorMode
}

/**
 * The finished check of the file, a page of its rows at a time.
 */
export const PreviewStep = ({ fileId, summary, errorMode }: PreviewStepProps): React.JSX.Element => {
  const { t } = useTranslation()
  const formatCount = useFormatCount()
  const { styles } = useStyles()
  const [errorsOnly, setErrorsOnly] = useState(false)
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState(PAGE_SIZE)

  // asked anew for every check; only currentData answers the page asked for, data keeps the last one while the next loads
  const { currentData: rows, data: lastRows, error: rowsError, isFetching, refetch } = useBundleDataImporterAdHocImportListCheckRowsQuery(
    { fileId, errorsOnly, page, pageSize },
    { skip: summary === undefined, refetchOnMountOrArgChange: true }
  )

  // the rows of this check stay while its next page loads; those of a check before never show
  const shownCheck = useRef<CheckSummary>()
  useEffect(() => {
    if (!isFetching && rows !== undefined) {
      shownCheck.current = summary
    }
  }, [isFetching, rows, summary])
  const kept = isFetching && shownCheck.current === summary ? lastRows : undefined
  const isSlow = useSteadyLoading(kept !== undefined)

  const columns = useMemo<Array<ColumnDef<CheckRow>>>(() => {
    if (summary === undefined) {
      return []
    }

    const actionText = (row: CheckRow): string => {
      const tone = rowTone(row, errorMode)
      if (row.action === null || tone === 'error') {
        return t('data-importer.ad-hoc-import.preview.action.skipped')
      }
      if (tone === 'warning') {
        return t(`data-importer.ad-hoc-import.preview.action.${row.action}-without`, {
          fields: row.invalid.map(({ label }) => label).join(', '),
          interpolation: { escapeValue: false }
        })
      }

      return t(`data-importer.ad-hoc-import.preview.action.${row.action}`)
    }

    const messageText = (row: CheckRow): string => {
      if (row.error !== null) {
        return row.error
      }

      return row.invalid.map(({ label, value, message }) => isSkipped(row, errorMode)
        ? message
        : t('data-importer.ad-hoc-import.preview.left-unchanged', {
            field: label,
            value,
            interpolation: { escapeValue: false }
          })).join('; ')
    }

    // a row with an error or a warning tells why on every cell of it
    const rowMessage = (row: CheckRow): string => rowTone(row, errorMode) === 'none' ? '' : messageText(row)

    const header = (field: CheckSummary['fields'][number]): string => field.language === null ? field.label : `${field.label} (${field.language})`

    // the grid keeps a row's accessor values until the rows change, so what follows the error mode is worked out in the cell
    const all: Array<ColumnDef<CheckRow>> = [
      {
        id: 'row',
        header: t('data-importer.ad-hoc-import.preview.column.row'),
        accessorFn: (row) => String(row.row),
        cell: ({ getValue, row }) => (
          <CellText
            box={ styles.cellBox }
            className={ `${styles.cell} ${styles.rowNumber}` }
            message={ rowMessage(row.original) }
            value={ getValue<string>() }
          />
        ),
        size: COLUMN_WIDTH.row
      },
      {
        id: 'match',
        header: summary.matchColumn,
        accessorFn: (row) => row.matchValue,
        cell: ({ getValue, row }) => (
          <CellText
            box={ styles.cellBox }
            className={ `${styles.cell} ${styles.matchValue}` }
            message={ rowMessage(row.original) }
            value={ getValue<string>() }
          />
        ),
        size: COLUMN_WIDTH.match
      },
      {
        id: 'action',
        header: t('data-importer.ad-hoc-import.preview.column.action'),
        cell: ({ row }) => (
          <CellText
            box={ styles.cellBox }
            className={ styles.cell }
            message={ rowMessage(row.original) }
            value={ actionText(row.original) }
          />
        ),
        size: COLUMN_WIDTH.action
      },
      {
        // what keeps a row from being saved whole, empty for one that is; beside the action, not past the fields
        id: 'message',
        header: t('data-importer.ad-hoc-import.preview.column.message'),
        cell: ({ row }) => {
          const tone = rowTone(row.original, errorMode)
          const value = rowMessage(row.original)
          const toneClass = {
            none: undefined,
            error: `${styles.error} ${ROW_ERROR_MARK}`,
            warning: `${styles.warning} ${ROW_WARNING_MARK}`
          }[tone]

          return (
            <CellText
              box={ styles.cellBox }
              className={ styles.cell }
              message={ value }
              value={ value }
            >
              <span className={ toneClass }>{ value }</span>
            </CellText>
          )
        },
        size: COLUMN_WIDTH.message
      },
      ...summary.fields.map((field, position): ColumnDef<CheckRow> => ({
        id: `field-${position}`,
        header: header(field),
        accessorFn: (row) => cellText(row, position),
        cell: ({ getValue, row }) => (
          <CellText
            box={ styles.cellBox }
            className={ styles.cell }
            message={ rowMessage(row.original) }
            value={ getValue<string>() }
          />
        ),
        size: COLUMN_WIDTH.field
      }))
    ]

    // new objects named automatically have no column to show
    return all.filter(({ id }) => id !== 'match' || summary.matchColumn !== '')
  }, [summary, errorMode, styles, t])

  if (summary === undefined || (lastRows === undefined && rowsError === undefined)) {
    return <Skeleton active />
  }

  const counts = summary.counts[errorMode]
  const errors = errorsText(summary, errorMode)
  // the pages stay while the next one loads
  const totalItems = (rows ?? lastRows)?.totalItems ?? 0

  return (
    <div className={ styles.step }>
      <div className={ styles.counts }>
        <div className={ styles.count }>
          <span className={ styles.number }>{ formatCount(counts.updated) }</span>
          <span className={ styles.label }>{ t('data-importer.ad-hoc-import.preview.updated') }</span>
        </div>
        <div className={ styles.count }>
          <span className={ styles.number }>{ formatCount(counts.created) }</span>
          <span className={ styles.label }>
            { t('data-importer.ad-hoc-import.preview.created', {
              folder: summary.newObjectsFolder,
              interpolation: { escapeValue: false }
            }) }
          </span>
        </div>
        <div className={ summary.withErrors > 0 ? `${styles.count} ${styles.countWithErrors}` : styles.count }>
          <span className={ styles.number }>{ formatCount(summary.withErrors) }</span>
          <span>{ t(errors.key, errors.values) }</span>
        </div>
      </div>
      <div className={ styles.checked }>
        <span className={ styles.checkedTitle }>
          { summary.rowCount === 1 ? t('data-importer.ad-hoc-import.preview.checked-one') : t('data-importer.ad-hoc-import.preview.checked', { count: summary.rowCount }) }
        </span>
        <Switch
          checked={ errorsOnly }
          labelRight={ t('data-importer.ad-hoc-import.preview.errors-only') }
          onChange={ (checked: boolean) => { setErrorsOnly(checked); setPage(1) } }
          size="small"
        />
      </div>
      { rowsError === undefined
        ? (
          <RowMessageFrame>
            <div
              aria-busy={ isFetching }
              className={ isSlow ? `${styles.table} ${styles.pending}` : styles.table }
            >
              <Grid
                autoWidth
                className={ styles.grid }
                columns={ columns }
                data={ (kept ?? rows)?.items ?? [] }
                isLoading={ isFetching && kept === undefined }
                resizable
                setRowId={ rowId }
                size="small"
              />
            </div>
          </RowMessageFrame>
          )
        : (
          <CheckProblem
            onRetry={ () => { void refetch() } }
            problem={ {
              kind: 'unreachable',
              call: 'status',
              status: statusCodeOf(rowsError as RequestError),
              message: messageOf(rowsError as RequestError)
            } }
          />
          ) }
      <Flex
        align="center"
        className={ styles.pagination }
        justify="flex-end"
      >
        <span className={ styles.total }>{ t('data-importer.ad-hoc-import.preview.total', { total: totalItems }) }</span>
        <Pagination
          current={ page }
          defaultPageSize={ PAGE_SIZE }
          onChange={ (nextPage: number, nextPageSize: number) => {
            setPage(nextPage)
            setPageSize(nextPageSize)
          } }
          showSizeChanger
          total={ totalItems }
        />
      </Flex>
    </div>
  )
}

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React from 'react'
import { createStyles, useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Skeleton } from '@pimcore/studio-ui-bundle/components'
import { fitsField, type MappingField, type MappingRow } from './mapping-state'
import {
  cellText,
  firstValueRow,
  type TransformationAnswer,
  type TransformationSource,
  useTransformationPreview
} from './transformations-editor'

const CONVERSION = 'data-importer.ad-hoc-import.transformations.conversion-short'
const NEEDS_TRANSFORMATION = 'data-importer.ad-hoc-import.mapping.needs-transformation'
const NEEDS_STEP = 'data-importer.ad-hoc-import.mapping.needs-step'

// the step that turns a column's text into what a relation field holds
const STEP_FOR: Record<string, string | undefined> = {
  dataObject: 'loadDataObject',
  dataObjectArray: 'loadDataObject',
  asset: 'loadAsset',
  assetArray: 'loadAsset',
  gallery: 'loadAsset'
}

const useStyles = createStyles(({ token, css }) => ({
  cell: css`
    display: flex;
    flex-direction: column;
    min-width: 0;
  `,
  value: css`
    overflow: hidden;
    font-weight: ${token.fontWeightStrong};
    white-space: nowrap;
    text-overflow: ellipsis;
  `,
  failed: css`
    color: ${token.colorError};
  `,
  conversion: css`
    font-size: ${token.fontSizeSM}px;
    line-height: 16px;
    color: ${token.colorTextTertiary};
  `
}))

export interface StoredValue {
  text: string
  failed: boolean
  // the conversion into the field's type, by its operator; null when the value fits as it is
  conversion: string | null
}

// the column's first value as it goes into the field, from the server's answer to its steps
export const storedValueOf = (t: ReturnType<typeof useTranslation>['t'], answer: TransformationAnswer | null): StoredValue | null => {
  if (answer === null) {
    return null
  }
  const result = answer.results[firstValueRow(answer)]

  return {
    text: cellText(t, result),
    failed: !answer.fits || (result?.failed ?? false),
    conversion: answer.conversion
  }
}

export interface StoredAsProps {
  row: MappingRow
  field: MappingField | undefined
  // what the transformations run on; none, nothing is shown
  source: TransformationSource | null
}

// what the column's first value is stored as in its field, after its transformations and the conversion
export const StoredAs = ({ row, field, source }: StoredAsProps): React.JSX.Element | null => {
  const { t } = useTranslation()
  const { styles } = useStyles()
  // a classification store key has no type the server knows here, and the match column goes into no field
  const runs = field !== undefined && !row.isMatch && row.choice?.key === undefined
  const { answer, isLoading } = useTransformationPreview({ row, field: runs ? field : undefined, source, steps: row.transformations })
  if (runs && isLoading) {
    return (
      <Skeleton
        active
        paragraph={ false }
        title={ { width: '80%', style: { margin: 0 } } }
      />
    )
  }
  const stored = storedValueOf(t, answer)
  if (!runs) {
    return null
  }
  // the server's answer counts; without one, whether the field takes the column as it is
  const fits = answer?.fits ?? fitsField(row, [field])
  const result = answer === null ? undefined : answer.results[firstValueRow(answer)]
  const step = fits ? undefined : STEP_FOR[field.transformationResultType]
  const conversion = stored?.conversion ?? null
  // nothing of the value reaches the field: say why instead of showing an empty value
  const reachesNothing = !fits && (stored === null || (result !== undefined && !result.failed && result.items.length === 0))

  if (stored === null && fits) {
    return null
  }

  return (
    <span className={ styles.cell }>
      { stored === null || reachesNothing || stored.failed
        ? (
          // red: the value does not go into its field as it is
          <span
            className={ `${styles.value} ${styles.failed}` }
            title={ t(NEEDS_TRANSFORMATION) }
          >
            { stored === null || reachesNothing ? t(NEEDS_TRANSFORMATION) : stored.text }
          </span>
          )
        : <span className={ styles.value }>{ stored.text }</span> }
      { step !== undefined && (
        <span className={ styles.conversion }>
          { t(NEEDS_STEP, { step: t(`data-importer.ad-hoc-import.transformations.type.${step}`), interpolation: { escapeValue: false } }) }
        </span>
      ) }
      { step === undefined && conversion !== null && (
        <span className={ styles.conversion }>{ t(`${CONVERSION}.${conversion}`) }</span>
      ) }
    </span>
  )
}

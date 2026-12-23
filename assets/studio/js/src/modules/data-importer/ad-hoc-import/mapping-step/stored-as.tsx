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
import { fitsField, type MappingField, type MappingRow } from './mapping-state'
import {
  firstValueRow,
  type TransformationAnswer,
  type TransformationPreview
} from './transformations-editor'
import { cellText } from './cell-text'
import { useSteadyLoading } from './use-steady-loading'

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
    transition: color ${token.motionDurationMid};
  `,
  // not checked yet: the column's own value, or the one before the change
  pending: css`
    color: ${token.colorTextQuaternary};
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
    failed: !answer.fits || (result?.failed ?? false) || (result?.notFound ?? false),
    conversion: answer.conversion
  }
}

interface ShownValue {
  text: string
  title?: string
  // red: the value does not go into its field as it is
  failed: boolean
}

const shownValue = (t: ReturnType<typeof useTranslation>['t'], stored: StoredValue | null, reachesNothing: boolean, fits: boolean): ShownValue => {
  if (stored === null || reachesNothing) {
    return { text: t(NEEDS_TRANSFORMATION), title: t(NEEDS_TRANSFORMATION), failed: true }
  }
  if (!stored.failed) {
    return { text: stored.text, failed: false }
  }

  // a value that fits but is not found or cannot be converted needs no other transformation
  return { text: stored.text, title: fits ? stored.text : t(NEEDS_TRANSFORMATION), failed: true }
}

const toneOf = (isSlow: boolean, failed: boolean, styles: { pending: string, failed: string }): string | undefined => {
  if (isSlow) {
    return styles.pending
  }

  return failed ? styles.failed : undefined
}

export interface StoredAsProps {
  row: MappingRow
  field: MappingField | undefined
  // the server's answer for the column, asked for with every other column's
  preview: TransformationPreview
}

// what the column's first value is stored as in its field, after its transformations and the conversion
export const StoredAs = ({ row, field, preview: { answer, isLoading } }: StoredAsProps): React.JSX.Element | null => {
  const { t } = useTranslation()
  const { styles } = useStyles()
  // the value before a change stays plain for a moment: a quick answer only blinks otherwise
  const isSlow = useSteadyLoading(isLoading && answer !== null)
  // the match column names the objects it finds or creates: no field, but plain to see what it becomes
  if (row.isMatch && row.matchesKey === true && row.sample !== undefined) {
    return (
      <span className={ styles.cell }>
        <span className={ styles.value }>{ row.sample }</span>
        <span className={ styles.conversion }>{ t('data-importer.ad-hoc-import.mapping.stored-as-key') }</span>
      </span>
    )
  }
  // a classification store key has no type the server knows here, and the match column goes into no field
  const runs = field !== undefined && !row.isMatch && row.choice?.key === undefined
  // nearly every value is stored as it is in the file, so that one stands in for it until the server answers
  if (runs && isLoading && answer === null) {
    return (
      <span
        aria-busy
        className={ styles.cell }
      >
        <span className={ `${styles.value} ${styles.pending}` }>{ row.sample }</span>
      </span>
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
  const value = shownValue(t, stored, reachesNothing, fits)

  const tone = toneOf(isSlow, value.failed, styles)

  return (
    <span
      aria-busy={ isLoading }
      className={ styles.cell }
    >
      <span
        className={ tone === undefined ? styles.value : `${styles.value} ${tone}` }
        title={ value.title }
      >
        { value.text }
      </span>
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

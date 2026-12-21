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
import { Alert, Button, Card, Flex, Skeleton, Text } from '@pimcore/studio-ui-bundle/components'
import { type MappingField, type TransformationStep } from './mapping-state'
import { DEFAULT_SETTINGS, stepErrorKey, TransformationSettings } from './transformation-settings'
import { cellText } from './cell-text'
import { firstValueRow, hasSameOperators, isCurrent, isPending, type TransformationPreview } from './transformation-preview'
import { useSteadyLoading } from './use-steady-loading'

// the column's preview, as the other parts of the mapping step take it from here
export * from './transformation-preview'

const PREFIX = 'data-importer.ad-hoc-import.transformations'
// about as many as most fields are offered
const LOADING_OFFERS = 4

const useStyles = createStyles(({ token, css }) => ({
  step: css`
    &, &.ant-card {
      border-color: ${token.colorPrimaryBorder};
    }
  `,
  grow: css`
    flex-grow: 1;
  `,
  offered: css`
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;

    .ant-btn {
      justify-content: flex-start;
    }
  `,
  // until the server names the transformations, button-high placeholders hold their place
  offeredLoading: css`
    .ant-skeleton-title {
      height: ${token.controlHeight}px;
      margin: 0;
    }
  `,
  // a value still shown while the one for the changed steps is under way
  pending: css`
    opacity: 0.45;
    transition: opacity ${token.motionDurationMid};
  `,
  // a line-high placeholder where a step's value comes
  valueLoading: css`
    &.ant-skeleton {
      display: block;
      flex: 0 0 96px;
    }

    // antd names this cell content or section, by version: either fills the placeholder
    .ant-skeleton-section, .ant-skeleton-content {
      display: block;
      width: 100%;
    }

    .ant-skeleton-title {
      height: ${Math.round(token.fontSize * token.lineHeight)}px;
      margin: 0;
    }
  `
}))

export interface TransformationsEditorProps {
  // the class imported into, whose field the load steps find objects for
  classId: string
  field: MappingField
  steps: TransformationStep[]
  preview: TransformationPreview
  onChange: (steps: TransformationStep[]) => void
}

export const TransformationsEditor = ({ classId, field, steps, preview, onChange }: TransformationsEditorProps): React.JSX.Element => {
  const { t } = useTranslation()
  const { styles } = useStyles()
  const label = (type: string): string => t(`${PREFIX}.type.${type}`)

  const add = (type: string): void => {
    onChange([...steps, { type, settings: { ...DEFAULT_SETTINGS[type] } }])
  }

  const change = (position: number, settings: Record<string, string>): void => {
    onChange(steps.map((step, index) => index === position ? { ...step, settings } : step))
  }

  const remove = (position: number): void => {
    onChange(steps.filter((_, index) => index !== position))
  }

  const { answer, isLoading } = preview
  const offered = answer?.offered ?? []
  const offeredLoading = answer === null && isLoading
  // the values of the answer for these steps; while another is under way, those of the last are shown dimmed
  const current = isCurrent(preview, steps)
  // an answer for other operators tells nothing about these: not their values, errors or what may come next
  const sameOperators = hasSameOperators(preview, steps)
  const pending = isPending(preview, steps)
  const dimmed = useSteadyLoading(!current) ? styles.pending : undefined
  // while the answer for changed steps is under way, what the last one said stays in its place: the panel keeps its height
  const lastSaid = sameOperators || pending

  return (
    <Flex
      gap="small"
      vertical
    >
      <Text type="secondary">{ t(`${PREFIX}.intro`) }</Text>

      <Flex
        aria-label={ t('data-importer.ad-hoc-import.mapping.transformations') }
        gap="small"
        role="list"
        vertical
      >
        { steps.map((step, position) => {
          // the same step at its place keeps what the last answer said of it until the new one comes
          const sameStep = sameOperators || (pending && preview.answeredSteps?.[position]?.type === step.type)
          const error = sameStep ? answer?.steps[position]?.error : undefined
          const value = sameOperators ? answer?.steps[position]?.values[firstValueRow(answer)] : undefined

          return (
            <Card
              className={ styles.step }
              contentPadding={ { x: 'small', y: 'small' } }
              key={ `${position}-${step.type}` }
              role="listitem"
            >
              <Flex
                gap="small"
                vertical
              >
                <Flex
                  align="center"
                  gap="small"
                >
                  <Text
                    className={ styles.grow }
                    strong
                  >
                    { `${position + 1}. ${label(step.type)}` }
                  </Text>
                  { value !== undefined && (
                    <Text
                      className={ dimmed }
                      type="secondary"
                    >
                      { `→ ${cellText(t, value)}` }
                    </Text>
                  ) }
                  { value === undefined && pending && (
                    <Skeleton
                      active
                      className={ styles.valueLoading }
                      paragraph={ false }
                      title={ { width: '100%' } }
                    />
                  ) }
                  <Button
                    aria-label={ t(`${PREFIX}.remove`, { step: label(step.type) }) }
                    danger
                    onClick={ () => { remove(position) } }
                    type="link"
                  >
                    { t(`${PREFIX}.remove-short`) }
                  </Button>
                </Flex>
                <TransformationSettings
                  id={ `transformation-${position}` }
                  onChange={ (settings) => { change(position, settings) } }
                  step={ step }
                  target={ { classId, field: field.key } }
                />
                { error !== null && error !== undefined && (
                  <Alert
                    className={ dimmed }
                    message={ t(stepErrorKey(step)) }
                    showIcon
                    type="error"
                  />
                ) }
              </Flex>
            </Card>
          )
        }) }
      </Flex>

      { /* after a step whose values nothing can take, such as a loaded object, no heading stands over an empty list */ }
      { (offeredLoading || offered.length > 0) && (
        <>
          <Text strong>{ t(`${PREFIX}.add`) }</Text>
          <div className={ styles.offered }>
            { offeredLoading && Array.from({ length: LOADING_OFFERS }, (_, index) => (
              <Skeleton
                active
                className={ styles.offeredLoading }
                key={ index }
                paragraph={ false }
                title={ { width: '100%' } }
              />
            )) }
            { offered.map((type) => (
              <Button
                disabled={ !sameOperators }
                key={ type }
                onClick={ () => { add(type) } }
              >
                { `+ ${label(type)}` }
              </Button>
            )) }
          </div>
        </>
      ) }

      { answer !== null && lastSaid && !answer.fits && (
        <Alert
          className={ dimmed }
          message={ t(`${PREFIX}.does-not-fit`, { field: field.title, interpolation: { escapeValue: false } }) }
          showIcon
          type="warning"
        />
      ) }
      { lastSaid && answer?.conversion !== null && answer?.conversion !== undefined && (
        <Text
          className={ dimmed }
          type="secondary"
        >{ t(`${PREFIX}.conversion.${answer.conversion}`) }</Text>
      ) }
    </Flex>
  )
}

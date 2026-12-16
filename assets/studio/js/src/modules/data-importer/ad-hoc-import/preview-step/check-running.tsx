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
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Button, Card, Progress } from '@pimcore/studio-ui-bundle/components'
import { useStyles } from '../import-step/import-step.styles'
import { StepLine } from '../import-step/step-line'
import { checkPercent, type CheckPhase } from './check-state'

const CARD_PADDING = { x: 'extra-large', y: 'large' } as const

export interface CheckRunningProps {
  phase: CheckPhase
  onCancel: () => void
}

/**
 * The file is checked in the background; drawn as a running import is, since the check has no design of its own.
 */
export const CheckRunning = ({ phase, onCancel }: CheckRunningProps): React.JSX.Element => {
  const { t, i18n } = useTranslation()
  const { styles } = useStyles()
  const percent = checkPercent(phase)
  const total = phase.kind === 'running' ? phase.totalRows : null
  const counted = total !== null
  const progress = counted
    ? t('data-importer.ad-hoc-import.preview.check.progress', {
        done: (phase.kind === 'running' ? phase.processedRows : 0).toLocaleString(i18n.language),
        total: total.toLocaleString(i18n.language)
      })
    : t('data-importer.ad-hoc-import.preview.check.reading')

  return (
    <Card
      className={ styles.card }
      contentPadding={ CARD_PADDING }
    >
      <div className={ styles.header }>
        <span className={ styles.title }>{ t('data-importer.ad-hoc-import.preview.check.running') }</span>
        <span className={ styles.muted }>{ progress }</span>
      </div>
      <Progress
        aria-label={ t('data-importer.ad-hoc-import.preview.check.running') }
        percent={ percent ?? 0 }
        showInfo={ false }
        // moving while the rows are not counted yet, and never green before the check is done
        status={ percent === null ? 'active' : 'normal' }
        strokeColor={ styles.barColor }
      />
      <StepLine
        detail={ counted ? progress : undefined }
        label={ t(counted ? 'data-importer.ad-hoc-import.preview.check.rows' : 'data-importer.ad-hoc-import.preview.check.reading') }
        state="active"
      />
      <div className={ styles.hint }>{ t('data-importer.ad-hoc-import.preview.check.nothing-written') }</div>
      <div className={ styles.hint }>
        <Button
          disabled={ phase.kind !== 'running' || phase.jobRunId === null }
          onClick={ onCancel }
        >
          { t('data-importer.ad-hoc-import.preview.check.cancel') }
        </Button>
      </div>
    </Card>
  )
}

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
import { Alert, Button } from '@pimcore/studio-ui-bundle/components'
import { type CheckCall } from './check-state'

export type CheckProblemKind =
  | { kind: 'failed', error: string | null }
  | { kind: 'cancelled' }
  | { kind: 'unreachable', call: CheckCall, status: number | null, message: string | null }
  // the run refused to start, as when the settings changed since the check
  | { kind: 'refused', message: string | null }

export interface CheckProblemProps {
  problem: CheckProblemKind
  onRetry: () => void
}

/**
 * What went wrong with the check, in words, with the one action that helps.
 */
export const CheckProblem = ({ problem, onRetry }: CheckProblemProps): React.JSX.Element => {
  const { t } = useTranslation()

  let message: string
  let description: string | undefined
  let type: 'error' | 'warning' | 'info' = 'error'
  let action = t('data-importer.ad-hoc-import.preview.check.again')

  switch (problem.kind) {
    case 'failed':
      message = t('data-importer.ad-hoc-import.preview.failed')
      description = problem.error ?? undefined
      break
    case 'cancelled':
      message = t('data-importer.ad-hoc-import.preview.check.cancelled')
      type = 'info'
      break
    case 'refused':
      message = t('data-importer.ad-hoc-import.preview.check.refused')
      description = problem.message ?? undefined
      type = 'warning'
      break
    default:
      message = problem.status === null
        ? t('data-importer.ad-hoc-import.preview.check.unreachable')
        : t('data-importer.ad-hoc-import.preview.check.unreachable-status', { status: problem.status })
      description = problem.message ?? undefined
      if (problem.call === 'status') {
        action = t('data-importer.ad-hoc-import.preview.check.retry')
      }
  }

  return (
    <Alert
      action={ (
        <Button
          onClick={ onRetry }
          size="small"
        >
          { action }
        </Button>
      ) }
      description={ description }
      message={ message }
      showIcon
      type={ type }
    />
  )
}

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
import { Alert, Button, Flex } from '@pimcore/studio-ui-bundle/components'
import { isRefusal, type CheckCall } from './check-state'

export type CheckProblemKind =
  | { kind: 'failed', error: string | null }
  | { kind: 'cancelled' }
  | { kind: 'unreachable', call: CheckCall, status: number | null, message: string | null }
  // the run refused to start, as when the settings changed since the check
  | { kind: 'refused', message: string | null }

export interface CheckProblemProps {
  problem: CheckProblemKind
  onRetry: () => void
  // the settings were refused: they need changing, not a retry
  onBack?: () => void
  // the file is gone: only a new upload helps
  onStartOver?: () => void
}

/**
 * What went wrong with the check, in words, with the action that helps.
 */
export const CheckProblem = ({ problem, onRetry, onBack, onStartOver }: CheckProblemProps): React.JSX.Element => {
  const { t } = useTranslation()

  let message: string
  let description: string | undefined
  let type: 'error' | 'warning' | 'info' = 'error'
  let action = t('data-importer.ad-hoc-import.preview.check.again')
  let onAction = onRetry
  let retryToo = false

  switch (problem.kind) {
    case 'failed':
      message = t('data-importer.ad-hoc-import.preview.failed')
      description = problem.error ?? undefined
      // most often the mapping is what failed, and the same mapping fails again: the way to correct it comes first
      retryToo = onBack !== undefined
      if (onBack !== undefined) {
        action = t('data-importer.ad-hoc-import.preview.check.back-to-mapping')
        onAction = onBack
      }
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
    case 'unreachable':
      if (problem.call === 'start' && problem.status === 404 && onStartOver !== undefined) {
        message = t('data-importer.ad-hoc-import.preview.check.file-gone')
        action = t('data-importer.ad-hoc-import.preview.check.start-over')
        onAction = onStartOver
        break
      }
      if (problem.call === 'start' && isRefusal(problem.status) && onBack !== undefined) {
        message = t('data-importer.ad-hoc-import.preview.check.not-accepted')
        description = problem.message ?? undefined
        action = t('data-importer.ad-hoc-import.preview.check.back-to-mapping')
        onAction = onBack
        break
      }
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
        <Flex gap="small">
          <Button
            onClick={ onAction }
            size="small"
          >
            { action }
          </Button>
          { retryToo && (
            <Button
              onClick={ onRetry }
              size="small"
              type="text"
            >
              { t('data-importer.ad-hoc-import.preview.check.again') }
            </Button>
          ) }
        </Flex>
      ) }
      description={ description }
      message={ message }
      showIcon
      type={ type }
    />
  )
}

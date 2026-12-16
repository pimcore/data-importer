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
import { Button, Flex, ModalFooter, Select, Tooltip } from '@pimcore/studio-ui-bundle/components'
import { DIALOG_PADDING } from './dialog-layout'
import { failedRowsUrl, importedCount, isDeciding, isDone, type ImportRun } from './import-step/import-state'
import { type ErrorMode } from './preview-step/preview-state'

const useStyles = createStyles(({ token, css }) => ({
  // ModalFooter's divider is purple and stops at the content padding; the tab's footer line is grey and runs across
  footer: css`
    margin: 0 -${DIALOG_PADDING}px;
    padding: ${token.paddingSM}px ${DIALOG_PADDING}px 0;
    border-top: ${token.lineWidth}px solid ${token.colorBorderContainer};

    /* a narrow tab puts the buttons below what the footer says instead of past its edge */
    & > * {
      flex-wrap: wrap;
      row-gap: ${token.marginXS}px;
    }
  `,
  // buttons after a text: wrapped below it, they stay at the right
  actions: css`
    margin-left: auto;
  `,
  errorModeLabel: css`
    color: ${token.colorTextSecondary};
  `,
  // the dark warning text reaches the contrast a sentence needs
  undecided: css`
    color: ${token.Colors.Brand.Warning.colorWarningText};
  `,
  decided: css`
    color: ${token.colorSuccess};
  `,
  // a link-coloured text button with a button's own inline padding (15px), where ModalFooter strips its links to
  // none; tripled to win over ModalFooter's '.footer .ant-btn-link'
  textButton: css`
    &&& {
      padding: 0 calc(${token.paddingContentHorizontal}px - ${token.lineWidth}px);
    }
  `
}))

type DialogFooterProps = Omit<React.ComponentProps<typeof ModalFooter>, 'divider'>

const DialogFooter = (props: DialogFooterProps): React.JSX.Element => {
  const { styles } = useStyles()

  // a wrapper: a className passed to ModalFooter would replace its own
  return (
    <div className={ styles.footer }>
      <ModalFooter { ...props } />
    </div>
  )
}

const ERROR_MODE_WIDTH = 260
const ERROR_MODE_ID = 'ad-hoc-import-error-mode'
const ERROR_MODES: ErrorMode[] = ['skip', 'values']

interface PreviewFooterProps {
  errorMode: ErrorMode
  importCount: number
  onBack: () => void
  onErrorModeChange: (mode: ErrorMode) => void
  onImport: () => void
}

export const PreviewFooter = ({ errorMode, importCount, onBack, onErrorModeChange, onImport }: PreviewFooterProps): React.JSX.Element => {
  const { t } = useTranslation()
  const { styles } = useStyles()

  return (
    <DialogFooter
      justify="space-between"
    >
      <Flex
        align="center"
        gap="small"
      >
        <label
          className={ styles.errorModeLabel }
          htmlFor={ ERROR_MODE_ID }
        >{ t('data-importer.ad-hoc-import.preview.rows-with-errors') }</label>
        <Select
          id={ ERROR_MODE_ID }
          onChange={ (value: ErrorMode) => { onErrorModeChange(value) } }
          options={ ERROR_MODES.map((mode) => ({
            value: mode,
            label: t(`data-importer.ad-hoc-import.preview.error-mode.${mode}`)
          })) }
          // the footer aligns its text right, which the select would take over
          style={ { textAlign: 'left' } }
          value={ errorMode }
          width={ ERROR_MODE_WIDTH }
        />
      </Flex>
      <Flex
        className={ styles.actions }
        gap="small"
      >
        <Button onClick={ onBack }>{ t('data-importer.ad-hoc-import.back') }</Button>
        <Button
          disabled={ importCount === 0 }
          onClick={ onImport }
          type="primary"
        >
          { t(importCount === 1 ? 'data-importer.ad-hoc-import.preview.import-one' : 'data-importer.ad-hoc-import.preview.import', { count: importCount }) }
        </Button>
      </Flex>
    </DialogFooter>
  )
}

interface DecisionFooterProps {
  isDeciding: boolean
  // without the mapping in the dialog, there is none to go back to
  onBackToMapping?: () => void
  onDiscard: () => void
  onMerge: () => void
  run: ImportRun
  runFileId: string
}

const DecisionFooter = ({ isDeciding, onBackToMapping, onDiscard, onMerge, run, runFileId }: DecisionFooterProps): React.JSX.Element => {
  const { t } = useTranslation()
  const { styles } = useStyles()

  return (
    <DialogFooter
      justify="space-between"
    >
      <Flex gap="extra-small">
        <Button href={ failedRowsUrl(runFileId) }>
          { t('data-importer.ad-hoc-import.result.download-failed', { count: run.failed }) }
        </Button>
        <Button
          className={ styles.textButton }
          disabled={ isDeciding }
          onClick={ onDiscard }
          type="link"
        >
          { t('data-importer.ad-hoc-import.decision.discard') }
        </Button>
      </Flex>
      <Flex gap="extra-small">
        { onBackToMapping !== undefined && (
          <Button
            disabled={ isDeciding }
            onClick={ onBackToMapping }
          >
            { t('data-importer.ad-hoc-import.decision.back-to-mapping') }
          </Button>
        ) }
        <Button
          disabled={ isDeciding || importedCount(run) === 0 }
          onClick={ onMerge }
          type="primary"
        >
          { t('data-importer.ad-hoc-import.decision.merge', { count: importedCount(run), failed: run.failed }) }
        </Button>
      </Flex>
    </DialogFooter>
  )
}

interface ImportFooterProps {
  onClose: () => void
  run: ImportRun | undefined
  runFileId: string | null
  decision?: Omit<DecisionFooterProps, 'run' | 'runFileId'>
}

export const ImportFooter = ({ onClose, run, runFileId, decision }: ImportFooterProps): React.JSX.Element => {
  const { t } = useTranslation()

  if (run !== undefined && isDeciding(run) && runFileId !== null && decision !== undefined) {
    return (
      <DecisionFooter
        { ...decision }
        run={ run }
        runFileId={ runFileId }
      />
    )
  }

  return (
    <DialogFooter
      justify={ isDone(run) && run.failed > 0 ? 'space-between' : 'flex-end' }
    >
      { isDone(run) && run.failed > 0 && runFileId !== null && (
        <Button href={ failedRowsUrl(runFileId) }>
          { t('data-importer.ad-hoc-import.result.download-failed', { count: run.failed }) }
        </Button>
      ) }
      <Button
        onClick={ onClose }
        type={ isDone(run) ? 'primary' : undefined }
      >
        { t(isDone(run) ? 'data-importer.ad-hoc-import.result.close' : 'data-importer.ad-hoc-import.run.close-keep-running') }
      </Button>
    </DialogFooter>
  )
}

interface StepFooterProps {
  canGoOn: boolean
  // why the next step is not open yet, shown on the button
  blocked?: string
  isFirstStep: boolean
  // how many columns the mapping still leaves open
  undecided?: number
  // how many chosen columns cannot go into their field
  unfit?: number
  onBack: () => void
  onClose: () => void
  onNext: () => void
}

export const StepFooter = ({ canGoOn, blocked, isFirstStep, undecided, unfit = 0, onBack, onClose, onNext }: StepFooterProps): React.JSX.Element => {
  const { t } = useTranslation()
  const { styles } = useStyles()

  const buttons = (reason?: string): React.JSX.Element => (
    <>
      { isFirstStep
        ? <Button onClick={ onClose }>{ t('data-importer.ad-hoc-import.cancel') }</Button>
        : <Button onClick={ onBack }>{ t('data-importer.ad-hoc-import.back') }</Button> }
      <Tooltip title={ canGoOn ? undefined : reason }>
        { /* a disabled button gets no pointer events: the tooltip hangs on its wrapper */ }
        <span>
          <Button
            disabled={ !canGoOn }
            onClick={ onNext }
            type="primary"
          >
            { t(isFirstStep ? 'data-importer.ad-hoc-import.next' : 'data-importer.ad-hoc-import.next-preview') }
          </Button>
        </span>
      </Tooltip>
    </>
  )

  if (undecided === undefined) {
    return <DialogFooter>{ buttons(blocked) }</DialogFooter>
  }

  let undecidedText = t('data-importer.ad-hoc-import.mapping.all-decided')
  if (undecided > 0 && unfit > 0) {
    // both hold the import up: naming one alone hides the other
    undecidedText = t('data-importer.ad-hoc-import.mapping.undecided-and-unfit', { count: undecided + unfit, open: undecided, unfit })
  } else if (undecided === 1) {
    undecidedText = t('data-importer.ad-hoc-import.mapping.undecided-one')
  } else if (undecided > 1) {
    undecidedText = t('data-importer.ad-hoc-import.mapping.undecided', { count: undecided })
  } else if (unfit === 1) {
    undecidedText = t('data-importer.ad-hoc-import.mapping.unfit-one')
  } else if (unfit > 1) {
    undecidedText = t('data-importer.ad-hoc-import.mapping.unfit', { count: unfit })
  }

  return (
    <DialogFooter
      justify="space-between"
    >
      <span className={ undecided === 0 && unfit === 0 ? styles.decided : styles.undecided }>
        { undecidedText }
      </span>
      <Flex
        className={ styles.actions }
        gap="small"
      >{ buttons(blocked ?? (undecided > 0 || unfit > 0 ? undecidedText : undefined)) }</Flex>
    </DialogFooter>
  )
}

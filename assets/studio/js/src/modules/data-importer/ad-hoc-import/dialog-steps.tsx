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
import { Steps } from '@pimcore/studio-ui-bundle/components'
import { BOLD, DIALOG_PADDING } from './dialog-layout'

const STEPS_WIDTH = 720

export const STEPS = ['file', 'mapping', 'preview', 'import']

const useStyles = createStyles(({ token, css }) => ({
  // the steps sit in the middle of their band: as much room above them as below, down to the line
  band: css`
    margin: 0 -${DIALOG_PADDING}px ${token.marginSM}px;
    padding: ${token.padding}px ${DIALOG_PADDING}px;
    border-bottom: ${token.lineWidth}px solid ${token.colorBorderContainer};
  `,
  // the small steps keep their 24px circles; the board draws their numbers at the body size (12px; antd's small font
  // size is 10px) and the titles at the large one, which antd's small-size rules would otherwise win over
  steps: css`
    max-width: ${STEPS_WIDTH}px;

    .ant-steps.ant-steps-small .ant-steps-item-icon {
      font-size: ${token.fontSize}px;
      line-height: 1;
    }

    .ant-steps.ant-steps-small .ant-steps-item-icon .ant-steps-icon {
      font-size: inherit;
      line-height: inherit;
    }

    .ant-steps.ant-steps-small .ant-steps-item-title {
      font-size: ${token.fontSizeLG}px;
    }

    /* a narrow tab names only the step it is at */
    @container ad-hoc-import-tab (max-width: ${STEPS_WIDTH}px) {
      .ant-steps.ant-steps-small .ant-steps-item:not(.ant-steps-item-process) .ant-steps-item-title {
        display: none;
      }
    }

    .ant-steps.ant-steps-small .ant-steps-item-process .ant-steps-item-title {
      font-weight: ${BOLD};
    }

    /* a finished step is a light circle with the check in the primary colour, as on the board;
       Studio's Steps sets the check white with !important for its filled circle */
    .ant-steps.ant-steps-small .ant-steps-item-finish .ant-steps-item-icon {
      background-color: ${token.colorPrimaryBg};
      border-color: ${token.colorPrimaryBg};
    }

    .ant-steps.ant-steps-small .ant-steps-item-finish .ant-steps-item-icon .ant-steps-icon {
      color: ${token.colorPrimary} !important;
    }
  `
}))

export interface DialogStepsProps {
  // past the last step once the import has ended
  current: number
  // a step done before can be opened again to correct it; none once the import has started
  onOpen?: (step: number) => void
}

// the steps head the tab, set off from the step below by a line across it
export const DialogSteps = ({ current, onOpen }: DialogStepsProps): React.JSX.Element => {
  const { t } = useTranslation()
  const { styles } = useStyles()

  return (
    <div className={ styles.band }>
      <div className={ styles.steps }>
        <Steps
          current={ current }
          items={ STEPS.map((name, index) => ({
            title: t(`data-importer.ad-hoc-import.step.${name}`),
            disabled: onOpen === undefined || index >= current
          })) }
          onChange={ onOpen === undefined ? undefined : (step) => { if (step < current) onOpen(step) } }
          size="small"
        />
      </div>
    </div>
  )
}

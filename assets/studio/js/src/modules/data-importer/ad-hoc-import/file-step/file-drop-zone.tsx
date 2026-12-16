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
import { FileDropZone as StudioFileDropZone } from '@pimcore/studio-ui-bundle/components'

const useStyles = createStyles(({ css }) => ({
  zone: css`
    max-width: 560px;
  `
}))

export interface FileDropZoneProps {
  onFile: (file: File) => void
}

/**
 * Studio's drop zone, handing the file over instead of uploading it. It sets no `accept`: antd drops a file of another
 * type without a word, and such a file has to be refused with its reason.
 */
export const FileDropZone = ({ onFile }: FileDropZoneProps): React.JSX.Element => {
  const { t } = useTranslation()
  const { styles } = useStyles()

  return (
    <div className={ styles.zone }>
      <StudioFileDropZone
        dragDropLabel={ t('data-importer.ad-hoc-import.file.drop') }
        uploadProps={ {
          beforeUpload: (file) => {
            onFile(file)

            return false
          },
          multiple: false,
          name: 'file',
          showUploadList: false
        } }
      />
    </div>
  )
}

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
import { useStyles } from './mapping-row.styles'

const DOES_NOT_FIT = 'data-importer.ad-hoc-import.mapping.does-not-fit'

// mapped, open, or chosen into a field its values cannot go into, which the check would refuse the file for
export const StatusDot = ({ isMapped, fits }: { isMapped: boolean, fits: boolean }): React.JSX.Element => {
  const { t } = useTranslation()
  const { styles } = useStyles()

  if (fits) {
    return <span className={ `${styles.dot} ${isMapped ? styles.dotMapped : styles.dotOpen}` } />
  }

  return (
    <span
      aria-label={ t(DOES_NOT_FIT) }
      className={ `${styles.dot} ${styles.dotUnfit}` }
      role="img"
      title={ t(DOES_NOT_FIT) }
    />
  )
}

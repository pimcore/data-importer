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
import { TabTitleContainer, type TabTitleOuterContainerProps } from '@pimcore/studio-ui-bundle/modules/widget-manager'
import { useImportTabState } from './import-tab'

// an import in progress counts as modified: Studio asks before the tab closes, as for an editor with unsaved changes
export const ImportTabTitle = ({ node }: TabTitleOuterContainerProps): React.JSX.Element => {
  const { inProgress, title } = useImportTabState(node.getId())

  return (
    <TabTitleContainer
      modified={ inProgress }
      node={ node }
      title={ title }
    />
  )
}

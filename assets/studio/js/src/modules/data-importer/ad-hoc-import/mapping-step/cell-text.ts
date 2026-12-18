/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { type useTranslation } from '@pimcore/studio-ui-bundle/app'
import { type BundleDataImporterAdHocImportTransformationCell } from '../../data-importer-api-slice.gen'

const PREFIX = 'data-importer.ad-hoc-import.transformations'

type Translate = ReturnType<typeof useTranslation>['t']

// a cell's value as a person reads it
export const cellText = (t: Translate, cell: BundleDataImporterAdHocImportTransformationCell | undefined): string => {
  if (cell === undefined) {
    return ''
  }
  if (cell.failed) {
    return t(`${PREFIX}.failed`)
  }

  // a load that finds nothing, or not all a list names, is told apart from an empty value
  if (cell.notFound) {
    const notAllFound = t(`${PREFIX}.not-all-found`)

    return cell.items.length === 0 ? t(`${PREFIX}.not-found`) : `${cell.items.join(', ')} ${notAllFound}`
  }

  return cell.items.length === 0 ? t(`${PREFIX}.empty`) : cell.items.join(', ')
}

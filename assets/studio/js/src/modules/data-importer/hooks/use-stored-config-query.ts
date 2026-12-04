/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { useBundleDataImporterConfigGetQuery } from '../data-importer-api-slice-enhanced'
import { usePreviewScope } from '../components/preview-scope'

/** a review reads the stored configuration without its loader credentials */
export const reviewedConfigArg = (name: string): { name: string, maskCredentials: true } => ({ name, maskCredentials: true })

/** The stored configuration as the editor around it may see it. */
export const useStoredConfigQuery = (name: string): ReturnType<typeof useBundleDataImporterConfigGetQuery> => {
  const isReview = usePreviewScope() !== undefined

  return useBundleDataImporterConfigGetQuery(isReview ? reviewedConfigArg(name) : { name })
}

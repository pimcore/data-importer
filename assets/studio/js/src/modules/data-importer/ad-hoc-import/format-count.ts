/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { useTranslation } from '@pimcore/studio-ui-bundle/app'

// a count as the user's language writes it: 19,958 in English, 19.958 in German
export const useFormatCount = (): ((value: number) => string) => {
  const { i18n } = useTranslation()

  return (value: number): string => value.toLocaleString(i18n.language)
}

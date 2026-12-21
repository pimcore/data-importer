/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { useEffect, useState } from 'react'

// a loading state for a quick answer only blinks: it shows after a pause, and goes with the answer
const SHOWN_AFTER_MS = 200

export const useSteadyLoading = (loading: boolean): boolean => {
  const [waited, setWaited] = useState(false)

  useEffect(() => {
    if (!loading) {
      setWaited(false)
      return
    }
    const timer = setTimeout(() => { setWaited(true) }, SHOWN_AFTER_MS)

    return () => { clearTimeout(timer) }
  }, [loading])

  return loading && waited
}

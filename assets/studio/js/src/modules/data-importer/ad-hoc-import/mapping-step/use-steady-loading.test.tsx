/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { act, renderHook } from '@testing-library/react'
import { useSteadyLoading } from './use-steady-loading'

describe('a loading state', () => {
  beforeEach(() => { jest.useFakeTimers() })
  afterEach(() => { jest.useRealTimers() })

  it('shows only once an answer takes a moment, and goes with it', () => {
    const { result, rerender } = renderHook(({ loading }) => useSteadyLoading(loading), { initialProps: { loading: true } })
    expect(result.current).toBe(false)

    act(() => { jest.advanceTimersByTime(200) })
    expect(result.current).toBe(true)

    rerender({ loading: false })
    expect(result.current).toBe(false)
  })

  it('never shows for a quick answer', () => {
    const { result, rerender } = renderHook(({ loading }) => useSteadyLoading(loading), { initialProps: { loading: true } })
    act(() => { jest.advanceTimersByTime(150) })
    rerender({ loading: false })
    act(() => { jest.advanceTimersByTime(500) })

    expect(result.current).toBe(false)
  })
})

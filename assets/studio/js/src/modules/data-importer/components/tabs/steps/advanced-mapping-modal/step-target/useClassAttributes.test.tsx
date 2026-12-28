/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { renderHook } from '@testing-library/react'
import { type ClassAttribute, DEFAULT_ATTR_MAP_KEY } from '../../../../../types'
import { type StepTargetProps } from './step-target'
import { useClassAttributes } from './useClassAttributes'

jest.mock('../result-preview/result-preview-context', () => ({
  useResultPreviewContext: () => ({ isFetchingAttributes: false, calculateTypeError: undefined })
}))

let mockTargets: Record<string, object> = {}

jest.mock('@pimcore/studio-ui-bundle', () => ({
  container: { get: () => ({ getDynamicType: (type: string) => mockTargets[type] }) }
}))

const attributesMap: Record<string, ClassAttribute[]> = {
  [DEFAULT_ATTR_MAP_KEY]: [{ key: 'name', title: 'Name', localized: false }]
}

const props = (type: string, onDataTargetChange: jest.Mock): StepTargetProps => ({
  attributesMap,
  transformationResultType: 'default',
  dataTarget: { type, settings: { fieldName: 'notAClassField' } },
  onDataTargetChange
})

const lastSettings = (onDataTargetChange: jest.Mock): unknown => {
  const { calls } = onDataTargetChange.mock
  return calls[calls.length - 1]?.[0]?.settings
}

describe('the fieldName the target step keeps', () => {
  beforeEach(() => {
    mockTargets = {
      classField: { usesClassFieldName: () => true },
      silent: {},
      ownField: { usesClassFieldName: () => false }
    }
  })

  it('clears a fieldName that is not a class field of a target that writes class fields', () => {
    const onDataTargetChange = jest.fn()
    renderHook(() => useClassAttributes(props('classField', onDataTargetChange)))

    expect(lastSettings(onDataTargetChange)).toEqual({ fieldName: undefined, language: undefined })
  })

  it('clears it too for a target that does not say, as before', () => {
    const onDataTargetChange = jest.fn()
    renderHook(() => useClassAttributes(props('silent', onDataTargetChange)))

    expect(lastSettings(onDataTargetChange)).toEqual({ fieldName: undefined, language: undefined })
  })

  it('keeps the fieldName of a target that does not use a class field there', () => {
    const onDataTargetChange = jest.fn()
    renderHook(() => useClassAttributes(props('ownField', onDataTargetChange)))

    expect(onDataTargetChange).not.toHaveBeenCalled()
  })

  it('clears it once the mapping switches to a target that writes class fields', () => {
    const onDataTargetChange = jest.fn()
    const { rerender } = renderHook(
      ({ type }: { type: string }) => useClassAttributes(props(type, onDataTargetChange)),
      { initialProps: { type: 'ownField' } }
    )
    expect(onDataTargetChange).not.toHaveBeenCalled()

    rerender({ type: 'classField' })

    expect(lastSettings(onDataTargetChange)).toEqual({ fieldName: undefined, language: undefined })
  })
})

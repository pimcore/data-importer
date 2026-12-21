/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { hasSameOperators, isCurrent, type TransformationAnswer, type TransformationPreview } from './transformation-preview'
import { type TransformationStep } from './mapping-state'

// the hooks' API is not what these tell
jest.mock('../../data-importer-api-slice-enhanced', () => ({}))
jest.mock('@pimcore/studio-ui-bundle/modules/app', () => ({}))

const answer = { values: [], steps: [], conversion: null, resultType: null, fits: true, results: [], offered: [] } as unknown as TransformationAnswer
const trim: TransformationStep = { type: 'trim', settings: { mode: 'both' } }
const load: TransformationStep = { type: 'loadDataObject', settings: { loadStrategy: 'id' } }

const preview = (given: Partial<TransformationPreview>): TransformationPreview => ({ answer, isLoading: false, answeredSteps: [trim], ...given })

describe('the answer to a column\'s steps', () => {
  it('is current for the same steps, even as another list', () => {
    expect(isCurrent(preview({}), [{ type: 'trim', settings: { mode: 'both' } }])).toBe(true)
  })

  it('is no longer current once a setting changed or another answer is under way', () => {
    expect(isCurrent(preview({}), [{ type: 'trim', settings: { mode: 'left' } }])).toBe(false)
    expect(isCurrent(preview({ isLoading: true }), [trim])).toBe(false)
    expect(isCurrent(preview({ answer: null }), [trim])).toBe(false)
  })

  it('still tells what the same operators lead to while a setting changes', () => {
    expect(hasSameOperators(preview({ isLoading: true }), [{ type: 'trim', settings: { mode: 'left' } }])).toBe(true)
  })

  it('tells nothing about steps of other operators', () => {
    expect(hasSameOperators(preview({}), [trim, load])).toBe(false)
    expect(hasSameOperators(preview({}), [])).toBe(false)
    expect(hasSameOperators(preview({ answer: null }), [trim])).toBe(false)
  })
})

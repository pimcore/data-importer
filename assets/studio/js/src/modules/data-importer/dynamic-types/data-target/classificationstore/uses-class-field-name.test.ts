/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import { DynamicTypeDataTargetClassificationstore } from './dynamic-type-data-target-classificationstore'
import { DynamicTypeDataTargetClassificationstoreBatch } from './dynamic-type-data-target-classificationstore-batch'

jest.mock('@pimcore/studio-ui-bundle/app', () => ({ injectable: () => (target: unknown) => target }))
jest.mock('@pimcore/studio-ui-bundle/modules/element', () => ({ DynamicTypeAbstract: Object }))
jest.mock('./data-target-classificationstore-settings', () => ({}))
jest.mock('./data-target-classificationstore-batch-settings', () => ({}))

describe('the field a classification store target keeps in fieldName', () => {
  it('is its classification store, not a class field the mapping modal may reset', () => {
    expect(new DynamicTypeDataTargetClassificationstore().usesClassFieldName()).toBe(false)
    expect(new DynamicTypeDataTargetClassificationstoreBatch().usesClassFieldName()).toBe(false)
  })
})

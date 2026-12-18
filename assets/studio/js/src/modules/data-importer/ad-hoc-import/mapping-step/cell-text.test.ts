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
import { cellText } from './cell-text'

type Translate = ReturnType<typeof useTranslation>['t']

// the key's last part stands for its text
const t = ((key: string) => key.split('.').pop()) as unknown as Translate

describe('cellText', () => {
  it('tells a load that finds nothing apart from an empty value', () => {
    expect(cellText(t, { items: [], failed: false, notFound: true })).toBe('not-found')
    expect(cellText(t, { items: [], failed: false, notFound: false })).toBe('empty')
  })

  it('names what a list load found and that not all were', () => {
    expect(cellText(t, { items: ['/Makers/Porsche'], failed: false, notFound: true })).toBe('/Makers/Porsche not-all-found')
  })

  it('tells a failed value as failed', () => {
    expect(cellText(t, { items: [], failed: true, notFound: false })).toBe('failed')
  })
})

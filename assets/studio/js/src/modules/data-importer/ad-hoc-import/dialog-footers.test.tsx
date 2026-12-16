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
import { cleanup, render, screen } from '@testing-library/react'
import { ImportFooter, PreviewFooter, StepFooter } from './dialog-footers'
import { type ImportRun } from './import-step/import-state'

jest.mock('@pimcore/studio-ui-bundle/api', () => ({ getPrefix: () => '/pimcore-studio/api' }))
jest.mock('@pimcore/studio-ui-bundle/app', () => {
  // every token reads as its own name, nested ones as their path
  const token = (path: string): object => new Proxy({}, {
    get: (_, key) => key === Symbol.toPrimitive ? () => path : token(path === '' ? String(key) : `${path}.${String(key)}`)
  })

  return {
    ...jest.requireActual<object>('../../../../test/support/ad-hoc-import'),
    // each class name is its css with the tokens read as above
    createStyles: (build: (theme: { token: object, css: typeof String.raw }) => object) => () => ({
      styles: build({ token: token(''), css: String.raw })
    })
  }
})
jest.mock('@pimcore/studio-ui-bundle/components', () => {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const { createElement } = require('react') as typeof React
  const { components } = jest.requireActual<{ components: Record<string, React.FC<object>> }>('../../../../test/support/ad-hoc-import')

  return {
    ...components,
    // the gap and class name the footer passes, which the shared stand-ins drop
    Flex: ({ gap, ...props }: { gap?: string }) => createElement('div', { 'data-gap': gap }, createElement(components.Flex, props)),
    Button: ({ className, ...props }: { className?: string }) => createElement('span', { className }, createElement(components.Button, props))
  }
})

const footer = (undecided?: number, unfit?: number): void => {
  render(
    <StepFooter
      canGoOn
      isFirstStep={ false }
      onBack={ () => {} }
      onClose={ () => {} }
      onNext={ () => {} }
      undecided={ undecided }
      unfit={ unfit }
    />
  )
}

afterEach(() => {
  cleanup()
})

describe('the footer of a step', () => {
  it('counts the columns still open in the mapping', () => {
    footer(3)

    expect(screen.getByText('3 columns not decided yet: choose a field or “Skip”')).toBeTruthy()
  })

  it('names both what is not decided and what cannot go in, when the mapping has both', () => {
    footer(1, 1)

    expect(screen.getByText('2 columns still need you: 1 not decided yet, 1 cannot go into their field. Choose a field, add a transformation or “Skip”')).toBeTruthy()
  })

  it('names nothing outside the mapping', () => {
    footer()

    expect(screen.queryByText(/decided/)).toBeNull()
  })
})

describe('the footer of the preview', () => {
  it('writes the label of the error mode in the secondary text colour', () => {
    render(
      <PreviewFooter
        errorMode="skip"
        importCount={ 2 }
        onBack={ () => {} }
        onErrorModeChange={ () => {} }
        onImport={ () => {} }
      />
    )

    expect(screen.getByText('Rows with errors').className).toMatch(/color: colorTextSecondary;/)
  })
})

describe('the footer of a run waiting for the decision', () => {
  const renderDecision = (): void => {
    render(
      <ImportFooter
        decision={ { isDeciding: false, onBackToMapping: () => {}, onDiscard: () => {}, onMerge: () => {} } }
        onClose={ () => {} }
        run={ { state: 'decision', updated: 300, created: 5, failed: 4 } as unknown as ImportRun }
        runFileId="file-1"
      />
    )
  }

  it('sets its buttons 8px apart on either side, as the board does', () => {
    renderDecision()

    const gaps = Array.from(document.querySelectorAll('[data-gap]')).map((flex) => flex.getAttribute('data-gap'))
    expect(gaps).toEqual(['extra-small', 'extra-small'])
  })

  it('gives "Discard import" a text button\'s 15px at either side, not the bare link\'s none', () => {
    renderDecision()

    const discard = screen.getByText('Discard import').closest('span')!
    expect(discard.className).toMatch(/&&& \{\s*padding: 0 calc\(paddingContentHorizontalpx - lineWidthpx\);/)
  })
})

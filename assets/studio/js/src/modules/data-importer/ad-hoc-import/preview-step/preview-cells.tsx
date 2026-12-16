/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React, { useState } from 'react'
import { Tooltip } from '@pimcore/studio-ui-bundle/components'
import { useStyles } from './preview-step.styles'

// one line, cut off at the column's edge; the whole text on hover, unless the row tells its message instead. The grid
// makes a cell's child a flex box, where no ellipsis works: the text sits in a span of its own
export const CellText = ({ box, className, value, message = '', children }: { box: string, className: string, value: string, message?: string, children?: React.ReactNode }): React.JSX.Element => (
  <span
    className={ box }
    data-row-message={ message === '' ? undefined : message }
  >
    <span
      className={ className }
      title={ message === '' ? value : undefined }
    >
      { children ?? value }
    </span>
  </span>
)

// the row's message follows the pointer: one tooltip whose anchor ends where the pointer is, a little below it
interface Pointer {
  message: string
  x: number
  y: number
}

const POINTER_GAP = 12

const pointerOn = (event: React.MouseEvent<HTMLDivElement>): Pointer | null => {
  const message = (event.target as Element).closest('tr')?.querySelector('[data-row-message]')?.getAttribute('data-row-message')
  if (message === undefined || message === null) {
    return null
  }
  const box = event.currentTarget.getBoundingClientRect()

  return {
    message,
    x: event.clientX - box.left,
    y: event.clientY - box.top + POINTER_GAP
  }
}

/**
 * The frame of the preview's table: over a row with a message, the message follows the pointer.
 */
export const RowMessageFrame = ({ children }: { children: React.ReactNode }): React.JSX.Element => {
  const { styles } = useStyles()
  const [pointer, setPointer] = useState<Pointer | null>(null)

  return (
    <div
      className={ styles.tableFrame }
      onMouseLeave={ () => { setPointer(null) } }
      onMouseMove={ (event) => { setPointer(pointerOn(event)) } }
    >
      <Tooltip
        open={ pointer !== null }
        placement="bottom"
        title={ pointer?.message }
      >
        { /* its box grows with the pointer, which makes the tooltip align anew: its bottom centre is the pointer */ }
        <span
          aria-hidden
          className={ styles.pointer }
          style={ pointer === null ? undefined : { width: pointer.x * 2, height: pointer.y } }
        />
      </Tooltip>
      { children }
    </div>
  )
}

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
import { injectable } from '@pimcore/studio-ui-bundle/app'
import { DynamicTypeTransformerAbstract } from '../dynamic-type-transformer-abstract'
import { StaticTextTransformerForm } from './static-text-transformer-form'

@injectable()
export class DynamicTypeTransformerStaticText extends DynamicTypeTransformerAbstract {
  readonly id = 'staticText'
  readonly label = 'data-importer.mapping.advanced-modal.transformer.type.staticText'
  readonly group = 'dataManipulation' as const

  renderSettings (
    settings: Record<string, any>,
    onChange: (settings: Record<string, any>) => void
  ): React.JSX.Element | null {
    return (
      <StaticTextTransformerForm
        onChange={ onChange }
        settings={ settings }
      />
    )
  }
}

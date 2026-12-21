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
import { ImportAssetTransformerForm } from './import-asset-transformer-form'

@injectable()
export class DynamicTypeTransformerImportAsset extends DynamicTypeTransformerAbstract {
  readonly id = 'importAsset'
  readonly label = 'data-importer.mapping.advanced-modal.transformer.type.importAsset'
  readonly group = 'loadImport' as const

  renderSettings (
    settings: Record<string, any>,
    onChange: (settings: Record<string, any>) => void
  ): React.JSX.Element | null {
    return (
      <ImportAssetTransformerForm
        onChange={ onChange }
        settings={ settings }
      />
    )
  }
}

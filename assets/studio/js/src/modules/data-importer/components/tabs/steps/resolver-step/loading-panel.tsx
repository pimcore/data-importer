/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

import React, { useMemo } from 'react'
import { Form, Select } from '@pimcore/studio-ui-bundle/components'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { DataImporterPanel } from '../data-importer-panel/data-importer-panel'
import { filterByLabel } from '../../../../utils/select-utils'
import { type DynamicTypeResolverRegistry } from '../../../../dynamic-types/resolver/dynamic-type-resolver-registry'
import type { DataImporterFormValues } from '../../../../types'

export interface LoadingPanelProps {
  registry: DynamicTypeResolverRegistry
  columnHeaderOptions: Array<{ value: string, label: string }>
  languageOptions: Array<{ value: string, label: string }>
  disabled?: boolean
  // a host may offer only some strategies; a stored type outside them is kept as is
  allowedLoadingStrategies?: readonly string[]
}

export const LoadingPanel = ({ registry, disabled, allowedLoadingStrategies, ...props }: LoadingPanelProps): React.JSX.Element => {
  const { t } = useTranslation()

  const resolvers = useMemo(() => registry.getDynamicTypesForGroup('loading'), [registry])
  const options = useMemo(
    () => resolvers
      .filter(({ type }) => allowedLoadingStrategies === undefined || allowedLoadingStrategies.includes(type))
      .map(({ type, label }) => ({ value: type, label: t(label) })),
    [resolvers, allowedLoadingStrategies, t]
  )

  return (
    <DataImporterPanel title={ t('data-importer.resolver.element-loading') }>
      <Form.Item
        label={ t('data-importer.resolver.loading-strategy') }
        name={ ['resolverConfig', 'loadingStrategy', 'type'] }
        tooltip={ t('data-importer.resolver.loading-strategy.tooltip') }
      >
        <Select
          disabled={ disabled }
          filterOption={ filterByLabel }
          options={ options }
          showSearch
        />
      </Form.Item>

      {resolvers.map((resolver) => (
        <Form.Conditional
          condition={ (values) =>
            (values as unknown as DataImporterFormValues).resolverConfig?.loadingStrategy?.type === resolver.type }
          key={ resolver.id }
        >
          {resolver.renderSettings({ ...props, disabled })}
        </Form.Conditional>
      ))}
    </DataImporterPanel>
  )
}

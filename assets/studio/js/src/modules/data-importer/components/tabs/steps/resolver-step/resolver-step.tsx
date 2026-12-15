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
import { Select, Form } from '@pimcore/studio-ui-bundle/components'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { useSettings } from '@pimcore/studio-ui-bundle/modules/app'
import { FieldWidthProvider } from '@pimcore/studio-ui-bundle/modules/element'
import { useClassDefinitionCollectionQuery } from '@pimcore/studio-ui-bundle/api/class-definition'
import { DataImporterPanel } from '../data-importer-panel/data-importer-panel'
import { StepHeading } from '../step-heading/step-heading'
import { filterByLabel } from '../../../../utils/select-utils'
import { LoadingPanel } from './loading-panel'
import { CreationPanel } from './creation-panel'
import { LocationUpdatePanel } from './location-update-panel'
import { PublishingPanel } from './publishing-panel'
import { container } from '@pimcore/studio-ui-bundle'
import { bundleServiceIds } from '../../../../../../config/service-ids'
import { type DynamicTypeResolverRegistry } from '../../../../dynamic-types/resolver/dynamic-type-resolver-registry'

export interface ResolverStepProps {
  columnHeaderOptions: Array<{ value: string, label: string }>
  isActive: boolean
  // a host that derives Element Loading from its own data shows it read-only
  isElementLoadingLocked?: boolean
  // limits the loading strategy's options to these types, e.g. ['attribute', 'id']
  allowedLoadingStrategies?: readonly string[]
}

export const ResolverStep = ({ columnHeaderOptions, isActive, isElementLoadingLocked, allowedLoadingStrategies }: ResolverStepProps): React.JSX.Element => {
  const { t } = useTranslation()
  const settings = useSettings()

  const languageOptions = useMemo(
    () => (settings.validLanguages ?? []).map((locale: string) => ({ value: locale, label: locale })),
    [settings.validLanguages]
  )

  const { data: classDefinitions, isLoading: isLoadingClasses } = useClassDefinitionCollectionQuery(undefined, { skip: !isActive })

  const classOptions = (classDefinitions?.items ?? []).map((cls) => ({
    value: cls.id,
    label: cls.name
  }))

  const registry = useMemo(
    () =>
      container.get<DynamicTypeResolverRegistry>(bundleServiceIds['DataImporter/DynamicTypes/Resolver/Registry']),
    []
  )

  return (
    <FieldWidthProvider fieldWidthValues={ { medium: 600 } }>
      <>
        <StepHeading>{t('data-importer.resolver.title')}</StepHeading>

        <DataImporterPanel>
          <Form.Item
            label={ t('data-importer.resolver.class') }
            name={ ['resolverConfig', 'dataObjectClassId'] }
            required
          >
            <Select
              filterOption={ filterByLabel }
              loadingSkeleton={ isLoadingClasses }
              options={ classOptions }
              placeholder={ t('data-importer.resolver.class-placeholder') }
              showSearch
            />
          </Form.Item>
        </DataImporterPanel>

        <LoadingPanel
          allowedLoadingStrategies={ allowedLoadingStrategies }
          columnHeaderOptions={ columnHeaderOptions }
          // never false: an explicit false would make the fields editable in a read-only form
          disabled={ isElementLoadingLocked === true ? true : undefined }
          languageOptions={ languageOptions }
          registry={ registry }
        />

        <CreationPanel
          classOptions={ classOptions }
          columnHeaderOptions={ columnHeaderOptions }
          isLoadingClasses={ isLoadingClasses }
          languageOptions={ languageOptions }
          registry={ registry }
        />

        <LocationUpdatePanel
          classOptions={ classOptions }
          columnHeaderOptions={ columnHeaderOptions }
          isLoadingClasses={ isLoadingClasses }
          languageOptions={ languageOptions }
          registry={ registry }
        />

        <PublishingPanel
          columnHeaderOptions={ columnHeaderOptions }
          registry={ registry }
        />
      </>
    </FieldWidthProvider>
  )
}

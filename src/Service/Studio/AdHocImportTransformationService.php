<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\Service\Studio;

use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileInspector;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\LoadByField;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\SettingsInput;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\TransformationAllowList;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\TransformationChain;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportLoadByFieldResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportStoredValuesParameters;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportStoredValuesResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportTransformationParameters;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportTransformationResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\Traits\CreatableClassTrait;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\Traits\CurrentUserResolverTrait;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\ClassDefinitionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Tool;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @phpstan-import-type StoredColumn from AdHocImportStoredValuesParameters
 *
 * @internal
 */
final readonly class AdHocImportTransformationService implements AdHocImportTransformationServiceInterface
{
    use CreatableClassTrait;
    use CurrentUserResolverTrait;

    public function __construct(
        private FileStore $fileStore,
        private FileInspector $fileInspector,
        private SecurityServiceInterface $securityService, // NOSONAR php:S1068 read by CurrentUserResolverTrait
        private ClassDefinitionServiceInterface $classDefinitionService, // NOSONAR php:S1068 read by CreatableClassTrait
        private MappingSuggestionServiceInterface $mappingSuggestionService,
        private TransformationChain $transformationChain,
    ) {
    }

    public function previewTransformations(
        string $fileId,
        AdHocImportTransformationParameters $parameters
    ): AdHocImportTransformationResponse {
        return $this->preview($fileId, $parameters->getClassId(), $parameters->toSettingsInput(), [[
            'column' => $parameters->getColumn(),
            'field' => $parameters->getField(),
            'transformationPipeline' => $parameters->getTransformationPipeline(),
        ]])[0];
    }

    public function previewStoredValues(
        string $fileId,
        AdHocImportStoredValuesParameters $parameters
    ): AdHocImportStoredValuesResponse {
        return new AdHocImportStoredValuesResponse($this->preview(
            $fileId,
            $parameters->getClassId(),
            $parameters->toSettingsInput(),
            $parameters->getColumns()
        ));
    }

    public function loadByFieldOptions(string $classId, string $field): AdHocImportLoadByFieldResponse
    {
        $user = $this->resolveCurrentUser();
        $this->assertMayCreate($classId);
        $this->assertOffered($field, $this->offeredFields($classId));

        $classes = [];
        foreach (LoadByField::classes(LoadByField::target($classId, $field), $user) as $id => $class) {
            $classes[] = [
                'id' => $id,
                'name' => (string) $class->getName(),
                'fields' => array_values(LoadByField::fields($class)),
            ];
        }

        return new AdHocImportLoadByFieldResponse($classes, array_values(Tool::getValidLanguages()));
    }

    /**
     * The fields the mapping offers.
     *
     * @return list<string>
     */
    private function offeredFields(string $classId): array
    {
        return array_values(array_diff(
            array_column($this->mappingSuggestionService->loadTargets($classId), 'key'),
            AdHocImportMappingService::NO_MAPPING_TARGETS
        ));
    }

    /**
     * @param list<string> $fields
     *
     * @throws NotFoundHttpException
     */
    private function assertOffered(string $field, array $fields): void
    {
        if (!in_array($field, $fields, true)) {
            throw new NotFoundHttpException(sprintf('Field %s not found', $field));
        }
    }

    /**
     * Every column's transformations on its values in the first rows, the file read once.
     *
     * @param list<StoredColumn> $columns
     *
     * @return list<AdHocImportTransformationResponse>
     */
    private function preview(string $fileId, string $classId, SettingsInput $settings, array $columns): array
    {
        $user = $this->resolveCurrentUser();
        $this->assertMayCreate($classId);

        $fields = $this->offeredFields($classId);
        $pipelines = [];
        foreach ($columns as $column) {
            $this->assertOffered($column['field'], $fields);
            $steps = [];
            foreach ($column['transformationPipeline'] as $position => $step) {
                $steps[] = TransformationAllowList::step($step, $position + 1);
            }
            LoadByField::assertSteps($steps, LoadByField::target($classId, $column['field']), $user, false);
            $pipelines[] = $steps;
        }

        $type = $this->fileStore->findType($user->getId(), $fileId)
            ?? throw new NotFoundHttpException(sprintf('File %s not found', $fileId));
        $inspection = $this->fileInspector->inspect(
            $this->fileStore->localPath($user->getId(), $fileId, $type),
            $type,
            $settings
        );
        $dataIndexes = array_column($inspection->columns, 'dataIndex');
        $accepted = $this->transformationChain->acceptedTypes($classId);

        $answers = [];
        foreach ($columns as $index => $column) {
            $position = array_search($column['column'], $dataIndexes, true);
            if ($position === false) {
                throw new NotFoundHttpException(sprintf('Column %s not found', $column['column']));
            }

            try {
                $answers[] = $this->transformationChain->run(
                    array_map(static fn (array $row): ?string => $row[$position] ?? null, $inspection->firstRows),
                    $pipelines[$index],
                    $accepted[$column['field']] ?? [],
                    $user
                );
            } catch (InvalidConfigurationException $exception) {
                throw new InvalidArgumentException($exception->getMessage(), $exception);
            }
        }

        return $answers;
    }
}

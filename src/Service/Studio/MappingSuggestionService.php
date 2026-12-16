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

use Pimcore\Bundle\DataImporterBundle\Event\Studio\PreResponse\MappingSuggestionsEvent;
use Pimcore\Bundle\DataImporterBundle\Hydrator\MappingSuggestionHydratorInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Suggestion\AiSuggestionInput;
use Pimcore\Bundle\DataImporterBundle\Mapping\Suggestion\AiSuggestionStage;
use Pimcore\Bundle\DataImporterBundle\Mapping\Suggestion\AiSuggestionStatus;
use Pimcore\Bundle\DataImporterBundle\Mapping\Suggestion\ColumnMatcher;
use Pimcore\Bundle\DataImporterBundle\Mapping\Type\TransformationDataTypeService;
use Pimcore\Bundle\DataImporterBundle\Schema\MappingSuggestionParameters;
use Pimcore\Bundle\DataImporterBundle\Schema\MappingSuggestionsResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\Traits\CurrentUserResolverTrait;
use Pimcore\Bundle\DataImporterBundle\Utils\Constants\PermissionConstants;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\ClassDefinitionList;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\ClassDefinitionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 *
 * @phpstan-import-type Column from ColumnMatcher
 * @phpstan-import-type Suggestion from ColumnMatcher
 * @phpstan-import-type Target from ColumnMatcher
 */
final readonly class MappingSuggestionService implements MappingSuggestionServiceInterface // NOSONAR php:S1200 one entry point for the matcher and the AI stage
{
    use CurrentUserResolverTrait;

    // keeps a header row a wrong delimiter split into thousands of columns from becoming a huge task
    private const int MAX_AI_COLUMNS = 200;

    // Result types a suggestion can write. A field offered by several keeps the first, so simple fields stay on the
    // default one.
    private const array TRANSFORMATION_RESULT_TYPES = [
        TransformationDataTypeService::DEFAULT_TYPE => [
            TransformationDataTypeService::DEFAULT_TYPE,
            TransformationDataTypeService::NUMERIC,
        ],
        TransformationDataTypeService::DEFAULT_ARRAY => TransformationDataTypeService::DEFAULT_ARRAY,
        TransformationDataTypeService::BOOLEAN => TransformationDataTypeService::BOOLEAN,
        TransformationDataTypeService::DATE => TransformationDataTypeService::DATE,
        TransformationDataTypeService::QUANTITY_VALUE => TransformationDataTypeService::QUANTITY_VALUE,
        TransformationDataTypeService::ASSET => TransformationDataTypeService::ASSET,
        TransformationDataTypeService::ASSET_ARRAY => TransformationDataTypeService::ASSET_ARRAY,
        TransformationDataTypeService::GALLERY => TransformationDataTypeService::GALLERY,
        TransformationDataTypeService::DATA_OBJECT => TransformationDataTypeService::DATA_OBJECT,
        TransformationDataTypeService::DATA_OBJECT_ARRAY => TransformationDataTypeService::DATA_OBJECT_ARRAY,
    ];

    // what a relation must allow to take the result of loading an asset or an object
    private const array RELATION_KINDS = [
        TransformationDataTypeService::ASSET => 'assets',
        TransformationDataTypeService::ASSET_ARRAY => 'assets',
        TransformationDataTypeService::DATA_OBJECT => 'objects',
        TransformationDataTypeService::DATA_OBJECT_ARRAY => 'objects',
    ];

    public function __construct(
        private DataTypeServiceInterface $dataTypeService,
        private ClassDefinitionResolverInterface $classDefinitionResolver,
        private ToolResolverInterface $toolResolver,
        private ColumnMatcher $columnMatcher,
        private MappingSuggestionHydratorInterface $hydrator,
        private EventDispatcherInterface $eventDispatcher,
        private AiSuggestionStage $aiStage,
        private SampleValueReader $sampleValueReader,
        private SecurityServiceInterface $securityService, // NOSONAR php:S1068 read by CurrentUserResolverTrait
        private ClassDefinitionServiceInterface $classDefinitionService,
        private DefinitionResolverInterface $brickDefinitionResolver
    ) {
    }

    public function suggest(
        MappingSuggestionParameters $parameters,
        array $excludedTargets = [],
        bool $withAiStage = true
    ): MappingSuggestionsResponse {
        $classId = $parameters->getClassId();
        $mayConfigure = $this->assertMaySuggest();

        if ($this->classDefinitionResolver->getById($classId) === null) {
            throw new NotFoundException('Class', $classId);
        }

        if (!$mayConfigure) {
            $this->assertMayCreate($classId);
        }

        $targets = array_values(array_filter(
            $this->loadTargets($classId),
            static fn (array $target): bool => !in_array($target['key'], $excludedTargets, true)
        ));
        $languages = $this->toolResolver->getValidLanguages();
        $suggestions = $this->columnMatcher->match($parameters->getColumns(), $targets, $languages);
        $aiRequestId = $withAiStage ? $this->startAiStage($parameters, $suggestions, $targets, $languages) : null;

        return $this->respond(
            $suggestions,
            $aiRequestId === null ? AiSuggestionStatus::None : AiSuggestionStatus::Running,
            $aiRequestId
        );
    }

    public function loadAi(string $requestId): MappingSuggestionsResponse
    {
        $this->assertMaySuggest();
        $result = $this->aiStage->read($requestId, $this->resolveCurrentUser()->getId());
        if ($result === null) {
            throw new NotFoundException('Mapping suggestion request', $requestId);
        }

        return $this->respond($result->suggestions, $result->status, $requestId);
    }

    /**
     * Studio's voter refuses on the first missing right, so either right is checked here and not on the routes.
     *
     * @return bool whether the user has the configuration right
     */
    private function assertMaySuggest(): bool
    {
        $user = $this->resolveCurrentUser();
        $mayConfigure = $user->isAllowed(PermissionConstants::PLUGIN_DATA_IMPORTER_CONFIG);
        if (!$mayConfigure && !$user->isAllowed(PermissionConstants::PLUGIN_DATA_IMPORTER_AD_HOC_IMPORT)) {
            throw new ForbiddenException('Access denied to mapping suggestions');
        }

        return $mayConfigure;
    }

    /**
     * @param list<Suggestion> $suggestions
     */
    private function respond(
        array $suggestions,
        AiSuggestionStatus $aiStatus,
        ?string $aiRequestId
    ): MappingSuggestionsResponse {
        $response = $this->hydrator->hydrate($suggestions, $aiStatus, $aiRequestId);

        $this->eventDispatcher->dispatch(
            new MappingSuggestionsEvent($response),
            MappingSuggestionsEvent::EVENT_NAME
        );

        return $response;
    }

    /**
     * @param list<Suggestion> $suggestions
     * @param list<Target> $targets
     * @param list<string> $languages
     */
    private function startAiStage(
        MappingSuggestionParameters $parameters,
        array $suggestions,
        array $targets,
        array $languages
    ): ?string {
        if (!$this->aiStage->isActive()) {
            return null;
        }

        $columns = $this->openColumns($parameters->getColumns(), $suggestions);
        $openTargets = $this->openTargets($targets, $suggestions);
        if ($columns === [] || $openTargets === []) {
            return null;
        }

        $samples = $this->sampleValues($parameters, $columns);
        // a column with neither a header nor a value gives the agent nothing to go on
        $columns = array_values(array_filter(
            $columns,
            static fn (array $column): bool => trim($column['label']) !== '' || isset($samples[$column['index']])
        ));
        if ($columns === []) {
            return null;
        }

        $taken = [];
        foreach ($suggestions as $suggestion) {
            $taken[] = ['field' => $suggestion['targetFieldName'], 'language' => $suggestion['language']];
        }

        return $this->aiStage->start(
            new AiSuggestionInput($parameters->getClassId(), $columns, $openTargets, $languages, $samples, $taken),
            $this->resolveCurrentUser()->getId()
        );
    }

    /**
     * What the caller asked about and the name comparison left open. A caller sends no column that is mapped or left
     * out already, so none of those reaches the agent.
     *
     * @param list<Column> $columns
     * @param list<Suggestion> $suggestions
     *
     * @return list<Column>
     */
    private function openColumns(array $columns, array $suggestions): array
    {
        $suggested = array_flip(array_column($suggestions, 'sourceIndex'));
        $open = [];
        foreach ($columns as $column) {
            if (!isset($suggested[$column['index']]) && $this->columnMatcher->acceptsLabel($column['label'])) {
                $open[$column['index']] = $column;
            }
        }

        return array_slice(array_values($open), 0, self::MAX_AI_COLUMNS);
    }

    /**
     * A localized field stays open: another column may hold its other languages.
     *
     * @param list<Target> $targets
     * @param list<Suggestion> $suggestions
     *
     * @return list<Target>
     */
    private function openTargets(array $targets, array $suggestions): array
    {
        $suggested = array_flip(array_column($suggestions, 'targetFieldName'));

        return array_values(array_filter(
            $targets,
            static fn (array $target): bool => $target['localized'] || !isset($suggested[$target['key']])
        ));
    }

    /**
     * @param list<Column> $columns
     *
     * @return array<string, list<string>>
     */
    private function sampleValues(MappingSuggestionParameters $parameters, array $columns): array
    {
        $configName = $parameters->getConfigName();
        if ($configName === null || !$this->aiStage->sendsSampleValues()) {
            return [];
        }

        return $this->sampleValueReader->read(
            $configName,
            $parameters->getCurrentConfig(),
            array_column($columns, 'index')
        );
    }

    /**
     * The ad hoc import offers only the classes its user may create, so it sees no other class's fields.
     */
    private function assertMayCreate(string $classId): void
    {
        $creatable = array_map(
            static fn (ClassDefinitionList $class): string => $class->getId(),
            $this->classDefinitionService->getClassDefinitionCollection(creatableOnly: true)
        );
        if (!in_array($classId, $creatable, true)) {
            throw new ForbiddenException(sprintf('Access denied to class %s', $classId));
        }
    }

    public function loadTargets(string $classId): array
    {
        $class = $this->classDefinitionResolver->getById($classId);
        $targets = [];
        foreach (self::TRANSFORMATION_RESULT_TYPES as $resultType => $requestedTypes) {
            $attributes = $this->dataTypeService
                ->loadClassAttributes($classId, $requestedTypes, false, true, false)
                ->getAttributes();

            foreach ($attributes as $attribute) {
                // a relation is offered as an asset and as an object field: it takes what it allows
                $key = $attribute['key'];
                if (isset($targets[$key]) &&
                    !$this->relationTakes($class, $key, $targets[$key]['transformationResultType']) &&
                    $this->relationTakes($class, $key, $resultType)
                ) {
                    $targets[$key]['transformationResultType'] = $resultType;
                }
                $targets[$attribute['key']] ??= [
                    'key' => $attribute['key'],
                    'title' => $attribute['title'],
                    'localized' => (bool) ($attribute['localized'] ?? false),
                    'transformationResultType' => $resultType,
                ];
            }
        }

        return array_values($targets);
    }

    /**
     * Whether a relation field allows what the result type loads; any other field takes it.
     */
    private function relationTakes(?ClassDefinition $class, string $key, string $resultType): bool
    {
        $kind = self::RELATION_KINDS[$resultType] ?? null;
        $field = $kind === null ? null : $this->definitionOf($class, $key);
        if ($kind === null || $field === null) {
            return true;
        }
        $allows = 'get' . ucfirst($kind) . 'Allowed';

        return !method_exists($field, $allows) || (bool) $field->$allows();
    }

    /**
     * The definition of a field, of a localized field or of a field of an object brick (`container.brick.field`).
     */
    private function definitionOf(?ClassDefinition $class, string $key): ?Data
    {
        $parts = explode('.', $key);
        if (count($parts) === 3) {
            [$container, $brickType, $field] = $parts;
            $containerDefinition = $class?->getFieldDefinition($container);

            return $containerDefinition instanceof Objectbricks
                && in_array($brickType, $containerDefinition->getAllowedTypes(), true)
                ? $this->brickDefinitionResolver->getByKey($brickType)?->getFieldDefinition($field)
                : null;
        }

        $definition = $class?->getFieldDefinition($key);
        $localized = $class?->getFieldDefinition('localizedfields');
        if ($definition === null && $localized instanceof Localizedfields) {
            $definition = $localized->getFieldDefinition($key);
        }

        return $definition;
    }
}

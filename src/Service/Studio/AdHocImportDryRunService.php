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

use Generator;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckBlocks;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckFingerprint;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckResultWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\CheckedFile;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ConvertedColumn;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\ColumnWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\ConfigurationItemWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunMessages;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\FieldWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\ImportField;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\UserReferenceVisibility;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileInspection;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileInspector;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileType;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\LanguageRights;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\LoadByField;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\SpreadsheetCell;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\StoreKey;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\TransformationAllowList;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\TransformationChain;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidInputException;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplier;
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\Classificationstore as ClassificationstoreTarget;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\MatchingConfiguration;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatcherFactory;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatcherInterface;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\Traits\CreatableClassTrait;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\Traits\CurrentUserResolverTrait;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\Traits\TargetFolderTrait;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\ClassDefinitionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\DataObject\Objectbrick\Definition as ObjectbrickDefinition;
use Pimcore\Model\User;
use Pimcore\Tool;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * @phpstan-type Target array{key: string, title: string, localized: bool}
 * @phpstan-type Objects array{
 *     classId: string,
 *     matchBy: string,
 *     matchField: string|null,
 *     matchLanguage: string|null,
 *     matchColumn: string,
 *     newObjectsFolder: string|null,
 *     publishNew: bool
 * }
 * @phpstan-type Checked array{
 *     type: FileType,
 *     targetPath: string,
 *     configuration: array{configuration: array<mixed>, mapping: array<int|string, mixed>}|null,
 *     objects: Objects,
 *     newObjectFolder: Folder,
 *     fingerprint: string
 * }
 * @phpstan-type Basis array{
 *     type: FileType,
 *     path: string,
 *     inspection: FileInspection,
 *     columns: array<int|string, string>,
 *     matcher: RowMatcherInterface,
 *     targets: array<string, Target>,
 *     parameters: AdHocImportDryRunParameters,
 *     checked: Checked,
 *     user: User
 * }
 *
 * @internal
 */
final readonly class AdHocImportDryRunService implements AdHocImportDryRunServiceInterface // NOSONAR php:S1200 one entry point for the dry run
{
    use CreatableClassTrait;
    use CurrentUserResolverTrait;
    use TargetFolderTrait;

    private const string DIRECT_TARGET = 'direct';

    private const string STORE_TARGET = 'classificationstore';

    // what the Classificationstore data target calls the values without a language
    private const string STORE_DEFAULT_LANGUAGE = 'default';

    // no file names a column so: an item reads it as empty
    private const string MISSING_COLUMN = "\0";

    public function __construct(
        private FileStore $fileStore,
        private FileInspector $fileInspector,
        private SecurityServiceInterface $securityService, // NOSONAR php:S1068 read by CurrentUserResolverTrait
        private ClassDefinitionServiceInterface $classDefinitionService, // NOSONAR php:S1068 read by CreatableClassTrait
        private DataObjectResolverInterface $dataObjectResolver, // NOSONAR php:S1068 read by TargetFolderTrait
        private MappingSuggestionServiceInterface $mappingSuggestionService,
        private AdHocImportConfigurationServiceInterface $configurationService,
        private TransformationChain $transformationChain,
        private MappingApplier $mappingApplier,
        private RowMatcherFactory $rowMatcherFactory,
        private DryRunner $dryRunner,
        private DryRunMessages $messages,
        private ClassificationstoreTarget $storeTarget,
    ) {
    }

    public function dryRun(string $fileId, AdHocImportDryRunParameters $parameters): AdHocImportDryRunResponse
    {
        $checked = $this->check($fileId, $parameters, $this->resolveCurrentUser());
        $plan = $checked->plan->dryRun;

        return new AdHocImportDryRunResponse(
            $checked->plan->matchColumn,
            $plan->newObjectFolder,
            array_map(
                static function (int $position) use ($plan): array {
                    $field = $plan->writers[$position]->field();

                    return ['key' => $field->key, 'language' => $field->language, 'label' => $field->label];
                },
                $plan->shown
            ),
            array_map(
                static fn (DryRunRow $row): array => [
                    'row' => $row->row,
                    'matchValue' => $row->matchValue,
                    'action' => $row->action,
                    'error' => $row->error,
                    'values' => $row->values,
                    'invalid' => $row->invalid,
                    'blocked' => $row->blocked,
                ],
                $checked->results
            )
        );
    }

    public function check(string $fileId, AdHocImportDryRunParameters $parameters, User $user): CheckedFile
    {
        $checked = $this->authorize($fileId, $parameters, $user);
        $plan = $this->plan($fileId, $parameters, $checked, $user);
        $results = $this->dryRunner->run($plan->dryRun);
        $this->record($user, $fileId, $checked['fingerprint'], $plan, $results);

        return new CheckedFile($plan, $results);
    }

    public function fingerprint(string $fileId, AdHocImportDryRunParameters $parameters, User $user): string
    {
        return $this->authorize($fileId, $parameters, $user)['fingerprint'];
    }

    public function checkInBlocks(
        string $fileId,
        AdHocImportDryRunParameters $parameters,
        User $user,
        int $blockSize
    ): CheckBlocks {
        $checked = $this->authorize($fileId, $parameters, $user);

        return $this->inBlocks($fileId, $parameters, $checked, $user, $blockSize);
    }

    /**
     * @param Checked $checked
     */
    private function inBlocks(
        string $fileId,
        AdHocImportDryRunParameters $parameters,
        array $checked,
        User $user,
        int $blockSize
    ): CheckBlocks {
        $basis = $this->basis($fileId, $parameters, $checked, $user);
        // writers built without rows refuse a mapping before the first block is read
        $plan = $this->planOf($basis, [], 0);

        return new CheckBlocks(
            $plan,
            $basis['inspection']->rowCount,
            $checked['fingerprint'],
            $this->blocks($basis, max(1, $blockSize))
        );
    }

    /**
     * @param Basis $basis
     *
     * @return Generator<int, ImportPlan>
     */
    private function blocks(array $basis, int $blockSize): Generator
    {
        $rows = [];
        $offset = 0;

        try {
            foreach ($this->fileInspector->readRows($basis['path'], $basis['type'], $basis['inspection']) as $row) {
                $rows[] = $row;
                if (count($rows) === $blockSize) {
                    yield $offset => $this->planOf($basis, $rows, $offset);
                    $offset += $blockSize;
                    $rows = [];
                }
            }
        } catch (InvalidInputException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), $exception);
        }

        if ($rows !== []) {
            yield $offset => $this->planOf($basis, $rows, $offset);
        }
    }

    /**
     * The rights check() needs, and what it reads besides the file.
     *
     * @return Checked
     */
    private function authorize(string $fileId, AdHocImportDryRunParameters $parameters, User $user): array
    {
        $type = $this->fileStore->findType($user->getId(), $fileId)
            ?? throw new NotFoundHttpException(sprintf('File %s not found', $fileId));
        $targetFolder = $this->assertMayImportInto($parameters->getFolderId(), $user);

        $configuration = $parameters->getConfiguration() === null
            ? null
            : $this->configurationService->loadConfiguration($parameters->getConfiguration());
        $objects = $this->objects($parameters, $configuration);
        $this->assertMayCreate($objects['classId']);
        $newObjectFolder = $this->newObjectFolder($objects['newObjectsFolder'], $targetFolder, $user);
        $this->assertMayMatchIn($this->matchLanguage($objects), $user, $targetFolder, $newObjectFolder);

        return [
            'type' => $type,
            'targetPath' => $targetFolder->getRealFullPath(),
            'configuration' => $configuration,
            'objects' => $objects,
            'newObjectFolder' => $newObjectFolder,
            'fingerprint' => CheckFingerprint::of(
                $user->getId(),
                $fileId,
                $parameters->toArray(),
                $configuration,
                $this->classModified($objects['classId'])
            ),
        ];
    }

    /**
     * A class changed since the check can change what its rows do.
     */
    private function classModified(string $classId): int
    {
        return (int) ClassDefinition::getById($classId)?->getModificationDate();
    }

    public function planForRun(
        string $fileId,
        FileType $type,
        AdHocImportDryRunParameters $parameters,
        ?array $configuration,
        User $user,
        int $blockSize
    ): CheckBlocks {
        $targetFolder = $this->dataObjectResolver->getById($parameters->getFolderId());
        if (!$targetFolder instanceof Folder) {
            throw new NotFoundHttpException(sprintf('Data object folder %d not found', $parameters->getFolderId()));
        }
        $objects = $this->objects($parameters, $configuration);
        $newObjectFolder = $this->newObjectFolder($objects['newObjectsFolder'], $targetFolder, null);

        return $this->inBlocks($fileId, $parameters, [
            'type' => $type,
            'targetPath' => $targetFolder->getRealFullPath(),
            'configuration' => $configuration,
            'objects' => $objects,
            'newObjectFolder' => $newObjectFolder,
            'fingerprint' => '',
        ], $user, $blockSize);
    }

    /**
     * @param array{configuration: array<mixed>, mapping: array<int|string, mixed>}|null $configuration
     *
     * @return Objects
     */
    private function objects(AdHocImportDryRunParameters $parameters, ?array $configuration): array
    {
        return $configuration === null
            ? $this->objectsOf($parameters)
            : $this->objectsOfConfiguration($configuration['configuration'], $parameters);
    }

    /**
     * @param Checked $checked
     */
    private function plan(
        string $fileId,
        AdHocImportDryRunParameters $parameters,
        array $checked,
        User $user
    ): ImportPlan {
        $basis = $this->basis($fileId, $parameters, $checked, $user);

        try {
            $rows = [...$this->fileInspector->readRows($basis['path'], $basis['type'], $basis['inspection'])];
        } catch (InvalidInputException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), $exception);
        }

        return $this->planOf($basis, $rows, 0);
    }

    /**
     * What every plan of the file goes by, its rows aside: one matcher, so the rows of every block are matched as one
     * file's.
     *
     * @param Checked $checked
     *
     * @return Basis
     */
    private function basis(string $fileId, AdHocImportDryRunParameters $parameters, array $checked, User $user): array
    {
        $objects = $checked['objects'];
        $targetPath = $checked['targetPath'];
        $newObjectPath = $checked['newObjectFolder']->getRealFullPath();
        $path = $this->fileStore->localPath($user->getId(), $fileId, $checked['type']);
        $inspection = $this->fileInspector->inspect($path, $checked['type'], $parameters->toSettingsInput());
        if ($inspection->refusal !== null) {
            throw new InvalidArgumentException(sprintf('The file cannot be imported: %s', $inspection->refusal->value));
        }
        $columns = array_column($inspection->columns, 'label', 'dataIndex');
        $this->assertColumn($columns, $objects['matchColumn']);

        try {
            $matcher = $this->rowMatcherFactory->create(new MatchingConfiguration(
                $objects['classId'],
                $objects['matchColumn'],
                $targetPath,
                $objects['matchBy'] === AdHocImportDryRunParameters::MATCH_BY_FIELD ? $objects['matchField'] : null,
                $objects['matchLanguage'] ?? '',
                $newObjectPath === $targetPath ? null : $newObjectPath,
                $objects['matchBy'] === AdHocImportDryRunParameters::MATCH_BY_NONE,
                $objects['publishNew']
            ));
        } catch (InvalidConfigurationException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), $exception);
        }

        $targets = [];
        foreach ($this->mappingSuggestionService->loadTargets($objects['classId']) as $target) {
            $targets[$target['key']] = $target;
        }

        return [
            'type' => $checked['type'],
            'path' => $path,
            'inspection' => $inspection,
            'columns' => $columns,
            'matcher' => $matcher,
            'targets' => $targets,
            'parameters' => $parameters,
            'checked' => $checked,
            'user' => $user,
        ];
    }

    /**
     * @param Basis $basis
     * @param list<array<int|string, mixed>> $rows
     * @param int $offset the position of the first of the rows among the file's
     */
    private function planOf(array $basis, array $rows, int $offset): ImportPlan
    {
        $checked = $basis['checked'];
        $objects = $checked['objects'];
        $configuration = $checked['configuration'];
        $parameters = $basis['parameters'];
        $columns = $basis['columns'];
        $user = $basis['user'];
        $writers = $configuration === null
            ? $this->columnWriters(
                $parameters->getColumns(),
                $columns,
                $basis['targets'],
                $objects['classId'],
                $rows,
                $user
            )
            : $this->configurationWriters(
                $configuration['mapping'],
                $parameters->getConfigurationColumns(),
                $columns,
                $basis['targets'],
                $objects['classId'],
                $user
            );
        $firstRowNumber = $this->firstRowNumber($basis['inspection']) + $offset;

        return new ImportPlan(
            new DryRunPlan(
                $rows,
                $firstRowNumber,
                $basis['matcher'],
                $writers,
                $this->shown($writers, $objects),
                $this->matchFieldLabel($objects, $basis['targets'], $user),
                $checked['targetPath'],
                $checked['newObjectFolder']->getRealFullPath(),
                $user,
                $this->matchLanguage($objects)
            ),
            $rows,
            $firstRowNumber,
            $columns,
            $columns[$objects['matchColumn']],
            $checked['newObjectFolder']->getId() ?? 0,
            $configuration
        );
    }

    public function skippedRows(string $fileId, string $errorMode): iterable
    {
        if (!in_array($errorMode, [self::SKIP_ROWS, self::WITHOUT_INVALID_VALUES], true)) {
            throw new InvalidArgumentException(sprintf('Unknown error mode %s', $errorMode));
        }
        $user = $this->resolveCurrentUser();
        $lines = $this->fileStore->skippedRows($user->getId(), $fileId);
        $head = $lines?->current();
        if (!is_array($head['columns'] ?? null)) {
            throw new NotFoundHttpException(sprintf('No finished check of file %s found', $fileId));
        }

        return $this->skippedLines($lines, $head['columns'], $errorMode, $user);
    }

    /**
     * @param Generator<int, array<mixed>> $lines the columns first, which were read
     * @param array<mixed> $columns
     *
     * @return Generator<int, list<int|string|null>>
     */
    private function skippedLines(Generator $lines, array $columns, string $errorMode, User $user): Generator
    {
        yield [
            $this->messages->columnName('row', $user),
            ...array_map(SpreadsheetCell::safe(...), array_map(strval(...), $columns)),
            $this->messages->columnName('error', $user),
        ];
        for ($lines->next(); $lines->valid(); $lines->next()) {
            $row = $lines->current();
            $importsWithout = ($row['importsWithoutInvalidValues'] ?? false) === true;
            if ($errorMode === self::WITHOUT_INVALID_VALUES && $importsWithout) {
                continue;
            }

            yield [
                (int) ($row['row'] ?? 0),
                ...array_map(SpreadsheetCell::safe(...), array_map(strval(...), (array) ($row['values'] ?? []))),
                SpreadsheetCell::safe((string) ($row['error'] ?? '')),
            ];
        }
    }

    /**
     * @return Objects
     */
    private function objectsOf(AdHocImportDryRunParameters $parameters): array
    {
        $matchField = $parameters->getMatchField();
        if ($parameters->getMatchBy() === AdHocImportDryRunParameters::MATCH_BY_FIELD
            && ($matchField === null || $matchField === '')
        ) {
            throw new InvalidArgumentException('Matching by a field needs the field.');
        }

        return [
            'classId' => $parameters->getClassId(),
            'matchBy' => $parameters->getMatchBy(),
            'matchField' => $parameters->getMatchField(),
            'matchLanguage' => $parameters->getMatchLanguage(),
            'matchColumn' => $parameters->getMatchColumn(),
            'newObjectsFolder' => $parameters->getNewObjectsFolder(),
            'publishNew' => $parameters->getPublishNewObjects(),
        ];
    }

    /**
     * A configuration's class, match and folder replace those of the file step; its match column is found in the
     * file as the caller found it. One that matches nothing keys new objects by the file step's column.
     *
     * @param array{
     *     classId: string|null,
     *     matchBy: string|null,
     *     matchField: string|null,
     *     matchLanguage: string|null,
     *     matchColumn: string|null,
     *     newObjectsFolder: string|null
     * } $configuration
     *
     * @return Objects
     */
    private function objectsOfConfiguration(array $configuration, AdHocImportDryRunParameters $parameters): array
    {
        $matchColumn = $configuration['matchBy'] === AdHocImportDryRunParameters::MATCH_BY_NONE
            ? $parameters->getMatchColumn()
            : $parameters->getConfigurationColumns()[$configuration['matchColumn'] ?? ''] ?? null;
        if (!is_string($matchColumn) || $configuration['classId'] === null || $configuration['matchBy'] === null) {
            throw new InvalidArgumentException('The file lacks the column the configuration matches by.');
        }

        return [
            'classId' => $configuration['classId'],
            'matchBy' => $configuration['matchBy'],
            'matchField' => $configuration['matchField'],
            'matchLanguage' => $configuration['matchLanguage'],
            'matchColumn' => $matchColumn,
            'newObjectsFolder' => $configuration['newObjectsFolder'],
            // whether new objects are published is the file step's choice, whatever the configuration publishes
            'publishNew' => $parameters->getPublishNewObjects(),
        ];
    }

    /**
     * @param User|null $user the user who must be allowed to create there; null for a run, which checks every object
     *
     * @throws NotFoundHttpException|ForbiddenException
     */
    /**
     * The language a localized field finds the rows' objects by; null when the match reads no language.
     *
     * @param Objects $objects
     */
    private function matchLanguage(array $objects): ?string
    {
        $language = $objects['matchLanguage'] ?? '';
        if (
            $objects['matchBy'] !== AdHocImportDryRunParameters::MATCH_BY_FIELD
            || $objects['matchField'] === null
            || $language === ''
        ) {
            return null;
        }
        // an object brick attribute cannot be matched in a language
        $localized = ClassDefinition::getById($objects['classId'])?->getFieldDefinition('localizedfields');

        return $localized instanceof Localizedfields && $localized->getFieldDefinition($objects['matchField']) !== null
            ? $language
            : null;
    }

    /**
     * Whether a key matched in a language the user may not view would tell its value; the rows refuse an object with
     * a stricter workspace below.
     */
    private function assertMayMatchIn(?string $language, User $user, Folder ...$folders): void
    {
        foreach ($language === null ? [] : $folders as $folder) {
            if (!LanguageRights::toView($folder, $user)->allows($language)) {
                throw new ForbiddenException(sprintf(
                    'Access denied to language %s in data object folder %s',
                    $language,
                    $folder->getRealFullPath()
                ));
            }
        }
    }

    private function newObjectFolder(?string $folderPath, Folder $targetFolder, ?User $user): Folder
    {
        if ($folderPath === null || $folderPath === '') {
            return $targetFolder;
        }

        $folder = $this->dataObjectResolver->getByPath($folderPath);
        if (!$folder instanceof Folder) {
            throw new NotFoundHttpException(sprintf('Data object folder %s not found', $folderPath));
        }
        if ($user !== null && !$folder->isAllowed('create', $user)) {
            throw new ForbiddenException(sprintf('Access denied to data object folder %s', $folderPath));
        }

        return $folder;
    }

    /**
     * @param array<int|string, string> $columns label per data index
     */
    private function assertColumn(array $columns, mixed $column): void
    {
        if (!is_string($column) || !array_key_exists($column, $columns)) {
            throw new InvalidArgumentException(sprintf(
                'The file has no column %s.',
                is_scalar($column) ? (string) $column : get_debug_type($column)
            ));
        }
    }

    /**
     * @param list<mixed> $mapped
     * @param array<int|string, string> $columns
     * @param array<string, Target> $targets
     * @param list<array<int|string, mixed>> $rows
     *
     * @return list<FieldWriter>
     */
    private function columnWriters(
        array $mapped,
        array $columns,
        array $targets,
        string $classId,
        array $rows,
        User $user
    ): array {
        $accepted = $this->transformationChain->acceptedTypes($classId);
        $writers = [];
        $taken = [];
        foreach ($mapped as $position => $entry) {
            $entry = is_array($entry) ? $entry : [];
            $column = $entry['column'] ?? null;
            $this->assertColumn($columns, $column);
            [$field, $fieldAccepts] = $this->mappedField($entry, $targets, $accepted, $classId);

            $key = json_encode([$field->key, $field->language, $field->storeKey?->id()]);
            if (isset($taken[$key])) {
                throw new InvalidArgumentException(sprintf('Two columns go into field %s.', $field->label));
            }
            $taken[$key] = true;

            $steps = $this->steps($entry['transformationPipeline'] ?? []);
            $this->assertLoadSteps($steps, $field, $classId, $user);

            $values = array_map(
                static fn (array $row): ?string => is_scalar($row[$column] ?? null) ? (string) $row[$column] : null,
                $rows
            );
            // a store key of a type no transformation leads to: the picker offers it, its values do not fit
            $converted = $field->storeKey !== null && $fieldAccepts === []
                ? ConvertedColumn::unwritable($values)
                : $this->convertedColumn($values, $steps, $fieldAccepts, $user);
            if ($converted === null) {
                throw new InvalidArgumentException(sprintf(
                    'Column %d does not fit field %s with its transformations.',
                    $position + 1,
                    $field->key
                ));
            }

            $writers[] = new ColumnWriter($field, $column, $converted, storeTarget: $this->storeTarget);
        }

        return $writers;
    }

    /**
     * @param array<mixed> $entry
     * @param array<string, Target> $targets
     * @param array<string, list<string>> $accepted
     *
     * @return array{ImportField, list<string>}
     */
    private function mappedField(array $entry, array $targets, array $accepted, string $classId): array
    {
        if (($entry['key'] ?? null) !== null) {
            return $this->storeField($entry['field'] ?? null, $entry['key'], $entry['language'] ?? null, $classId);
        }
        $field = $this->field($entry['field'] ?? null, $entry['language'] ?? null, $targets);

        return [$field, $accepted[(string) $field->key] ?? []];
    }

    /**
     * A run plans its blocks here as well: no way past the check of an object found by a field.
     *
     * @param list<array{type: string, settings: array<string, string>}> $steps
     */
    private function assertLoadSteps(array $steps, ImportField $field, string $classId, User $user): void
    {
        LoadByField::assertSteps(
            $steps,
            $field->storeKey === null ? LoadByField::target($classId, (string) $field->key) : null,
            $user,
            true
        );
    }

    /**
     * @return list<array{type: string, settings: array<string, string>}>
     */
    private function steps(mixed $pipeline): array
    {
        $steps = [];
        foreach (is_array($pipeline) ? array_values($pipeline) : [null] as $position => $step) {
            $steps[] = TransformationAllowList::step($step, $position + 1);
        }

        return $steps;
    }

    /**
     * @param list<string|null> $values
     * @param list<array{type: string, settings: array<string, string>}> $steps
     * @param list<string> $accepted
     */
    private function convertedColumn(array $values, array $steps, array $accepted, User $user): ?ConvertedColumn
    {
        try {
            return $this->transformationChain->convertColumn($values, $steps, $accepted, $user);
        } catch (InvalidConfigurationException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), $exception);
        }
    }

    /**
     * @param array<string, Target> $targets
     */
    private function field(mixed $key, mixed $language, array $targets): ImportField
    {
        $target = $this->target($key, $targets);

        $language = is_string($language) && $language !== '' ? $language : null;
        if ($target['localized'] !== ($language !== null)
            || ($language !== null && !Tool::isValidLanguage($language))
        ) {
            throw new InvalidArgumentException(sprintf('Field %s needs a valid language, and only it.', $key));
        }

        return new ImportField($target['key'], $language, $this->title($target));
    }

    /**
     * Only the fields a mapping is offered: a name outside them can reach any setter of the object, and a move or a
     * rename is not what the rights of the row were checked for.
     *
     * @param array<string, Target> $targets
     *
     * @return Target
     */
    private function target(mixed $key, array $targets): array
    {
        $target = is_string($key) && !in_array($key, AdHocImportMappingService::NO_MAPPING_TARGETS, true)
            ? $targets[$key] ?? null
            : null;
        if ($target === null) {
            throw $this->notImportable($key);
        }

        return $target;
    }

    private function notImportable(mixed $key): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'Field %s cannot be imported into.',
            is_scalar($key) ? (string) $key : get_debug_type($key)
        ));
    }

    /**
     * A key of one of the class's classification stores, and the result types it takes by its own type.
     *
     * @return array{ImportField, list<string>}
     */
    private function storeField(mixed $fieldName, mixed $keyId, mixed $language, string $classId): array
    {
        $store = is_string($fieldName) ? ClassDefinition::getById($classId)?->getFieldDefinition($fieldName) : null;
        if (!$store instanceof Classificationstore) {
            throw new InvalidArgumentException(sprintf(
                'Field %s is no classification store.',
                is_scalar($fieldName) ? (string) $fieldName : get_debug_type($fieldName)
            ));
        }

        $storeKey = StoreKey::fromId($keyId);
        $relation = $storeKey === null
            ? null
            : KeyGroupRelation::getByGroupAndKeyId($storeKey->groupId, $storeKey->keyId);
        $group = $relation === null ? null : GroupConfig::getById($relation->getGroupId());
        if ($storeKey === null || $relation === null || $group?->getStoreId() !== $store->getStoreId()) {
            throw new InvalidArgumentException(sprintf(
                'Key %s is no key of classification store %s.',
                is_scalar($keyId) ? (string) $keyId : get_debug_type($keyId),
                $fieldName
            ));
        }

        // a localized store takes its default values without a language
        $language = is_string($language) && $language !== '' ? $language : null;
        if ($language !== null && (!$store->isLocalized() || !Tool::isValidLanguage($language))) {
            throw new InvalidArgumentException(sprintf('Field %s needs a valid language, and only it.', $fieldName));
        }

        return [
            new ImportField($fieldName, $language, $group->getName() . ' › ' . $relation->getName(), $storeKey),
            $this->transformationChain->acceptedTypesOf($relation->getType()),
        ];
    }

    /**
     * The configuration's items with the file's columns; an item reading none of them imports nothing.
     *
     * @param array<int|string, mixed> $mapping
     * @param array<mixed> $fileColumns per column the configuration reads, the file's data index
     * @param array<int|string, string> $columns
     * @param array<string, Target> $targets
     *
     * @return list<FieldWriter>
     */
    private function configurationWriters(
        array $mapping,
        array $fileColumns,
        array $columns,
        array $targets,
        string $classId,
        User $user
    ): array {
        foreach ($fileColumns as $fileColumn) {
            $this->assertColumn($columns, $fileColumn);
        }

        $references = new UserReferenceVisibility($user);
        $writers = [];
        foreach ($mapping as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $item = $this->withWrittenLanguage($item, $classId);
            $read = $this->readColumns($item['dataSourceIndex'] ?? [], $fileColumns);
            $found = array_values(array_filter($read, static fn (?string $column): bool => $column !== null));
            if ($found === []) {
                continue;
            }
            $item['dataSourceIndex'] = array_map(
                static fn (?string $column): string => $column ?? self::MISSING_COLUMN,
                $read
            );

            try {
                $prepared = $this->mappingApplier->prepare([$index => $item]);
            } catch (InvalidConfigurationException $exception) {
                throw new InvalidArgumentException($exception->getMessage(), $exception);
            }

            $writers[] = new ConfigurationItemWriter(
                $this->configurationField($item, $targets, $classId),
                $prepared,
                $found,
                $references
            );
        }

        return $writers;
    }

    /**
     * A localized field without a language is written in whatever locale the process has: named here, the rights of
     * the row are checked for the language that is written.
     *
     * @param array<mixed> $item
     *
     * @return array<mixed>
     */
    private function withWrittenLanguage(array $item, string $classId): array
    {
        $settings = is_array($item['dataTarget'] ?? null) ? $item['dataTarget']['settings'] ?? null : null;
        if (!is_array($settings)
            || !is_string($settings['fieldName'] ?? null)
            || !in_array($settings['language'] ?? null, [null, ''], true)
            || !$this->isLocalized($settings['fieldName'], $classId)
        ) {
            return $item;
        }
        $item['dataTarget']['settings']['language'] = Tool::getDefaultLanguage();

        return $item;
    }

    private function isLocalized(string $fieldName, string $classId): bool
    {
        // a field of an object brick is named container.brick.field
        $parts = explode('.', $fieldName);
        $definition = count($parts) === 3
            ? ObjectbrickDefinition::getByKey($parts[1])
            : ClassDefinition::getById($classId);
        $localizedFields = $definition?->getFieldDefinition('localizedfields');

        return $localizedFields instanceof Localizedfields
            && $localizedFields->getFieldDefinition($parts[count($parts) - 1]) !== null;
    }

    /**
     * Per source the item reads, the file's column; null where the file lacks it.
     *
     * @param array<mixed> $fileColumns
     *
     * @return list<string|null>
     */
    private function readColumns(mixed $sources, array $fileColumns): array
    {
        $read = [];
        foreach ((array) $sources as $source) {
            $column = is_scalar($source) ? $fileColumns[(string) $source] ?? null : null;
            $read[] = is_string($column) ? $column : null;
        }

        return $read;
    }

    /**
     * @param array<mixed> $item
     * @param array<string, Target> $targets
     */
    private function configurationField(array $item, array $targets, string $classId): ImportField
    {
        $target = is_array($item['dataTarget'] ?? null) ? $item['dataTarget'] : [];
        $settings = is_array($target['settings'] ?? null) ? $target['settings'] : [];
        $fieldName = is_string($settings['fieldName'] ?? null) ? $settings['fieldName'] : null;
        $label = is_string($item['label'] ?? null) && $item['label'] !== '' ? $item['label'] : (string) $fieldName;

        $language = is_string($settings['language'] ?? null) && $settings['language'] !== ''
            ? $settings['language']
            : null;
        $storeLanguage = $language === self::STORE_DEFAULT_LANGUAGE ? null : $language;

        if (($target['type'] ?? null) === self::STORE_TARGET) {
            return $this->storeField($fieldName, $settings['keyId'] ?? null, $storeLanguage, $classId)[0];
        }

        // the preview cannot read such a field, but the language it writes is still subject to the user's rights
        if (($target['type'] ?? null) !== self::DIRECT_TARGET || $fieldName === null) {
            // the relation target writes key and path as the direct one does
            if (in_array($fieldName, AdHocImportMappingService::NO_MAPPING_TARGETS, true)) {
                throw $this->notImportable($fieldName);
            }

            return new ImportField(null, $storeLanguage, $label);
        }

        return new ImportField($fieldName, $language, $this->title($this->target($fieldName, $targets)));
    }

    /**
     * The fields the preview shows: all but the one matched by, whose value the row's match value is.
     *
     * @param list<FieldWriter> $writers
     * @param Objects $objects
     *
     * @return list<int>
     */
    private function shown(array $writers, array $objects): array
    {
        $shown = [];
        foreach ($writers as $position => $writer) {
            $field = $writer->field();
            $isMatchField = $objects['matchBy'] === AdHocImportDryRunParameters::MATCH_BY_FIELD
                && $field->key === $objects['matchField']
                && ($field->language ?? '') === ($objects['matchLanguage'] ?? '');
            if (!$isMatchField) {
                $shown[] = $position;
            }
        }

        return $shown;
    }

    /**
     * @param Objects $objects
     * @param array<string, Target> $targets
     */
    private function matchFieldLabel(array $objects, array $targets, User $user): string
    {
        if ($objects['matchBy'] === AdHocImportDryRunParameters::MATCH_BY_NONE) {
            return $this->messages->keyLabel($user);
        }
        if ($objects['matchBy'] !== AdHocImportDryRunParameters::MATCH_BY_FIELD) {
            return $this->messages->objectIdLabel($user);
        }

        $field = (string) $objects['matchField'];
        if ($field === RowMatcherFactory::KEY) {
            return $this->messages->keyLabel($user);
        }

        return isset($targets[$field]) ? $this->title($targets[$field]) : $field;
    }

    /**
     * The field's title as the class gives it; a class attribute's title ends in its key.
     *
     * @param Target $target
     */
    private function title(array $target): string
    {
        $keySuffix = ' [' . $target['key'] . ']';
        $title = str_ends_with($target['title'], $keySuffix)
            ? substr($target['title'], 0, -strlen($keySuffix))
            : $target['title'];

        return $title === '' ? $target['key'] : $title;
    }

    private function firstRowNumber(FileInspection $inspection): int
    {
        return $inspection->settings['hasHeaderRow'] ? 2 : 1;
    }

    /**
     * Keeps the check for a run to start from, and the rows it would skip for download, as a check in the background
     * does.
     *
     * @param list<DryRunRow> $results
     */
    private function record(User $user, string $fileId, string $fingerprint, ImportPlan $plan, array $results): void
    {
        $record = CheckRecord::running(Uuid::v4()->toRfc4122(), $fingerprint);
        if (!$this->fileStore->startCheck($user->getId(), $fileId, $record)) {
            return;
        }

        $writer = new CheckResultWriter($this->temporaryPath(), $this->temporaryPath());
        $skipped = $this->temporaryPath();

        try {
            $writer->add($plan, $results);
            $writer->writeSkippedRows($plan->columns, $skipped);
            $this->fileStore->finishCheck(
                $user->getId(),
                $fileId,
                $record->done($writer->summary($plan)),
                $writer->rowsPath,
                $skipped
            );
        } finally {
            $writer->close();
            @unlink($writer->rowsPath);
            @unlink($writer->skippedPath);
            @unlink($skipped);
        }
    }

    private function temporaryPath(): string
    {
        return (string) tempnam(sys_get_temp_dir(), 'ad-hoc-check-');
    }
}

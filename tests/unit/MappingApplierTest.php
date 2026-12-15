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

namespace Pimcore\Bundle\DataImporterBundle\Tests;

use Codeception\Test\Unit;
use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Bundle\DataImporterBundle\Cleanup\CleanupStrategyFactory;
use Pimcore\Bundle\DataImporterBundle\Event\DataObject\PostSaveEvent;
use Pimcore\Bundle\DataImporterBundle\Event\DataObject\PreSaveEvent;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidInputException;
use Pimcore\Bundle\DataImporterBundle\Exception\MappingApplicationException;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplier;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingIssue;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceLoadStrategy;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceLookupInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceQuery;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceType;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceVisibilityInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfigurationFactory;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadAsset;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadDataObject;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\ObjectField;
use Pimcore\Bundle\DataImporterBundle\Mapping\WritesElementsInterface;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportProcessingService;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportStopper;
use Pimcore\Bundle\DataImporterBundle\Queue\QueueService;
use Pimcore\Bundle\DataImporterBundle\Resolver\ResolverFactory;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\HttpStreamStub;
use Pimcore\Bundle\DataImporterBundle\Tool\DataObjectLoader;
use Pimcore\Event\DataObjectEvents;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Tool\SettingsStore;
use Pimcore\Tests\Support\Util\TestHelper;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class MappingApplierTest extends Unit
{
    private const CLASS_NAME = 'ApplyMappingTarget';

    private const NEW_NAME = 'new name';

    private const LOOKUP_FAILED = 'lookup failed';

    private const DATA_HUB_SCOPE = 'pimcore_data_hub';

    private const NEW_TITLE = 'new title';

    private const ASSET_FOLDER = '/apply-mapping-assets';

    private const MISSING_PATH = '/does-not-exist';

    private const BROKEN_ITEM = 'Broken item';

    private const MISSING_OBJECT = 'Could not load data object by path `' . self::MISSING_PATH . '`';

    /**
     * @var \Pimcore\Bundle\DataImporterBundle\Tests\UnitTester
     */
    protected $tester;

    private ClassDefinition $class;

    // unique per test, Data Hub caches configurations for the process
    private ?string $configName = null;

    protected function _before(): void
    {
        $this->class = ClassDefinition::getByName(self::CLASS_NAME) ?? $this->createClass();
    }

    protected function _after(): void
    {
        if ($this->configName !== null) {
            SettingsStore::delete($this->configName, self::DATA_HUB_SCOPE);
        }
        TestHelper::cleanUp();
    }

    public function testAppliesTheMappingWithoutSaving(): void
    {
        $object = $this->createObject('existing', ['name' => 'old name']);
        $modificationDate = $object->getModificationDate();
        $versionCount = $this->countVersions($object);

        $events = $this->recordEvents([
            PreSaveEvent::class,
            PostSaveEvent::class,
            DataObjectEvents::PRE_UPDATE,
            DataObjectEvents::POST_UPDATE,
        ]);

        $copy = $this->loadDetached($object);
        $this->applier()->prepare([
            $this->directItem('name', 'name', [['type' => 'trim', 'settings' => ['mode' => 'both']]]),
            $this->directItem('title', 'title'),
        ])->apply($copy, ['name' => '  new name  ', 'title' => self::NEW_TITLE]);

        $this->assertSame(self::NEW_NAME, $copy->get('name'));
        $this->assertSame(self::NEW_TITLE, $copy->get('title'));

        $stored = $this->loadDetached($object);
        $this->assertSame('old name', $stored->get('name'));
        $this->assertNull($stored->get('title'));
        $this->assertSame($modificationDate, $stored->getModificationDate());
        $this->assertSame($versionCount, $this->countVersions($object));
        $this->assertSame([], $events->getArrayCopy());
    }

    /**
     * Same mapping and row through the queue of a stored configuration and through the applier.
     */
    public function testMatchesTheImportForTheSameMappingAndRow(): void
    {
        $values = ['name' => 'kept name', 'description' => 'kept description'];
        $imported = $this->createObject('imported', $values);
        $applied = $this->createObject('applied', $values);

        $mapping = [
            $this->directItem('name', 'name', [], ['writeIfTargetIsNotEmpty' => false]),
            $this->directItem('description', 'description', [], ['writeIfSourceIsEmpty' => false]),
            $this->directItem('title', 'title'),
        ];
        $row = ['name' => self::NEW_NAME, 'description' => '', 'title' => self::NEW_TITLE];

        $this->import($mapping, $imported, $row);

        $copy = $this->loadDetached($applied);
        $this->applier()->prepare($mapping)->apply($copy, $row);

        $imported = $this->loadDetached($imported);
        $expectedValues = ['name' => 'kept name', 'description' => 'kept description', 'title' => self::NEW_TITLE];
        foreach ($expectedValues as $field => $expected) {
            $this->assertSame($expected, $imported->get($field), 'import: ' . $field);
            $this->assertSame($imported->get($field), $copy->get($field), 'applied: ' . $field);
        }
    }

    public function testReferenceLookupReplacesTheOperatorsOwnLookup(): void
    {
        $existing = $this->createObject('referenced');
        $placeholder = $this->newObject('placeholder');
        $placeholder->setId(-1);
        $lookup = $this->lookup(fn (): ?ElementInterface => $placeholder);

        $copy = $this->newObject('target');
        $row = ['ref' => ' ' . $existing->getFullPath() . ' '];
        $this->applier()->prepare([$this->loadDataObjectItem()])->apply($copy, $row, $lookup);

        $this->assertSame($placeholder, $copy->get('related'));
        $this->assertCount(1, $lookup->queries);
        $query = $lookup->queries[0];
        $this->assertSame(ReferenceType::DataObject, $query->type);
        $this->assertSame(ReferenceLoadStrategy::Path, $query->loadStrategy);
        $this->assertSame($existing->getFullPath(), $query->key);
    }

    public function testOperatorsOwnLookupIsUsedWithoutHookOrWhenTheHookFindsNothing(): void
    {
        $existing = $this->createObject('referenced');
        $row = ['ref' => $existing->getFullPath()];
        $prepared = $this->applier()->prepare([$this->loadDataObjectItem()]);

        $withoutHook = $this->newObject('without-hook');
        $prepared->apply($withoutHook, $row);
        $this->assertSame($existing->getId(), $withoutHook->get('related')?->getId());

        $lookup = $this->lookup(fn (): ?ElementInterface => null);
        $hookFindsNothing = $this->newObject('hook-finds-nothing');
        $prepared->apply($hookFindsNothing, $row, $lookup);
        $this->assertSame($existing->getId(), $hookFindsNothing->get('related')?->getId());
        $this->assertCount(1, $lookup->queries);
    }

    public function testReferenceLookupResolvesAssets(): void
    {
        $placeholder = new Asset\Image();
        $placeholder->setId(-2);
        $lookup = $this->lookup(fn (): ?ElementInterface => $placeholder);

        $copy = $this->newObject('target');
        $this->applier()->prepare([[
            'label' => 'file',
            'dataSourceIndex' => ['file'],
            'transformationPipeline' => [['type' => 'loadAsset', 'settings' => ['loadStrategy' => 'id']]],
            'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'file']],
        ]])->apply($copy, ['file' => '123'], $lookup);

        $this->assertSame($placeholder, $copy->get('file'));
        $this->assertSame(ReferenceType::Asset, $lookup->queries[0]->type);
        $this->assertSame(ReferenceLoadStrategy::Id, $lookup->queries[0]->loadStrategy);
        $this->assertSame('123', $lookup->queries[0]->key);
    }

    public function testReferenceLookupIsClearedAfterARunThatThrows(): void
    {
        $existing = $this->createObject('referenced');
        $failing = $this->lookup(function (): ?ElementInterface {
            throw new \UnexpectedValueException(self::LOOKUP_FAILED);
        });
        $prepared = $this->applier()->prepare([$this->loadDataObjectItem()]);

        try {
            $prepared->apply($this->newObject('target'), ['ref' => $existing->getFullPath()], $failing);
            $this->fail('The lookup exception was swallowed.');
        } catch (MappingApplicationException $exception) {
            $this->assertSame(0, $exception->getItemIndex());
            $this->assertSame('related', $exception->getItemLabel());
            $this->assertStringContainsString(self::LOOKUP_FAILED, $exception->getMessage());
            $this->assertInstanceOf(\UnexpectedValueException::class, $exception->getPrevious());
        }

        $scope = $this->tester->grabService(MappingApplicationScope::class);
        $this->assertFalse($scope->isActive());
        $this->assertNull($scope->getReferenceLookup());

        $afterwards = $this->newObject('afterwards');
        $prepared->apply($afterwards, ['ref' => $existing->getFullPath()]);
        $this->assertSame($existing->getId(), $afterwards->get('related')?->getId());
        $this->assertCount(1, $failing->queries);
    }

    public function testFailureNamesTheMappingItem(): void
    {
        $prepared = $this->applier()->prepare([
            $this->directItem('name', 'name'),
            $this->directItem('missing', 'doesNotExist', [], ['writeIfTargetIsNotEmpty' => false], self::BROKEN_ITEM),
        ]);

        $this->expectException(MappingApplicationException::class);
        $this->expectExceptionMessage('Mapping item 1 (`Broken item`) failed');

        $prepared->apply($this->newObject('target'), ['name' => 'a', 'missing' => 'b']);
    }

    public function testFailureKeepsTheWarningsUpToTheFailingItem(): void
    {
        $loadByPath = [['type' => 'loadDataObject', 'settings' => ['loadStrategy' => 'path']]];
        $prepared = $this->applier()->prepare([
            $this->loadDataObjectItem(),
            $this->directItem(
                'ref',
                'doesNotExist',
                $loadByPath,
                ['writeIfTargetIsNotEmpty' => false],
                self::BROKEN_ITEM
            ),
        ]);

        try {
            $prepared->apply($this->newObject('target'), ['ref' => self::MISSING_PATH]);
            $this->fail('apply() did not throw');
        } catch (MappingApplicationException $exception) {
            $warnings = array_map(
                static fn (MappingIssue $issue): array => [$issue->itemIndex, $issue->itemLabel, $issue->message],
                $exception->getWarnings()
            );
            $this->assertSame(
                [[0, 'related', self::MISSING_OBJECT], [1, self::BROKEN_ITEM, self::MISSING_OBJECT]],
                $warnings
            );
        }
    }

    public function testWritingOperatorIsListedAndRefused(): void
    {
        $mapping = [
            $this->directItem('name', 'name'),
            $this->importAssetItem(),
            [
                'label' => 'loaded file',
                'dataSourceIndex' => ['file'],
                'transformationPipeline' => [['type' => 'loadAsset', 'settings' => ['loadStrategy' => 'path']]],
                'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'file']],
            ],
        ];

        $issues = $this->applier()->lint($mapping);
        $this->assertCount(1, $issues);
        $this->assertSame(1, $issues[0]->itemIndex);
        $this->assertSame('file', $issues[0]->itemLabel);
        $this->assertStringContainsString('`importAsset`', $issues[0]->message);

        $this->assertSame([], $this->applier()->lint([$this->directItem('name', 'name')]));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('importAsset');
        $this->applier()->prepare($mapping);
    }

    public function testWritesWhileApplyingAreRefused(): void
    {
        $object = $this->createObject('existing', ['name' => 'stored name']);
        $refusedFolder = self::ASSET_FOLDER . '/refused';
        // stand in for any code without WritesElementsInterface that writes while the mapping runs
        $writes = [
            'update' => static fn (Concrete $copy) => $copy->save(),
            'add' => static fn () => Asset\Service::createFolderByPath($refusedFolder),
            'delete' => static fn (Concrete $copy) => $copy->delete(),
        ];

        foreach ($writes as $write => $callback) {
            $copy = $this->loadDetached($object);
            $writingLookup = $this->lookup(static function () use ($callback, $copy): ?ElementInterface {
                $callback($copy);

                return null;
            });

            try {
                $this->applier()
                    ->prepare([$this->directItem('name', 'name'), $this->loadDataObjectItem()])
                    ->apply($copy, ['name' => self::NEW_NAME, 'ref' => self::MISSING_PATH], $writingLookup);
                $this->fail($write . ' was not refused');
            } catch (MappingApplicationException $exception) {
                $this->assertInstanceOf(\LogicException::class, $exception->getPrevious(), $write);
                $this->assertStringContainsString(WritesElementsInterface::class, $exception->getMessage());
            }
        }

        $this->assertSame('stored name', $this->loadDetached($object)->get('name'));
        $this->assertNull(Asset::getByPath($refusedFolder));
    }

    public function testLookupResultOfTheWrongTypeIsRefused(): void
    {
        $lookup = $this->lookup(static fn (): ElementInterface => new Asset());

        try {
            $this->applier()
                ->prepare([$this->loadDataObjectItem()])
                ->apply($this->newObject('target'), ['ref' => self::MISSING_PATH], $lookup);
            $this->fail('apply() accepted an asset for a data object reference');
        } catch (MappingApplicationException $exception) {
            $this->assertInstanceOf(\UnexpectedValueException::class, $exception->getPrevious());
            $this->assertStringContainsString('returned ' . Asset::class, $exception->getMessage());
        }
    }

    public function testAttributeStrategyLoadsByExactAndPartialMatch(): void
    {
        $name = uniqid('attribute-');
        $referenced = $this->createObject('referenced', ['name' => $name]);

        foreach ([[$name, []], [substr($name, 2), ['partialMatch' => true]]] as [$value, $settings]) {
            $copy = $this->newObject('target');
            $issues = $this->applier()
                ->prepare([$this->loadDataObjectItem($settings + $this->attributeSettings())])
                ->apply($copy, ['ref' => $value]);

            $this->assertSame([], $issues);
            $this->assertSame($referenced->getId(), $copy->get('related')?->getId());
        }
    }

    public function testAttributeStrategyMissNamesTheSearch(): void
    {
        $issues = $this->applier()
            ->prepare([$this->loadDataObjectItem(['partialMatch' => true] + $this->attributeSettings())])
            ->apply($this->newObject('target'), ['ref' => 'nothing-like-this']);

        $this->assertSame(
            ['Could not load data object by attribute partially `name` (class `' . self::CLASS_NAME
                . '`, value `%nothing-like-this%`)'],
            array_map(static fn (MappingIssue $issue): string => $issue->message, $issues)
        );
    }

    public function testAttributeStrategyWithAnUnknownClassIsRefused(): void
    {
        $prepared = $this->applier()->prepare([
            $this->loadDataObjectItem(['attributeDataObjectClassId' => 'does-not-exist'] + $this->attributeSettings()),
        ]);

        $this->expectException(MappingApplicationException::class);
        $this->expectExceptionMessage('Class `does-not-exist` not found.');

        $prepared->apply($this->newObject('target'), ['ref' => 'anything']);
    }

    public function testIdStrategyLoadsTheObjectAndEmptyValuesAreSkipped(): void
    {
        $referenced = $this->createObject('referenced');
        $byId = $this->applier()->prepare([
            $this->loadDataObjectItem(['loadStrategy' => ReferenceLoadStrategy::Id->value]),
        ]);

        $copy = $this->newObject('target');
        $this->assertSame([], $byId->apply($copy, ['ref' => ' ' . $referenced->getId() . ' ']));
        $this->assertSame($referenced->getId(), $copy->get('related')?->getId());

        $empty = $this->newObject('target');
        $this->assertSame([], $byId->apply($empty, ['ref' => '']));
        $this->assertNull($empty->get('related'));
    }

    public function testUnknownLoadStrategyIsRefused(): void
    {
        $prepared = $this->applier()->prepare([$this->loadDataObjectItem(['loadStrategy' => 'byMagic'])]);

        $this->expectException(MappingApplicationException::class);
        $this->expectExceptionMessage('Unknown load strategy');

        $prepared->apply($this->newObject('target'), ['ref' => 'anything']);
    }

    public function testLintListsInvalidItems(): void
    {
        $issues = $this->applier()->lint([
            [
                'label' => 'unknown',
                'dataSourceIndex' => ['a'],
                'transformationPipeline' => [['type' => 'doesNotExist']],
                'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'name']],
            ],
            ['label' => 'no target', 'dataSourceIndex' => ['a']],
        ]);

        $this->assertCount(2, $issues);
        $this->assertStringContainsString('doesNotExist', $issues[0]->message);
        $this->assertSame('no target', $issues[1]->itemLabel);
    }

    public function testImportWithImportAssetStillSavesTheAsset(): void
    {
        $object = $this->createObject('with-asset');

        // Import Asset only downloads http(s) URLs, so the file is served by a stubbed http wrapper
        stream_wrapper_unregister('http');
        stream_wrapper_register('http', HttpStreamStub::class);

        try {
            $this->import([$this->importAssetItem()], $object, ['file' => 'http://example.com/apply-mapping.txt']);
        } finally {
            stream_wrapper_restore('http');
        }

        $asset = $this->loadDetached($object)->get('file');
        $this->assertInstanceOf(Asset::class, $asset);
        $this->assertGreaterThan(0, $asset->getId());
        $this->assertSame(self::ASSET_FOLDER, $asset->getParent()?->getFullPath());
        $this->assertSame(HttpStreamStub::BODY, Asset::getById($asset->getId(), ['force' => true])?->getData());
    }

    public function testMissesAreReportedToTheCallerInsteadOfLogged(): void
    {
        $object = $this->createObject('existing', ['related' => $this->createObject('referenced')]);
        $copy = $this->loadDetached($object);
        $logged = $this->recordApplicationLog();

        $mapping = $this->applier()->prepare([
            $this->directItem('name', 'name'),
            $this->loadDataObjectItem(),
            $this->loadAssetItem(),
            [
                'label' => 'title',
                'dataSourceIndex' => ['ref'],
                'transformationPipeline' => [
                    ['type' => 'loadDataObject', 'settings' => ['loadStrategy' => 'path']],
                    ['type' => 'objectField', 'settings' => ['attribute' => 'name']],
                ],
                'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'title']],
            ],
        ]);
        $row = ['name' => self::NEW_NAME, 'ref' => self::MISSING_PATH, 'file' => self::MISSING_PATH];
        $issues = $mapping->apply($copy, $row);

        $expected = [
            [1, 'related', self::MISSING_OBJECT],
            [2, 'file', 'Could not load asset from `' . self::MISSING_PATH . '`'],
            [3, 'title', self::MISSING_OBJECT],
            [3, 'title', 'Receveid a non ElementInterface to process.'],
        ];
        $actual = array_map(
            static fn (MappingIssue $issue): array => [$issue->itemIndex, $issue->itemLabel, $issue->message],
            $issues
        );
        $this->assertSame($expected, $actual);
        // the default writeIfSourceIsEmpty writes the miss
        $this->assertNull($copy->get('related'));
        $this->assertSame([], $logged->getArrayCopy());
    }

    public function testAnElementTheLookupDoesNotAcceptCountsAsNotFound(): void
    {
        $scope = $this->tester->grabService(MappingApplicationScope::class);
        $logger = $this->createMock(ApplicationLogger::class);
        $objectFolder = DataObject\Service::createFolderByPath(self::ASSET_FOLDER);
        $assetFolder = Asset\Service::createFolderByPath(self::ASSET_FOLDER);

        $loadDataObject = new LoadDataObject($logger);
        $loadDataObject->setDataObjectLoader($this->tester->grabService(DataObjectLoader::class));
        $loadDataObject->setSettings(['loadStrategy' => 'path']);
        $loadAsset = new LoadAsset($logger);
        $loadAsset->setSettings(['loadStrategy' => 'path']);
        $objectField = new ObjectField($logger);
        $objectField->setSettings(['attribute' => 'parent']);
        foreach ([$loadDataObject, $loadAsset, $objectField] as $operator) {
            $operator->setMappingApplicationScope($scope);
        }

        $results = fn (bool $visible): array => $scope->run(
            $this->visibility($visible),
            static fn (): array => [
                $loadDataObject->process(self::ASSET_FOLDER),
                $loadAsset->process(self::ASSET_FOLDER),
                $objectField->process($objectFolder),
            ]
        );

        [$object, $asset, $parentPath] = $results(true);
        $this->assertSame($objectFolder->getId(), $object?->getId());
        $this->assertSame($assetFolder->getId(), $asset?->getId());
        $this->assertSame('/', $parentPath);
        $this->assertSame([null, null, null], $results(false));
    }

    /**
     * Imports run the operators outside of apply(), so they keep logging.
     */
    public function testOperatorsStillLogOutsideOfApply(): void
    {
        $messages = [];
        $applicationLogger = $this->createMock(ApplicationLogger::class);
        $applicationLogger->method('warning')->willReturnCallback(static function ($message) use (&$messages): void {
            $messages[] = (string) $message;
        });
        $scope = $this->tester->grabService(MappingApplicationScope::class);

        $loadDataObject = new LoadDataObject($applicationLogger);
        $loadDataObject->setDataObjectLoader($this->tester->grabService(DataObjectLoader::class));
        $loadAsset = new LoadAsset($applicationLogger);
        $objectField = new ObjectField($applicationLogger);
        foreach ([$loadDataObject, $loadAsset, $objectField] as $operator) {
            $operator->setMappingApplicationScope($scope);
            $operator->setSettings(['loadStrategy' => 'path']);
            $operator->process(self::MISSING_PATH);
        }

        $this->assertSame([
            self::MISSING_OBJECT . ' ',
            'Could not load asset from `' . self::MISSING_PATH . '` ',
            'Receveid a non ElementInterface to process. ',
        ], $messages);
    }

    public function testUnpublishedSettingIsRestoredWhenTheLookupThrows(): void
    {
        $previous = DataObject::getHideUnpublished();
        DataObject::setHideUnpublished(true);
        $failing = $this->lookup(function (): ?ElementInterface {
            throw new \UnexpectedValueException(self::LOOKUP_FAILED);
        });

        try {
            $this->applier()->prepare([$this->loadDataObjectItem(['loadUnpublished' => true])])
                ->apply($this->newObject('target'), ['ref' => '/pending'], $failing);
            $this->fail('The lookup exception was swallowed.');
        } catch (MappingApplicationException) {
            $this->assertTrue(DataObject::getHideUnpublished());
        } finally {
            DataObject::setHideUnpublished($previous);
        }
    }

    /**
     * Advanced relations keep only the id of a related element and load it again.
     */
    public function testAdvancedRelationRefusesAnElementItCannotLoad(): void
    {
        $placeholder = $this->newObject('placeholder');
        $placeholder->setId(-1);
        $lookup = $this->lookup(fn (): ?ElementInterface => $placeholder);

        foreach (['links', 'elements'] as $field) {
            foreach (['replace', 'merge'] as $mode) {
                try {
                    $this->applier()->prepare([$this->relationItem($field, $mode)])
                        ->apply($this->newObject('target'), ['ref' => '/pending'], $lookup);
                    $this->fail(sprintf('%s (%s) accepted an unsaved element.', $field, $mode));
                } catch (MappingApplicationException $exception) {
                    $this->assertInstanceOf(InvalidInputException::class, $exception->getPrevious(), $field);
                    $this->assertStringContainsString($placeholder->getKey(), $exception->getMessage());
                    $this->assertStringContainsString('saved', $exception->getMessage());
                }
            }
        }
    }

    public function testRelationsTakeSavedElementsAndPlaceholdersWithDistinctIds(): void
    {
        $existing = $this->createObject('referenced');
        $first = $this->newObject('first');
        $first->setId(-1);
        $second = $this->newObject('second');
        $second->setId(-2);
        $lookup = $this->lookup(fn (ReferenceQuery $query): ?ElementInterface => match ($query->key) {
            '/first' => $first,
            '/second' => $second,
            default => null,
        });

        $copy = $this->newObject('target');
        $this->applier()->prepare([$this->relationItem('links', 'merge')])
            ->apply($copy, ['ref' => $existing->getFullPath()], $lookup);
        $this->applier()->prepare([$this->relationItem('plainLinks', 'merge')])
            ->apply($copy, ['ref' => $existing->getFullPath() . ',/first,/second'], $lookup);

        $linkIds = array_map(
            static fn (DataObject\Data\ObjectMetadata $link): ?int => $link->getObject()?->getId(),
            $copy->get('links')
        );
        $plainLinkIds = array_map(static fn (Concrete $link): ?int => $link->getId(), $copy->get('plainLinks'));
        $this->assertSame([$existing->getId()], $linkIds);
        $this->assertSame([$existing->getId(), -1, -2], $plainLinkIds);
    }

    private function applier(): MappingApplier
    {
        return $this->tester->grabService(MappingApplier::class);
    }

    private function import(array $mapping, Concrete $object, array $row): void
    {
        $this->configName = uniqid('apply-mapping-test-');
        // seeded like Data Hub stores it; saving a Configuration needs the Data Hub workspace tables
        $configuration = [
            'general' => [
                'active' => true,
                'type' => 'dataImporterDataObject',
                'name' => $this->configName,
                'path' => '',
            ],
            'resolverConfig' => [
                'elementType' => 'dataObject',
                'dataObjectClassId' => $this->class->getId(),
                'loadingStrategy' => ['type' => 'id', 'settings' => ['dataSourceIndex' => 'id']],
                'createLocationStrategy' => ['type' => 'doNotCreate'],
                'locationUpdateStrategy' => ['type' => 'noChange'],
                'publishingStrategy' => ['type' => 'noChangeUnpublishNew'],
            ],
            'processingConfig' => [],
            'mappingConfig' => $mapping,
        ];
        SettingsStore::set(
            $this->configName,
            json_encode($configuration, JSON_THROW_ON_ERROR),
            SettingsStore::TYPE_STRING,
            self::DATA_HUB_SCOPE
        );

        /** @var QueueService $queueService */
        $queueService = $this->tester->grabService(QueueService::class);
        $queueService->addItemToQueue(
            $this->configName,
            ImportProcessingService::EXECUTION_TYPE_SEQUENTIAL,
            ImportProcessingService::JOB_TYPE_PROCESS,
            json_encode(['id' => $object->getId()] + $row, JSON_THROW_ON_ERROR)
        );
        $entryIds = $queueService->getAllQueueEntryIds(ImportProcessingService::EXECUTION_TYPE_SEQUENTIAL);
        $this->assertCount(1, $entryIds);

        // the test database has no application log table
        $errors = [];
        $applicationLogger = $this->createMock(ApplicationLogger::class);
        $applicationLogger->method('error')->willReturnCallback(static function ($message) use (&$errors): void {
            $errors[] = (string) $message;
        });
        $processingService = new ImportProcessingService(
            $queueService,
            $this->tester->grabService(MappingConfigurationFactory::class),
            $this->tester->grabService(ResolverFactory::class),
            $this->tester->grabService(CleanupStrategyFactory::class),
            $applicationLogger,
            $this->tester->grabService('event_dispatcher'),
            $this->tester->grabService(ImportStopper::class),
            static fn () => static::fail('no ad hoc rows here'),
        );
        $processingService->setLogger(new NullLogger());

        $this->withoutSearchIndexUpdates(fn () => $processingService->processQueueItem((int) $entryIds[0]));
        $this->assertSame([], $errors, 'import errors');
    }

    /**
     * Updating a data object makes the search index look up its siblings, and the test environment has no search
     * index to answer.
     */
    private function withoutSearchIndexUpdates(callable $callback): void
    {
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $this->tester->grabService('event_dispatcher');
        $detached = [];
        foreach ($dispatcher->getListeners(DataObjectEvents::POST_UPDATE) as $listener) {
            $owner = is_array($listener) ? $listener[0] : $listener;
            if (is_object($owner) && str_starts_with($owner::class, 'Pimcore\\Bundle\\GenericDataIndexBundle\\')) {
                $detached[] = [$listener, $dispatcher->getListenerPriority(DataObjectEvents::POST_UPDATE, $listener)];
                $dispatcher->removeListener(DataObjectEvents::POST_UPDATE, $listener);
            }
        }

        try {
            $callback();
        } finally {
            foreach ($detached as [$listener, $priority]) {
                $dispatcher->addListener(DataObjectEvents::POST_UPDATE, $listener, $priority ?? 0);
            }
        }
    }

    private function directItem(
        string $source,
        string $field,
        array $pipeline = [],
        array $targetSettings = [],
        ?string $label = null
    ): array
    {
        return [
            'label' => $label ?? $field,
            'dataSourceIndex' => [$source],
            'transformationPipeline' => $pipeline,
            'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => $field] + $targetSettings],
        ];
    }

    private function loadDataObjectItem(array $settings = []): array
    {
        return [
            'label' => 'related',
            'dataSourceIndex' => ['ref'],
            'transformationPipeline' => [
                ['type' => 'loadDataObject', 'settings' => $settings + ['loadStrategy' => 'path']],
            ],
            'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'related']],
        ];
    }

    private function attributeSettings(): array
    {
        return [
            'loadStrategy' => ReferenceLoadStrategy::Attribute->value,
            'attributeDataObjectClassId' => $this->class->getId(),
            'attributeName' => 'name',
        ];
    }

    private function loadAssetItem(): array
    {
        return [
            'label' => 'file',
            'dataSourceIndex' => ['file'],
            'transformationPipeline' => [['type' => 'loadAsset', 'settings' => ['loadStrategy' => 'path']]],
            'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'file']],
        ];
    }

    private function relationItem(string $field, string $overwriteMode): array
    {
        return [
            'label' => $field,
            'dataSourceIndex' => ['ref'],
            'transformationPipeline' => [
                ['type' => 'explode', 'settings' => ['delimiter' => ',']],
                ['type' => 'loadDataObject', 'settings' => ['loadStrategy' => 'path']],
            ],
            'dataTarget' => [
                'type' => 'manyToManyRelation',
                'settings' => ['fieldName' => $field, 'overwriteMode' => $overwriteMode],
            ],
        ];
    }

    private function importAssetItem(): array
    {
        return [
            'label' => 'file',
            'dataSourceIndex' => ['file'],
            'transformationPipeline' => [
                ['type' => 'importAsset', 'settings' => ['parentFolder' => self::ASSET_FOLDER]],
            ],
            'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'file']],
        ];
    }

    private function visibility(bool $visible): ReferenceVisibilityInterface
    {
        return new class($visible) implements ReferenceVisibilityInterface {
            public function __construct(private readonly bool $visible)
            {
            }

            public function find(ReferenceQuery $query): ?ElementInterface
            {
                return null;
            }

            public function isVisible(ElementInterface $element): bool
            {
                return $this->visible;
            }
        };
    }

    /**
     * @param callable(ReferenceQuery): ?ElementInterface $find
     */
    private function lookup(callable $find): ReferenceLookupInterface
    {
        return new class($find) implements ReferenceLookupInterface {
            /** @var list<ReferenceQuery> */
            public array $queries = [];

            /** @var callable(ReferenceQuery): ?ElementInterface */
            private $find;

            public function __construct(callable $find)
            {
                $this->find = $find;
            }

            public function find(ReferenceQuery $query): ?ElementInterface
            {
                $this->queries[] = $query;

                return ($this->find)($query);
            }
        };
    }

    /**
     * Records what the operators write to the application logger.
     */
    private function recordApplicationLog(): \ArrayObject
    {
        $records = new \ArrayObject();
        /** @var ApplicationLogger $applicationLogger */
        $applicationLogger = $this->tester->grabService(ApplicationLogger::class);
        $applicationLogger->addWriter(new class($records) extends AbstractLogger {
            public function __construct(private readonly \ArrayObject $records)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message];
            }
        });

        return $records;
    }

    /**
     * @param list<string> $eventNames
     */
    private function recordEvents(array $eventNames): \ArrayObject
    {
        $recorded = new \ArrayObject();
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $this->tester->grabService('event_dispatcher');
        foreach ($eventNames as $eventName) {
            $dispatcher->addListener($eventName, static function () use ($recorded, $eventName): void {
                $recorded[] = $eventName;
            });
        }

        return $recorded;
    }

    private function countVersions(Concrete $object): int
    {
        return (int) \Pimcore\Db::get()->fetchOne(
            'SELECT COUNT(*) FROM versions WHERE ctype = ? AND cid = ?',
            ['object', $object->getId()]
        );
    }

    private function loadDetached(Concrete $object): Concrete
    {
        $loaded = DataObject::getById($object->getId(), ['force' => true]);
        $this->assertInstanceOf(Concrete::class, $loaded);

        return $loaded;
    }

    private function newObject(string $key): Concrete
    {
        $className = '\\Pimcore\\Model\\DataObject\\' . self::CLASS_NAME;
        /** @var Concrete $object */
        $object = new $className();
        $object->setKey($key . '-' . uniqid());
        $object->setParentId(1);
        $object->setPublished(true);

        return $object;
    }

    private function createObject(string $key, array $values = []): Concrete
    {
        $object = $this->newObject($key);
        foreach ($values as $field => $value) {
            $object->set($field, $value);
        }
        $object->save();

        return $object;
    }

    private function createClass(): ClassDefinition
    {
        $fields = [];
        foreach (['name', 'description', 'title'] as $name) {
            $input = new ClassDefinition\Data\Input();
            $input->setName($name);
            $input->setTitle($name);
            $fields[] = $input;
        }

        $related = new ClassDefinition\Data\ManyToOneRelation();
        $related->setName('related');
        $related->setTitle('related');
        $related->setObjectsAllowed(true);
        $fields[] = $related;

        $file = new ClassDefinition\Data\ManyToOneRelation();
        $file->setName('file');
        $file->setTitle('file');
        $file->setAssetsAllowed(true);
        $fields[] = $file;

        $links = new ClassDefinition\Data\AdvancedManyToManyObjectRelation();
        $links->setName('links');
        $links->setTitle('links');
        $links->setAllowedClassId(self::CLASS_NAME);
        $fields[] = $links;

        $elements = new ClassDefinition\Data\AdvancedManyToManyRelation();
        $elements->setName('elements');
        $elements->setTitle('elements');
        $elements->setObjectsAllowed(true);
        $fields[] = $elements;

        $plainLinks = new ClassDefinition\Data\ManyToManyObjectRelation();
        $plainLinks->setName('plainLinks');
        $plainLinks->setTitle('plainLinks');
        $plainLinks->setClasses([['classes' => self::CLASS_NAME]]);
        $fields[] = $plainLinks;

        $panel = new ClassDefinition\Layout\Panel();
        $panel->setName('pimcore_root');
        $panel->setChildren($fields);

        $class = new ClassDefinition();
        $class->setName(self::CLASS_NAME);
        $class->setLayoutDefinitions($panel);
        $class->save();

        return $class;
    }
}

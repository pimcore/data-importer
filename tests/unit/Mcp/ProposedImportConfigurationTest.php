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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit\Mcp;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ProposedImportConfiguration;

class ProposedImportConfigurationTest extends Unit
{
    private const string CLEANUP_NEEDS_THE_ID_COLUMN =
        'processingConfig.cleanup.doCleanup needs processingConfig.idDataIndex;';

    private const string DELTA_CHECK_NEEDS_THE_ID_COLUMN =
        'processingConfig.doDeltaCheck needs processingConfig.idDataIndex;';

    public function testASectionLeftOutKeepsItsStoredValue(): void
    {
        $folded = ProposedImportConfiguration::fold($this->stored(), [
            'general' => ['description' => 'Nightly import'],
        ]);

        static::assertSame('Nightly import', $folded['general']['description']);
        static::assertTrue($folded['general']['active']);
        static::assertSame($this->stored()['processingConfig'], $folded['processingConfig']);
    }

    public function testALeafInsideASectionFoldsWithoutDroppingItsSiblings(): void
    {
        $folded = ProposedImportConfiguration::fold($this->stored(), [
            'processingConfig' => ['cleanup' => ['strategy' => 'delete']],
        ]);

        static::assertSame('delete', $folded['processingConfig']['cleanup']['strategy']);
        static::assertSame('parallel', $folded['processingConfig']['executionType']);
    }

    /**
     * Merging lists index by index grafts the stored row's keys onto a row the agent rewrote,
     * and leaves the tail of a longer stored list behind a shorter proposed one.
     */
    public function testAListIsReplacedWholeNotMergedByIndex(): void
    {
        $folded = ProposedImportConfiguration::fold($this->stored(), [
            'mappingConfig' => [
                ['label' => 'series', 'dataSourceIndex' => ['series']],
            ],
        ]);

        static::assertSame([['label' => 'series', 'dataSourceIndex' => ['series']]], $folded['mappingConfig']);
    }

    /** the previous loader's settings mean nothing to the new one and must not be stored with it */
    public function testASwitchedLoaderTypeStartsFromTheProposedSettings(): void
    {
        $folded = ProposedImportConfiguration::fold($this->stored(), [
            'loaderConfig' => [
                'type' => 'http',
                'settings' => ['schema' => 'https://', 'url' => 'example.com/cars.json'],
            ],
        ]);

        static::assertSame(
            ['type' => 'http', 'settings' => ['schema' => 'https://', 'url' => 'example.com/cars.json']],
            $folded['loaderConfig']
        );
    }

    public function testASwitchedInterpreterTypeStartsFromTheProposedSettings(): void
    {
        $stored = $this->stored();
        $stored['interpreterConfig'] = ['type' => 'csv', 'settings' => ['delimiter' => ';', 'skipFirstRow' => true]];

        $folded = ProposedImportConfiguration::fold($stored, ['interpreterConfig' => ['type' => 'json']]);

        static::assertSame(['type' => 'json'], $folded['interpreterConfig']);
    }

    public function testASettingOfTheSameLoaderTypeFoldsOverTheOthers(): void
    {
        $stored = $this->stored();
        $stored['loaderConfig']['settings']['extra'] = 'kept';

        $folded = ProposedImportConfiguration::fold($stored, [
            'loaderConfig' => ['type' => 'asset', 'settings' => ['assetPath' => '/import/trucks.json']],
        ]);

        static::assertSame(
            ['assetPath' => '/import/trucks.json', 'extra' => 'kept'],
            $folded['loaderConfig']['settings']
        );
    }

    public function testAPlainListIsAMappingList(): void
    {
        $rows = [['label' => 'a'], ['label' => 'b']];

        static::assertSame($rows, ProposedImportConfiguration::mappingList($rows));
    }

    public function testAWrappedListIsUnwrapped(): void
    {
        $rows = [['label' => 'a'], ['label' => 'b']];

        static::assertSame($rows, ProposedImportConfiguration::mappingList(['mappings' => $rows]));
    }

    public function testAListKeyedByIndexIsAList(): void
    {
        static::assertSame(
            [['label' => 'a'], ['label' => 'b']],
            ProposedImportConfiguration::mappingList(['0' => ['label' => 'a'], '1' => ['label' => 'b']])
        );
    }

    /**
     * @dataProvider notAMappingList
     */
    public function testAnythingElseIsNotAMappingList(mixed $value): void
    {
        static::assertNull(ProposedImportConfiguration::mappingList($value));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notAMappingList(): iterable
    {
        yield 'a string' => ['series'];
        yield 'an object with its own keys' => [['series' => ['label' => 'series']]];
        yield 'a wrapper around something else' => [['mappings' => 'series']];
        yield 'a gap in the index' => [['0' => ['label' => 'a'], '2' => ['label' => 'b']]];
    }

    public function testAnInventedSectionIsUnknown(): void
    {
        static::assertSame(
            ['schedule'],
            ProposedImportConfiguration::unknownSections(['general' => [], 'schedule' => []], $this->stored())
        );
    }

    /** an installation may store more than the editor shows; that is not an invention */
    public function testAKeyTheStoredDocumentCarriesIsKnown(): void
    {
        static::assertSame(
            [],
            ProposedImportConfiguration::unknownSections(['workspaces' => []], $this->stored())
        );
    }

    /** a copy of a stored document carries the Data Hub's envelope; a create keeps it too */
    public function testTheDataHubEnvelopeIsKnownOnACreate(): void
    {
        static::assertSame(
            [],
            ProposedImportConfiguration::unknownSections(
                ['general' => [], 'workspaces' => [], 'schema' => ['queryEntities' => []]],
                []
            )
        );
    }

    public function testATypeTheInstallationHasIsAccepted(): void
    {
        $state = $this->stored();
        $state['resolverConfig'] = ['publishingStrategy' => ['type' => 'alwaysPublish']];

        static::assertSame([], ProposedImportConfiguration::unknownValues($state, $this->vocabulary()));
    }

    /** the editor's select cannot hold "publishNew"; neither can a proposal */
    public function testAnInventedStrategyIsNamedWithTheAllowedOnes(): void
    {
        $state = $this->stored();
        $state['resolverConfig'] = ['publishingStrategy' => ['type' => 'publishNew']];

        $problems = ProposedImportConfiguration::unknownValues($state, $this->vocabulary());

        static::assertCount(1, $problems);
        static::assertStringContainsString('resolverConfig.publishingStrategy.type: "publishNew"', $problems[0]);
        static::assertStringContainsString('alwaysPublish, noChangeUnpublishNew', $problems[0]);
    }

    /** a row that is no object is the mapping list check's to refuse, not the vocabulary's */
    public function testAMappingRowThatIsNoObjectNamesNoType(): void
    {
        $state = $this->stored();
        $state['mappingConfig'] = ['vin'];

        static::assertSame([], ProposedImportConfiguration::unknownValues($state, $this->vocabulary()));
    }

    public function testMappingTargetsAndOperatorsAreCheckedRowByRow(): void
    {
        $state = $this->stored();
        $state['mappingConfig'][1]['dataTarget'] = ['type' => 'magic'];
        $state['mappingConfig'][1]['transformationPipeline'] = [['type' => 'trim'], ['type' => 'shout']];

        $problems = ProposedImportConfiguration::unknownValues($state, $this->vocabulary());

        static::assertCount(2, $problems);
        static::assertStringContainsString('mappingConfig[1].dataTarget.type: "magic"', $problems[0]);
        static::assertStringContainsString('mappingConfig[1].transformationPipeline[1].type: "shout"', $problems[1]);
    }

    /** a family the installation does not register is not checked: it is not this tool's call */
    public function testAnUnknownFamilyIsLeftAlone(): void
    {
        $state = $this->stored();
        $state['loaderConfig'] = ['type' => 'carrier-pigeon'];

        static::assertSame([], ProposedImportConfiguration::unknownValues($state, ['interpreter' => ['csv']]));
    }

    /**
     * @dataProvider names
     */
    public function testANameIsWhatAFileAndAYamlKeyAccept(string $name, bool $valid): void
    {
        static::assertSame($valid, ProposedImportConfiguration::isValidName($name));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function names(): iterable
    {
        yield 'plain' => ['car-import', true];
        yield 'underscore and digits' => ['dealer_feed_2', true];
        yield 'spaces' => ['car import', false];
        yield 'leading dash' => ['-cars', false];
        yield 'path' => ['../cars', false];
        yield 'empty' => ['', false];
    }

    public function testACompleteDocumentLacksNothingToCreate(): void
    {
        $state = $this->stored();
        $state['interpreterConfig'] = ['type' => 'json'];
        $state['resolverConfig'] = [
            'dataObjectClassId' => 'CAR',
            'loadingStrategy' => ['type' => 'notLoad'],
            'createLocationStrategy' => ['type' => 'staticPath', 'settings' => ['path' => '/import']],
            'locationUpdateStrategy' => ['type' => 'noChange'],
            'publishingStrategy' => ['type' => 'noChangeUnpublishNew'],
        ];

        static::assertSame([], ProposedImportConfiguration::missingForCreate($state));
    }

    /** an update inherits these from the stored document; a create has nowhere to inherit from */
    public function testACreateNamesWhatItStillLacks(): void
    {
        $state = [
            'general' => ['name' => 'dealer-feed'],
            'loaderConfig' => ['type' => 'asset'],
            'resolverConfig' => ['dataObjectClassId' => ''],
        ];

        static::assertSame([
            'interpreterConfig.type',
            'resolverConfig.dataObjectClassId',
            'resolverConfig.loadingStrategy.type',
            'resolverConfig.createLocationStrategy.type',
            'resolverConfig.locationUpdateStrategy.type',
            'resolverConfig.publishingStrategy.type',
        ], ProposedImportConfiguration::missingForCreate($state));
    }

    public function testAStrategyChangedBehindAnOffSwitchIsIneffective(): void
    {
        $stored = $this->stored();
        $state = $stored;
        $state['processingConfig']['cleanup']['strategy'] = 'delete';

        $problems = ProposedImportConfiguration::ineffectiveChanges($stored, $state);

        static::assertCount(1, $problems);
        static::assertStringContainsString(
            'processingConfig.cleanup.strategy has no effect while processingConfig.cleanup.doCleanup is off',
            $problems[0],
        );
    }

    public function testTheSameChangeWithTheSwitchOnIsFine(): void
    {
        $stored = $this->stored();
        $state = $stored;
        $state['processingConfig']['idDataIndex'] = 'vin';
        $state['processingConfig']['cleanup'] = ['doCleanup' => true, 'strategy' => 'delete'];

        static::assertSame([], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /** the stored document may carry an inert setting already; only a change to it is refused */
    public function testAnInertSettingLeftAloneIsNotAProblem(): void
    {
        $stored = $this->stored();
        $state = $stored;
        $state['general']['description'] = 'unrelated';

        static::assertSame([], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /** delta check without an id column reads no id from any row, so every later run queues nothing */
    public function testClearingTheIdColumnUnderAnActiveDeltaCheckIsRefused(): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['doDeltaCheck'] = true;
        $state = $stored;
        $state['processingConfig']['idDataIndex'] = '';

        $problems = ProposedImportConfiguration::ineffectiveChanges($stored, $state);

        static::assertSame([
            'processingConfig.doDeltaCheck needs processingConfig.idDataIndex; switch processingConfig.doDeltaCheck '
            . 'off in the same proposal, or keep processingConfig.idDataIndex',
        ], $problems);
    }

    public function testRemovingTheIdColumnUnderAnActiveDeltaCheckIsRefused(): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['doDeltaCheck'] = true;
        $state = $stored;
        unset($state['processingConfig']['idDataIndex']);

        $problems = ProposedImportConfiguration::ineffectiveChanges($stored, $state);

        static::assertCount(1, $problems);
        static::assertStringStartsWith(
            'processingConfig.doDeltaCheck needs processingConfig.idDataIndex;',
            $problems[0],
        );
    }

    /**
     * the importer reads any truthy switch as on, so a switch stored as 1 or "1" guards the id column too
     *
     * @dataProvider truthySwitchValues
     */
    public function testClearingTheIdColumnUnderATruthyDeltaCheckIsRefused(mixed $switch): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['doDeltaCheck'] = $switch;
        $state = $stored;
        $state['processingConfig']['idDataIndex'] = '';

        static::assertSame([
            'processingConfig.doDeltaCheck needs processingConfig.idDataIndex; switch processingConfig.doDeltaCheck '
            . 'off in the same proposal, or keep processingConfig.idDataIndex',
        ], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /**
     * the editor hides the cleanup switch without an id column, so an active cleanup could no longer be switched off
     *
     * @dataProvider truthySwitchValues
     */
    public function testClearingTheIdColumnUnderAnActiveCleanupIsRefused(mixed $switch): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['cleanup'] = ['doCleanup' => $switch, 'strategy' => 'delete'];
        $state = $stored;
        $state['processingConfig']['idDataIndex'] = '';

        static::assertSame([
            self::CLEANUP_NEEDS_THE_ID_COLUMN . ' switch processingConfig.cleanup.doCleanup off in the same proposal, '
            . 'or keep processingConfig.idDataIndex',
        ], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    public function testRemovingTheIdColumnUnderAnActiveCleanupIsRefused(): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['cleanup'] = ['doCleanup' => true, 'strategy' => 'delete'];
        $state = $stored;
        unset($state['processingConfig']['idDataIndex']);

        $problems = ProposedImportConfiguration::ineffectiveChanges($stored, $state);

        static::assertCount(1, $problems);
        static::assertStringStartsWith(self::CLEANUP_NEEDS_THE_ID_COLUMN, $problems[0]);
    }

    /**
     * @dataProvider falsySwitchValues
     */
    public function testClearingTheIdColumnTogetherWithTheCleanupIsFine(mixed $switch): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['cleanup'] = ['doCleanup' => true, 'strategy' => 'delete'];
        $state = $stored;
        $state['processingConfig']['idDataIndex'] = '';
        $state['processingConfig']['cleanup']['doCleanup'] = $switch;

        static::assertSame([], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function truthySwitchValues(): array
    {
        return ['true' => [true], 'int 1' => [1], 'string 1' => ['1'], 'string true' => ['true']];
    }

    /**
     * the importer reads these as off, so the id column is free to go
     *
     * @dataProvider falsySwitchValues
     */
    public function testClearingTheIdColumnUnderAFalsyDeltaCheckIsFine(mixed $switch): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['doDeltaCheck'] = $switch;
        $state = $stored;
        $state['processingConfig']['idDataIndex'] = '';

        static::assertSame([], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function falsySwitchValues(): array
    {
        return ['int 0' => [0], 'string 0' => ['0'], 'false' => [false]];
    }

    /**
     * @dataProvider falsySwitchValues
     */
    public function testClearingTheIdColumnTogetherWithTheDeltaCheckIsFine(mixed $switch): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['doDeltaCheck'] = true;
        $state = $stored;
        $state['processingConfig']['idDataIndex'] = '';
        $state['processingConfig']['doDeltaCheck'] = $switch;

        static::assertSame([], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /**
     * a cleanup switch the importer reads as off hides the strategy too
     *
     * @dataProvider falsySwitchValues
     */
    public function testAStrategyChangedBehindAFalsyCleanupIsIneffective(mixed $switch): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['cleanup'] = ['doCleanup' => $switch, 'strategy' => 'unpublish'];
        $state = $stored;
        $state['processingConfig']['cleanup']['strategy'] = 'delete';

        static::assertSame([
            'processingConfig.cleanup.strategy has no effect while processingConfig.cleanup.doCleanup is off; '
            . 'switch it on in the same proposal, or leave processingConfig.cleanup.strategy as it is',
        ], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /** a strategy is a choice, not a switch: it simply rests while cleanup is off */
    public function testSwitchingCleanupOffWithAStrategySetIsFine(): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = 'id';
        $stored['processingConfig']['cleanup'] = ['doCleanup' => true, 'strategy' => 'delete'];
        $state = $stored;
        $state['processingConfig']['cleanup']['doCleanup'] = false;

        static::assertSame([], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /** the stored document may already be inconsistent; only a proposal that makes it so is refused */
    public function testAnIdColumnThatWasAlreadyEmptyIsNotAProblem(): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndex'] = '';
        $stored['processingConfig']['doDeltaCheck'] = true;
        $state = $stored;
        $state['general']['description'] = 'unrelated';

        static::assertSame([], ProposedImportConfiguration::ineffectiveChanges($stored, $state));
    }

    /**
     * a create is judged whole: a switch the import reads without its id column stops every run
     *
     * @dataProvider truthySwitchValues
     */
    public function testANewConfigurationWithADeltaCheckButNoIdColumnIsUnusable(mixed $switch): void
    {
        $state = $this->stored();
        $state['processingConfig']['idDataIndex'] = '';
        $state['processingConfig']['doDeltaCheck'] = $switch;

        static::assertSame(
            ['processingConfig.doDeltaCheck needs processingConfig.idDataIndex; set processingConfig.idDataIndex, '
            . 'or switch processingConfig.doDeltaCheck off'],
            ProposedImportConfiguration::switchesWithoutTheirSetting($state),
        );
    }

    public function testANewConfigurationWithBothSwitchesButNoIdColumnNamesBoth(): void
    {
        $state = $this->stored();
        $state['processingConfig']['doDeltaCheck'] = true;
        $state['processingConfig']['cleanup']['doCleanup'] = 1;

        $problems = ProposedImportConfiguration::switchesWithoutTheirSetting($state);

        static::assertCount(2, $problems);
        static::assertStringStartsWith(self::CLEANUP_NEEDS_THE_ID_COLUMN, $problems[0]);
        static::assertStringStartsWith(self::DELTA_CHECK_NEEDS_THE_ID_COLUMN, $problems[1]);
    }

    /** a cleanup created without an id column would run hidden in the editor */
    public function testANewConfigurationWithCleanupButNoIdColumnIsUnusable(): void
    {
        $state = $this->stored();
        $state['processingConfig']['cleanup'] = ['doCleanup' => true, 'strategy' => 'delete'];

        static::assertSame(
            [self::CLEANUP_NEEDS_THE_ID_COLUMN
                . ' set processingConfig.idDataIndex, or switch processingConfig.cleanup.doCleanup off'],
            ProposedImportConfiguration::switchesWithoutTheirSetting($state),
        );
    }

    /**
     * @dataProvider usableSwitchSettings
     */
    public function testANewConfigurationWithItsIdColumnOrItsSwitchesOffIsUsable(
        mixed $idDataIndex,
        mixed $switch,
    ): void {
        $state = $this->stored();
        $state['processingConfig']['idDataIndex'] = $idDataIndex;
        $state['processingConfig']['doDeltaCheck'] = $switch;
        $state['processingConfig']['cleanup']['doCleanup'] = $switch;

        static::assertSame([], ProposedImportConfiguration::switchesWithoutTheirSetting($state));
    }

    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function usableSwitchSettings(): array
    {
        return [
            'switches on, id column set' => ['id', true],
            'switches on, id column "0"' => ['0', true],
            'switches off, no id column' => ['', false],
            'switches "0", no id column' => [null, '0'],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function vocabulary(): array
    {
        return [
            ProposedImportConfiguration::FAMILY_LOADER => ['asset', 'sftp'],
            ProposedImportConfiguration::FAMILY_INTERPRETER => ['csv', 'json'],
            ProposedImportConfiguration::FAMILY_PUBLISHING => ['alwaysPublish', 'noChangeUnpublishNew'],
            ProposedImportConfiguration::FAMILY_DATA_TARGET => ['direct'],
            ProposedImportConfiguration::FAMILY_OPERATOR => ['trim'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /** the case this guard exists for: a switch spelt with one word too many */
    public function testAnInventedLeafIsUnknown(): void
    {
        static::assertSame(
            ['processingConfig.doDeltaCheckCheck'],
            ProposedImportConfiguration::unknownPaths(
                ['processingConfig' => ['doDeltaCheckCheck' => false]],
                $this->stored()
            )
        );
    }

    public function testAFieldTheDocumentNamesIsKnown(): void
    {
        static::assertSame(
            [],
            ProposedImportConfiguration::unknownPaths(
                ['processingConfig' => ['doDeltaCheck' => true, 'logging' => ['disableInfoLogs' => true]]],
                $this->stored()
            )
        );
    }

    /** the editor offers it and the import reads it, so a configuration without one may still get it */
    public function testAVersionNoteIsKnownWhenNoneIsStored(): void
    {
        static::assertSame(
            [],
            ProposedImportConfiguration::unknownPaths(
                ['processingConfig' => ['versionNote' => 'Imported by QA']],
                $this->stored()
            )
        );
    }

    /** the editor shows these per loader type; the document does not fix their spelling */
    public function testSettingsKeysAreNotTheDocumentsToFix(): void
    {
        static::assertSame(
            [],
            ProposedImportConfiguration::unknownPaths(
                ['loaderConfig' => ['type' => 'sftp', 'settings' => ['host' => 'x', 'anythingAtAll' => 1]]],
                $this->stored()
            )
        );
    }

    /** an installation may store more than the editor shows; that is not an invention */
    public function testALeafTheStoredDocumentCarriesIsKnown(): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['somethingThisInstallKeeps'] = true;

        static::assertSame(
            [],
            ProposedImportConfiguration::unknownPaths(
                ['processingConfig' => ['somethingThisInstallKeeps' => false]],
                $stored
            )
        );
    }

    /** a stored null is still a field the installation has */
    public function testAStoredNullIsStillAField(): void
    {
        $stored = $this->stored();
        $stored['processingConfig']['idDataIndexOverride'] = null;

        static::assertSame(
            [],
            ProposedImportConfiguration::unknownPaths(
                ['processingConfig' => ['idDataIndexOverride' => 'sku']],
                $stored
            )
        );
    }

    /** the mapping list has its own check, and rows carry operator keys nothing fixes */
    public function testTheMappingListIsNotWalked(): void
    {
        static::assertSame(
            [],
            ProposedImportConfiguration::unknownPaths(
                ['mappingConfig' => [['label' => 'a', 'whateverAnOperatorNeeds' => 1]]],
                $this->stored()
            )
        );
    }

    /** an access list is named by whoever is granted, so its entries are nobody's to fix */
    public function testPermissionEntriesAreNotTheDocumentsToFix(): void
    {
        static::assertSame(
            [],
            ProposedImportConfiguration::unknownPaths(
                ['permissions' => ['role' => [['name' => 'editor', 'read' => true, 'update' => true]]]],
                $this->stored()
            )
        );
    }

    /** a top-level key that is no section is unknownSections' to judge, not this one's */
    public function testASectionThisGuardDoesNotOwnIsLeftAlone(): void
    {
        static::assertSame(
            [],
            ProposedImportConfiguration::unknownPaths(
                ['schema' => ['queryEntities' => ['whatever' => 1]]],
                $this->stored()
            )
        );
    }

    private function stored(): array
    {
        return [
            'general' => [
                'active' => true,
                'type' => 'dataImporterDataObject',
                'name' => 'car-import',
                'description' => '',
            ],
            'loaderConfig' => ['type' => 'asset', 'settings' => ['assetPath' => '/import/cars.json']],
            'processingConfig' => ['executionType' => 'parallel', 'cleanup' => ['strategy' => 'unpublish']],
            'mappingConfig' => [
                ['label' => 'manufacturer', 'dataSourceIndex' => ['manufacturer'], 'transformationPipeline' => []],
                ['label' => 'model', 'dataSourceIndex' => ['model'], 'transformationPipeline' => []],
            ],
            'workspaces' => [],
        ];
    }
}

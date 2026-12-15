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
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationServiceInterface;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigPolicy;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ImportConfigProposalBuilder;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ImportConfigVocabulary;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ProposalRefusedException;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ImportConfigCheckFixture;

class ImportConfigProposalBuilderTest extends Unit
{
    /** an XML interpreter the importer can load */
    private const array XML_INTERPRETER = ['type' => 'xml', 'settings' => ['xpath' => '/cars/car', 'schema' => '']];

    private const string HTTP_SCHEMA = 'https://';

    private const string LOCATION_STRATEGY = 'location strategy';

    private ImportConfigProposalBuilder $builder;

    protected function _before(): void
    {
        $this->builder = new ImportConfigProposalBuilder(
            new ImportConfigVocabulary([]),
            ImportConfigCheckFixture::check(),
            $this->policy(),
        );
    }

    /** a reviewed pipeline must not start running because nobody said otherwise */
    public function testANewConfigurationIsProposedInactive(): void
    {
        $state = $this->builder->build('dealer-feed', $this->complete(), null);

        static::assertFalse($state['general']['active']);
        static::assertSame('', $state['general']['path']);
        static::assertSame('dealer-feed', $state['general']['name']);
        static::assertSame(ImportConfigPolicy::CONFIG_TYPE, $state['general']['type']);
    }

    public function testANewConfigurationSwitchedOnStaysOn(): void
    {
        $document = $this->complete();
        $document['general'] = ['active' => true];

        static::assertTrue($this->builder->build('dealer-feed', $document, null)['general']['active']);
    }

    public function testTheProposalNeverNamesAnotherConfigurationOrAdapter(): void
    {
        $document = $this->complete();
        $document['general'] = ['name' => 'other', 'type' => 'graphql', 'modificationDate' => 1];

        $state = $this->builder->build('dealer-feed', json_encode($document, JSON_THROW_ON_ERROR), null);

        static::assertSame('dealer-feed', $state['general']['name']);
        static::assertSame(ImportConfigPolicy::CONFIG_TYPE, $state['general']['type']);
        static::assertArrayNotHasKey('modificationDate', $state['general']);
    }

    public function testANewConfigurationLackingItsCoreIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('A new configuration needs interpreterConfig.type');
        $this->builder->build('dealer-feed', ['loaderConfig' => ['type' => 'asset']], null);
    }

    public function testANameThatCannotBeAFileIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('"../cars" cannot name a configuration');
        $this->builder->build('../cars', $this->complete(), null);
    }

    public function testAChangeKeepsWhatItLeavesOut(): void
    {
        $stored = $this->complete();
        $stored['general'] = ['name' => 'dealer-feed', 'active' => true, 'modificationDate' => 1700000000];

        $state = $this->builder->build(
            'dealer-feed',
            ['interpreterConfig' => self::XML_INTERPRETER],
            $this->stored($stored),
        );

        static::assertSame('xml', $state['interpreterConfig']['type']);
        static::assertSame($stored['loaderConfig'], $state['loaderConfig']);
        static::assertTrue($state['general']['active']);
        static::assertArrayNotHasKey('modificationDate', $state['general']);
    }

    public function testAnInventedSectionIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('schedule is not part of an import configuration');
        $this->builder->build('dealer-feed', ['schedule' => ['cron' => '* * * * *']], $this->stored($this->complete()));
    }

    public function testADocumentThatIsNoObjectIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('The configuration must be an object');
        $this->builder->build('dealer-feed', 'just words', $this->stored($this->complete()));
    }

    public function testAMappingThatIsNoListIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('mappingConfig must be a list');
        $this->builder->build('dealer-feed', ['mappingConfig' => 'vin'], $this->stored($this->complete()));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function sectionsThatAreNoObject(): iterable
    {
        yield 'general as null' => ['general', null];
        yield 'general as an empty string' => ['general', ''];
        yield 'general as a number' => ['general', 5];
        yield 'processingConfig as null' => ['processingConfig', null];
        yield 'executionConfig as a string' => ['executionConfig', 'daily'];
        yield 'permissions as null' => ['permissions', null];
        yield 'general as a list' => ['general', ['x']];
        yield 'processingConfig as a list' => ['processingConfig', [true, false]];
    }

    /**
     * @dataProvider sectionsThatAreNoObject
     */
    public function testASectionThatIsNoObjectIsRefused(string $section, mixed $value): void
    {
        $stored = $this->complete();
        $stored['general'] = ['name' => 'dealer-feed', 'active' => true, 'description' => '', 'group' => ''];
        $document = $stored;
        $document[$section] = $value;

        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage($section . ' must be an object');
        $this->builder->build('dealer-feed', $document, $this->stored($stored));
    }

    public function testAnEmptyGeneralKeepsTheStoredOne(): void
    {
        $stored = $this->complete();
        $stored['general'] = [
            'name' => 'dealer-feed',
            'active' => true,
            'description' => 'Nightly feed',
            'group' => 'feeds',
        ];
        $document = $stored;
        $document['general'] = [];
        $document['interpreterConfig'] = self::XML_INTERPRETER;

        $state = $this->builder->build('dealer-feed', $document, $this->stored($stored));

        static::assertTrue($state['general']['active']);
        static::assertSame('Nightly feed', $state['general']['description']);
        static::assertSame('feeds', $state['general']['group']);
        static::assertSame('xml', $state['interpreterConfig']['type']);
    }

    public function testAnEmptySectionKeepsTheStoredOne(): void
    {
        $stored = $this->complete();
        $document = $stored;
        $document['resolverConfig'] = [];
        $document['interpreterConfig'] = self::XML_INTERPRETER;

        $state = $this->builder->build('dealer-feed', $document, $this->stored($stored));

        static::assertSame($stored['resolverConfig'], $state['resolverConfig']);
    }

    public function testAnEmptyMappingListStillClearsTheMappings(): void
    {
        $stored = $this->complete();
        $stored['mappingConfig'] = [[
            'label' => 'vin',
            'dataSourceIndex' => ['0'],
            'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'vin']],
        ]];
        $document = $stored;
        $document['mappingConfig'] = [];

        $state = $this->builder->build('dealer-feed', $document, $this->stored($stored));

        static::assertSame([], $state['mappingConfig']);
    }

    public function testASectionThatIsNoObjectIsRefusedForANewConfiguration(): void
    {
        $document = $this->complete();
        $document['general'] = null;

        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('general must be an object');
        $this->builder->build('dealer-feed', $document, null);
    }

    public function testASectionStoredAsNoObjectPassesWhenSentBackUnchanged(): void
    {
        $stored = $this->complete();
        $stored['permissions'] = null;
        $document = $stored;
        $document['interpreterConfig'] = self::XML_INTERPRETER;

        $state = $this->builder->build('dealer-feed', $document, $this->stored($stored));

        static::assertNull($state['permissions']);
        static::assertSame('xml', $state['interpreterConfig']['type']);
    }

    public function testATypeTheInstallationLacksIsRefused(): void
    {
        $builder = new ImportConfigProposalBuilder(
            new ImportConfigVocabulary(['interpreter' => ['csv' => new \stdClass()]]),
            ImportConfigCheckFixture::check(),
            $this->policy(),
        );

        $this->expectException(ProposalRefusedException::class);
        $builder->build('dealer-feed', ['interpreterConfig' => ['type' => 'xml']], $this->stored($this->complete()));
    }

    public function testAnUnreadableYamlDocumentIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('The configuration must be an object');
        $this->builder->build('dealer-feed', 'interpreterConfig: [json', $this->stored($this->complete()));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function unreadableStrings(): iterable
    {
        yield 'malformed JSON' => [
            '{"interpreterConfig": {"type": "j\\q"}',
            ['JSON: Syntax error', 'YAML: '],
        ];
        yield 'broken YAML' => ["interpreterConfig: [\n", ['YAML: Malformed inline YAML string at line 2']];
        yield 'a scalar' => ['just words', ['It parsed to a scalar (string), not to an object.']];
        yield 'an empty document' => ['~', ['It parsed to an empty document, not to an object.']];
    }

    /**
     * @param list<string> $reasons
     *
     * @dataProvider unreadableStrings
     */
    public function testAnUnreadableStringIsRefusedWithTheParsersReason(string $document, array $reasons): void
    {
        try {
            $this->builder->build('dealer-feed', $document, $this->stored($this->complete()));
            static::fail('The document was not refused.');
        } catch (ProposalRefusedException $e) {
            static::assertStringStartsWith('The configuration must be an object', $e->getMessage());
            foreach ($reasons as $reason) {
                static::assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function testTheReasonQuotesALongDocumentOnlyInPart(): void
    {
        $document = '{"interpreterConfig": {"type": "' . str_repeat('x', 5000) . '"';

        try {
            $this->builder->build('dealer-feed', $document, $this->stored($this->complete()));
            static::fail('The document was not refused.');
        } catch (ProposalRefusedException $e) {
            static::assertLessThan(600, mb_strlen($e->getMessage()));
        }
    }

    public function testAJsonStringAndAnArrayAreBothAccepted(): void
    {
        $stored = $this->stored($this->complete());
        $change = ['interpreterConfig' => self::XML_INTERPRETER];

        $fromString = $this->builder->build('dealer-feed', json_encode($change, JSON_THROW_ON_ERROR), $stored);
        $fromArray = $this->builder->build('dealer-feed', $change, $stored);

        static::assertSame('xml', $fromString['interpreterConfig']['type']);
        static::assertSame($fromArray, $fromString);
    }

    public function testAnInventedFieldIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('resolverConfig.flavour is not a field of an import configuration');
        $this->builder->build(
            'dealer-feed',
            ['resolverConfig' => ['flavour' => 'x']],
            $this->stored($this->complete())
        );
    }

    public function testAChangeTheImportWouldIgnoreIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage(
            'processingConfig.doDeltaCheck has no effect while processingConfig.idDataIndex is off'
        );
        $this->builder->build(
            'dealer-feed',
            ['processingConfig' => ['doDeltaCheck' => true]],
            $this->stored($this->complete())
        );
    }

    /** a copy of a configuration whose id column was dropped must not create one that never imports a row */
    public function testANewConfigurationWithADeltaCheckButNoIdColumnIsRefused(): void
    {
        $document = $this->complete();
        $document['processingConfig'] = ['doDeltaCheck' => true, 'idDataIndex' => ''];

        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage(
            'processingConfig.doDeltaCheck needs processingConfig.idDataIndex; set processingConfig.idDataIndex'
        );
        $this->builder->build('dealer-feed', $document, null);
    }

    public function testANewConfigurationWithADeltaCheckAndItsIdColumnIsProposed(): void
    {
        $document = $this->complete();
        $document['processingConfig'] = ['doDeltaCheck' => true, 'idDataIndex' => 'vin'];

        $state = $this->builder->build('dealer-feed', $document, null);

        static::assertTrue($state['processingConfig']['doDeltaCheck']);
        static::assertSame('vin', $state['processingConfig']['idDataIndex']);
    }

    public function testAnHttpLoaderWithoutItsSchemaIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('loaderConfig: Empty Schema.');
        $this->withLoaders()->build(
            'dealer-feed',
            ['loaderConfig' => ['type' => 'http', 'settings' => ['schema' => '']]],
            $this->stored($this->complete())
        );
    }

    public function testAnHttpLoaderWithItsSchemaIsProposed(): void
    {
        $state = $this->withLoaders()->build(
            'dealer-feed',
            ['loaderConfig' => ['type' => 'http', 'settings' => ['schema' => self::HTTP_SCHEMA]]],
            $this->stored($this->complete())
        );

        static::assertSame('http', $state['loaderConfig']['type']);
        static::assertSame(self::HTTP_SCHEMA, $state['loaderConfig']['settings']['schema']);
    }

    /** the asset loader's path means nothing to the HTTP loader, so it must not ride along */
    public function testASwitchFromAssetToHttpCarriesNoAssetPath(): void
    {
        $state = $this->withLoaders()->build(
            'dealer-feed',
            ['loaderConfig' => ['type' => 'http', 'settings' => ['schema' => self::HTTP_SCHEMA]]],
            $this->stored($this->complete())
        );

        static::assertSame(
            ['schema' => self::HTTP_SCHEMA],
            $state['loaderConfig']['settings']
        );
    }

    /** a loader stored without its settings is not the proposal's to refuse when it leaves it alone */
    public function testAStoredLoaderTheProposalLeavesAloneIsNotJudged(): void
    {
        $stored = $this->complete();
        $stored['loaderConfig']['settings']['assetPath'] = '';

        $state = $this->withLoaders()->build(
            'dealer-feed',
            ['general' => ['description' => 'Cars from the dealer feed']],
            $this->stored($stored)
        );

        static::assertSame('Cars from the dealer feed', $state['general']['description']);
    }

    public function testANewConfigurationWithALoaderThatCannotRunIsRefused(): void
    {
        $document = $this->complete();
        $document['loaderConfig']['settings'] = [];

        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('loaderConfig: Empty asset path.');
        $this->withLoaders()->build('dealer-feed', $document, null);
    }

    public function testAnInterpreterTheImporterCannotLoadIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('interpreterConfig: Empty XPath.');
        $this->builder->build(
            'dealer-feed',
            ['interpreterConfig' => ['type' => 'xml', 'settings' => ['xpath' => '']]],
            $this->stored($this->complete())
        );
    }

    public function testAMappingEntryForAFieldTheClassLacksIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage(
            'mappingConfig[0].dataTarget.settings.fieldName "doesNotExist" is not a field of class '
            . ImportConfigCheckFixture::CLASS_NAME . '.'
        );
        $this->builder->build(
            'dealer-feed',
            ['mappingConfig' => [self::row('doesNotExist')]],
            $this->stored($this->complete())
        );
    }

    public function testAMappingEntryWithoutADataTargetIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('mappingConfig[0].dataTarget.type is missing');
        $this->builder->build(
            'dealer-feed',
            ['mappingConfig' => [['label' => 'VIN', 'dataSourceIndex' => ['vin']]]],
            $this->stored($this->complete())
        );
    }

    public function testAScheduleTheSchedulerCannotReadIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('executionConfig.cronDefinition "nightly" is not a cron expression');
        $this->builder->build(
            'dealer-feed',
            ['executionConfig' => ['scheduleType' => 'cron', 'cronDefinition' => 'nightly']],
            $this->stored($this->complete())
        );
    }

    /** whatever the importer can load is the review's to judge */
    public function testANewConfigurationTheReviewDecidesOnIsProposed(): void
    {
        $document = $this->complete();
        $document['general'] = ['active' => true];
        // the importer creates the folder and an import may only find the file later
        $document['loaderConfig']['settings']['assetPath'] = '/feeds/not-uploaded-yet.json';
        $document['resolverConfig']['createLocationStrategy']['settings']['path'] = '/import/not/created/yet';
        $document['mappingConfig'] = [];

        $state = $this->builder->build('dealer-feed', $document, null);

        static::assertTrue($state['general']['active']);
        static::assertSame([], $state['mappingConfig']);
    }

    public function testAChangeToAnUnlabelledEntryKeepsTheKeysTheInstallationStores(): void
    {
        $stored = $this->complete();
        $stored['general'] = ['name' => 'dealer-feed', 'vendorFlag' => 'kept'];
        $stored['vendorSection'] = ['kept' => true];

        $document = $stored;
        $document['mappingConfig'] = [self::row('vin', '')];

        $state = $this->builder->build('dealer-feed', $document, $this->stored($stored));

        static::assertSame('', $state['mappingConfig'][0]['label']);
        static::assertSame(['kept' => true], $state['vendorSection']);
    }

    /**
     * every row of such an import fails: the resolver looks the column up by this value
     *
     * @dataProvider resolverColumnLists
     */
    public function testAResolverColumnSentAsAListIsRefused(
        string $strategy,
        string $component,
        array $config,
    ): void {
        $document = $this->complete();
        $document['resolverConfig'][$strategy] = $config;

        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage(
            'resolverConfig: The dataSourceIndex of the ' . $component . ' must name one source column, not a list'
        );
        $this->builder->build('dealer-feed', $document, null);
    }

    public static function resolverColumnLists(): array
    {
        return [
            'loading by id' => [
                'loadingStrategy',
                'loading strategy',
                ['type' => 'id', 'settings' => ['dataSourceIndex' => ['sku']]],
            ],
            'loading by attribute' => [
                'loadingStrategy',
                'loading strategy',
                ['type' => 'attribute', 'settings' => ['dataSourceIndex' => [0], 'attributeName' => 'name']],
            ],
            'folders on create' => [
                'createLocationStrategy',
                self::LOCATION_STRATEGY,
                ['type' => 'findOrCreateFolder', 'settings' => ['dataSourceIndex' => ['folder']]],
            ],
            'folders on update' => [
                'locationUpdateStrategy',
                self::LOCATION_STRATEGY,
                ['type' => 'findOrCreateFolder', 'settings' => ['dataSourceIndex' => ['folder']]],
            ],
            'find parent' => [
                'createLocationStrategy',
                self::LOCATION_STRATEGY,
                ['type' => 'findParent', 'settings' => ['dataSourceIndex' => ['parent'], 'findStrategy' => 'id']],
            ],
            'publishing' => [
                'publishingStrategy',
                'publishing strategy',
                ['type' => 'attributeBased', 'settings' => ['dataSourceIndex' => ['live']]],
            ],
        ];
    }

    public function testAResolverColumnSentAsOneValueIsProposed(): void
    {
        $document = $this->complete();
        $document['resolverConfig']['loadingStrategy'] = ['type' => 'id', 'settings' => ['dataSourceIndex' => '0']];

        $state = $this->builder->build('dealer-feed', $document, null);

        static::assertSame('0', $state['resolverConfig']['loadingStrategy']['settings']['dataSourceIndex']);
    }

    /** an amendment made in the review never met the propose tool */
    public function testTheApprovalRefusesAResolverColumnSentAsAList(): void
    {
        $state = $this->complete();
        $state['resolverConfig']['loadingStrategy'] = ['type' => 'id', 'settings' => ['dataSourceIndex' => ['0']]];

        static::assertStringContainsString(
            'loading strategy must name one source column',
            implode("\n", $this->policy()->problems($state, true))
        );
    }

    /** a section the proposal leaves alone is not judged, broken as it may be */
    public function testAStoredColumnListNobodyTouchesDoesNotRefuseAChange(): void
    {
        $stored = $this->complete();
        $stored['resolverConfig']['loadingStrategy'] = ['type' => 'id', 'settings' => ['dataSourceIndex' => ['0']]];

        $state = $this->builder->build(
            'dealer-feed',
            ['interpreterConfig' => self::XML_INTERPRETER],
            $this->stored($stored),
        );

        static::assertSame('xml', $state['interpreterConfig']['type']);
    }

    /** the kept list is harmless to a strategy that reads no column, and the agent cannot take it out */
    public function testAStrategySwitchAwayFromAStoredColumnListIsProposed(): void
    {
        $stored = $this->complete();
        $stored['resolverConfig']['createLocationStrategy'] = [
            'type' => 'findOrCreateFolder',
            'settings' => ['dataSourceIndex' => ['folder']],
        ];
        $switched = ['type' => 'staticPath', 'settings' => ['path' => '/import']];

        $state = $this->builder->build(
            'dealer-feed',
            ['resolverConfig' => ['createLocationStrategy' => $switched]],
            $this->stored($stored),
        );

        static::assertSame('staticPath', $state['resolverConfig']['createLocationStrategy']['type']);
    }

    /** @return array<string, mixed> */
    private static function row(string $fieldName, string $label = 'VIN'): array
    {
        return [
            'label' => $label,
            'dataSourceIndex' => ['vin'],
            'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => $fieldName]],
        ];
    }

    private function withLoaders(): ImportConfigProposalBuilder
    {
        return new ImportConfigProposalBuilder(
            new ImportConfigVocabulary([]),
            ImportConfigCheckFixture::check(),
            $this->policy(),
        );
    }

    /** @return array<string, mixed> */
    private function complete(): array
    {
        return [
            'loaderConfig' => ['type' => 'asset', 'settings' => ['assetPath' => '/feeds/cars.json']],
            'interpreterConfig' => ['type' => 'json'],
            'resolverConfig' => [
                'dataObjectClassId' => 'CAR',
                'loadingStrategy' => ['type' => 'notLoad'],
                'createLocationStrategy' => ['type' => 'staticPath', 'settings' => ['path' => '/import']],
                'locationUpdateStrategy' => ['type' => 'noChange'],
                'publishingStrategy' => ['type' => 'noChangeUnpublishNew'],
            ],
        ];
    }

    /** @param array<string, mixed> $configuration */
    private function stored(array $configuration): Configuration
    {
        $stored = $this->createStub(Configuration::class);
        $stored->method('getConfiguration')->willReturn($configuration);
        $stored->method('getType')->willReturn(ImportConfigPolicy::CONFIG_TYPE);

        return $stored;
    }

    private function policy(): ImportConfigPolicy
    {
        return new ImportConfigPolicy(
            $this->createStub(ConfigurationServiceInterface::class),
            ImportConfigCheckFixture::check(),
            $this->createStub(StoredConfigurationsInterface::class),
        );
    }
}

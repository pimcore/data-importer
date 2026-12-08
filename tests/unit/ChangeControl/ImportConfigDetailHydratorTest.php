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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit\ChangeControl;

use Codeception\Test\Unit;
use Pimcore\Bundle\ChangeControlBundle\Hydrator\SlotDetail;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectRef;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigProposalPolicyInterface;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationServiceInterface;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigDetailHydrator;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigPolicy;
use Pimcore\Bundle\DataImporterBundle\Settings\LoaderCredentials;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ImportConfigCheckFixture;
use Symfony\Component\Uid\Uuid;

class ImportConfigDetailHydratorTest extends Unit
{
    private const NEW_REMOTE_PATH = '/feeds/new.csv';

    private ImportConfigDetailHydrator $hydrator;

    private SubjectRef $subject;

    protected function _before(): void
    {
        // Change Control is an optional integration this repository cannot install, and the
        // slots come from a Data Hub proposal policy the data-hub constraint admits no release of yet
        if (!class_exists(SlotDetail::class) || !interface_exists(ConfigProposalPolicyInterface::class)) {
            static::markTestSkipped('Change Control bundle or Data Hub proposal lane not installed');
        }

        $this->hydrator = new ImportConfigDetailHydrator(new ImportConfigPolicy(
            $this->createStub(ConfigurationServiceInterface::class),
            ImportConfigCheckFixture::check(),
            $this->createStub(StoredConfigurationsInterface::class),
        ));
        $this->subject = new SubjectRef(ImportConfigPolicy::SUBJECT_TYPE, Uuid::v4(), 'car-import');
    }

    public function testSectionsBecomeTheEditorsOwnSlots(): void
    {
        $slots = $this->hydrator->hydrate($this->subject, $this->configuration());

        static::assertSame(
            ['general', 'dataSource', 'processing', 'execution', 'mapping'],
            array_keys($slots)
        );
    }

    public function testLoaderAndInterpreterShareTheDataSourceSlot(): void
    {
        $slots = $this->hydrator->hydrate($this->subject, $this->configuration());

        static::assertSame([
            'loaderConfig.type',
            'loaderConfig.settings.path',
            'interpreterConfig.type',
        ], array_keys($slots['dataSource']->values));
    }

    /**
     * Addresses are DOCUMENT paths: the merge takes them back as exclude paths, so they have
     * to name a place in the stored tree, not in the editor's form.
     */
    public function testAddressesAreDocumentPathsNotFormPaths(): void
    {
        $slots = $this->hydrator->hydrate($this->subject, $this->configuration());

        static::assertArrayHasKey('general.description', $slots['general']->values);
        static::assertArrayNotHasKey('description', $slots['general']->values);
    }

    public function testScalarLeavesAreRecordsAndTheMappingListIsNot(): void
    {
        $slots = $this->hydrator->hydrate($this->subject, $this->configuration());

        static::assertSame(SlotDetail::SHAPE_RECORD, $slots['general']->shape);
        static::assertSame('import-mapping-list', $slots['mapping']->shape);
    }

    /**
     * The mapping list rides ONE address, whole: a positional address into a list stops being
     * stable the moment a row is inserted, so "the mappings" is the only honest unit here.
     */
    public function testTheMappingListIsOneAddressCarryingEveryRow(): void
    {
        $slots = $this->hydrator->hydrate($this->subject, $this->configuration());

        static::assertSame(['mappingConfig'], array_keys($slots['mapping']->values));
        static::assertCount(2, $slots['mapping']->values['mappingConfig']);
    }

    /** a list is a value, not a branch: its members have no address of their own */
    public function testListsAreKeptWholeRatherThanFlattenedByPosition(): void
    {
        $slots = $this->hydrator->hydrate($this->subject, ['resolverConfig' => ['allowedTypes' => ['a', 'b']]]);

        static::assertSame(['a', 'b'], $slots['resolver']->values['resolverConfig.allowedTypes']);
    }

    public function testASectionTheHydratorDoesNotNameStillReachesTheReviewer(): void
    {
        $slots = $this->hydrator->hydrate($this->subject, ['workspaces' => ['object' => ['read' => true]]]);

        static::assertArrayHasKey('workspaces', $slots);
        static::assertSame(true, $slots['workspaces']->values['workspaces.object.read']);
    }

    public function testTheCreateMarkerIsNoSectionToReview(): void
    {
        $slots = $this->hydrator->hydrate($this->subject, [
            'general' => ['name' => 'car-import'],
            ConfigDocument::CREATE_MARKER => true,
        ]);

        static::assertSame(['general'], array_keys($slots));
    }

    /** a credential is a person's to change in the editor, and a review never clears the create marker */
    public function testDehydrateDropsLoaderCredentialsAndAClearedCreateMarker(): void
    {
        $kept = $this->hydrator->dehydrate(
            $this->subject,
            [
                'loaderConfig.settings.remotePath' => self::NEW_REMOTE_PATH,
                'loaderConfig.settings.password' => 'typed-in-review',
                'loaderConfig.settings.url' => LoaderCredentials::MASK,
                ConfigDocument::CREATE_MARKER => false,
            ],
            ['loaderConfig' => ['type' => 'sftp'], ConfigDocument::CREATE_MARKER => true]
        );

        static::assertSame(['loaderConfig.settings.remotePath' => self::NEW_REMOTE_PATH], $kept);
    }

    public function testDehydrateKeepsOnlyAddressesTheProposedTreeCanTakeBack(): void
    {
        $kept = $this->hydrator->dehydrate(
            $this->subject,
            ['general.description' => 'new', 'invented.leaf' => 'x'],
            ['general' => ['description' => 'old']]
        );

        static::assertSame(['general.description' => 'new'], $kept);
    }

    /** the agent's refine adds what its first proposal left out */
    public function testARefineAddsASectionThePendingProposalDoesNotHave(): void
    {
        $patch = ['general.description' => 'new', 'executionConfig.cronDefinition' => '0 2 * * *'];

        static::assertSame(
            $patch,
            $this->hydrator->dehydrate(
                $this->subject,
                $patch,
                ['general' => ['name' => 'car-import'], ConfigDocument::CREATE_MARKER => true]
            )
        );
    }

    /** a section a refine adds is held to the same rules as one the proposal started with */
    public function testARefineNeverAddsAnUnknownSectionOrALoaderCredential(): void
    {
        $kept = $this->hydrator->dehydrate(
            $this->subject,
            [
                'madeUp.leaf' => 'x',
                'loaderConfig.settings.password' => 'typed-in-review',
                'loaderConfig' => ['type' => 'sftp', 'settings' => ['password' => 'typed-in-review']],
                'loaderConfig.settings.remotePath' => self::NEW_REMOTE_PATH,
            ],
            ['general' => ['name' => 'car-import'], ConfigDocument::CREATE_MARKER => true]
        );

        static::assertSame(['loaderConfig.settings.remotePath' => self::NEW_REMOTE_PATH], $kept);
    }

    /** a create has no tree to filter against: the whole document is the patch */
    public function testDehydrateKeepsEveryLeafWhenNothingIsRecordedYet(): void
    {
        $patch = ['general' => ['name' => 'dealer-feed-import'], 'mappingConfig' => [['label' => 'vin']]];

        static::assertSame($patch, $this->hydrator->dehydrate($this->subject, $patch, []));
    }

    /**
     * @return array<string, mixed>
     */
    private function configuration(): array
    {
        return [
            'general' => ['name' => 'car-import', 'active' => true, 'description' => 'Nightly import'],
            'loaderConfig' => ['type' => 'asset', 'settings' => ['path' => '/Import Test/car-export.json']],
            'interpreterConfig' => ['type' => 'json'],
            'processingConfig' => ['cleanupStrategy' => 'unpublish'],
            'executionConfig' => ['cronDefinition' => '0 2 * * *'],
            'mappingConfig' => [
                ['label' => 'manufacturer', 'dataTarget' => ['type' => 'direct']],
                ['label' => 'mileage', 'dataTarget' => ['type' => 'direct']],
            ],
        ];
    }
}

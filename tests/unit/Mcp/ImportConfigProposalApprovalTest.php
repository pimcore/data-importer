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
use Exception;
use Pimcore\Bundle\ChangeControlBundle\Merge\EditableDataMerge;
use Pimcore\Bundle\ChangeControlBundle\Merge\MergeSaveMode;
use Pimcore\Bundle\ChangeControlBundle\Sdk\Exception\InvalidChangeException;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectHandlerInterface;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectRef;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\ChangeControl\ConfigSubjectHandler;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataHubBundle\Service\AdapterAvailabilityServiceInterface;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationServiceInterface;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigCheck;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigPolicy;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigSubjectHandler;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\HttpLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\PushLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\SftpLoader;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ImportConfigProposalBuilder;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ImportConfigVocabulary;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ProposalRefusedException;
use Pimcore\Bundle\DataImporterBundle\Settings\LoaderCredentials;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ImportConfigCheckFixture;
use Pimcore\Model\UserInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * A proposal as propose_import_config records it, approved through the Data Hub's shared subject.
 */
class ImportConfigProposalApprovalTest extends Unit
{
    private const string NAME = 'sftp-feed';

    private const string REMOTE_PATH = '/feeds/cars.csv';

    private const string HTTPS = 'https://';

    private const string HTTP = 'http://';

    /** @var list<array<string, mixed>> */
    private array $saved = [];

    protected function _before(): void
    {
        // the subject comes from Change Control and a Data Hub proposal lane, both optional here;
        // Change Control is asked first, since loading the Data Hub's handler without it is fatal
        if (!interface_exists(SubjectHandlerInterface::class)
            || !class_exists(MergeSaveMode::class)
            || !class_exists(ConfigSubjectHandler::class)) {
            static::markTestSkipped('Change Control bundle or Data Hub proposal lane not installed');
        }
        $this->saved = [];
    }

    public function testASentLoaderCredentialIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage(
            'loaderConfig.settings.password cannot be proposed. Loader credentials'
        );

        $this->builder(null)->build(
            self::NAME,
            ['loaderConfig' => ['type' => 'sftp', 'settings' => ['password' => 'model-made']]],
            $this->stored($this->sftp()),
        );
    }

    public function testASentPushApiKeyIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('loaderConfig.settings.apiKey cannot be proposed.');

        $document = $this->sftp();
        $document['loaderConfig'] = ['type' => 'push', 'settings' => ['apiKey' => 'model-made']];
        $this->builder(null)->build(self::NAME, $document, null);
    }

    /** the address may carry a token or a password: a person enters it in the editor */
    public function testASentHttpAddressIsRefused(): void
    {
        $this->expectException(ProposalRefusedException::class);
        $this->expectExceptionMessage('loaderConfig.settings.url cannot be proposed.');

        $document = $this->sftp();
        $document['loaderConfig'] = [
            'type' => 'http',
            'settings' => ['schema' => self::HTTPS, 'url' => 'feed.example.com/cars.json?token=model-made'],
        ];
        $this->builder(null)->build(self::NAME, $document, null);
    }

    /** the review never shows a credential, and the approval keeps the one stored */
    public function testAChangeKeepsTheStoredCredentialsOutOfTheStateAndInStorage(): void
    {
        $stored = $this->stored($this->sftp());
        $state = $this->builder($stored)->build(
            self::NAME,
            ['loaderConfig' => ['type' => 'sftp', 'settings' => ['port' => 22, 'remotePath' => '/feeds/new.csv']]],
            $stored,
        );

        static::assertSame(['port' => 22, 'remotePath' => '/feeds/new.csv'], $state['loaderConfig']['settings']);

        $this->handler($stored)->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);

        static::assertSame(
            [
                'port' => 22,
                'remotePath' => '/feeds/new.csv',
                'host' => 'files.example.com',
                'username' => 'feed',
                'password' => 'stored-secret',
            ],
            $this->saved[0]['loaderConfig']['settings']
        );
    }

    /** the review never shows the stored address, and the approval keeps it */
    public function testAnHttpChangeKeepsTheStoredAddressOutOfTheStateAndInStorage(): void
    {
        $document = $this->sftp();
        $address = 'feed:stored-secret@feed.example.com/cars.json?token=stored-token';
        $document['loaderConfig'] = ['type' => 'http', 'settings' => ['schema' => self::HTTPS, 'url' => $address]];
        $stored = $this->stored($document);
        $state = $this->builder($stored)->build(
            self::NAME,
            ['loaderConfig' => ['type' => 'http', 'settings' => ['schema' => self::HTTP]]],
            $stored,
        );

        static::assertSame(['schema' => self::HTTP], $state['loaderConfig']['settings']);

        $this->handler($stored)->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);

        static::assertSame(['schema' => self::HTTP, 'url' => $address], $this->saved[0]['loaderConfig']['settings']);
    }

    /** the review shows a mask for the stored address; an approval carrying it back keeps the address */
    public function testAnApprovalNeverStoresTheMaskOfTheReview(): void
    {
        $document = $this->sftp();
        $address = 'feed.example.com/cars.json?token=stored-token';
        $document['loaderConfig'] = ['type' => 'http', 'settings' => ['schema' => self::HTTPS, 'url' => $address]];
        $stored = $this->stored($document);
        $reviewed = LoaderCredentials::masked($document);
        static::assertSame(LoaderCredentials::MASK, $reviewed['loaderConfig']['settings']['url']);

        $this->handler($stored)->applyMerged($this->subject(), $reviewed, $this->approver(), MergeSaveMode::Publish);

        static::assertSame(['schema' => self::HTTPS, 'url' => $address], $this->saved[0]['loaderConfig']['settings']);
    }

    /** the stored SFTP credentials belong to the SFTP loader: a switch away saves none of them */
    public function testALoaderSwitchSavesNoneOfThePreviousLoadersCredentials(): void
    {
        $stored = $this->stored($this->sftp());
        $state = $this->builder($stored)->build(
            self::NAME,
            ['loaderConfig' => ['type' => 'http', 'settings' => ['schema' => self::HTTPS]]],
            $stored,
        );

        $this->handler($stored)->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);

        static::assertSame(
            ['type' => 'http', 'settings' => ['schema' => self::HTTPS]],
            $this->saved[0]['loaderConfig']
        );
    }

    /**
     * The merge writes null for every setting a switch removes, so the approval is handed keys of
     * the previous type that nobody proposed.
     *
     * @param array<string, mixed> $component the stored section
     * @param array<string, mixed> $switched what the agent proposes for it
     * @param array<string, mixed> $saved the settings the approval saves
     *
     * @dataProvider switches
     */
    public function testASwitchIsApprovedAsTheMergeHandsItOver(
        string $section,
        array $component,
        array $switched,
        array $saved,
    ): void {
        $document = $this->sftp();
        $document[$section] = $component;
        $stored = $this->stored($document);
        $state = $this->builder($stored)->build(self::NAME, [$section => $switched], $stored);
        $handler = $this->handler($stored);
        $merge = new EditableDataMerge($handler->shape($this->subject()));
        $main = $handler->readState($this->subject());
        $merged = $merge->deepOverlay($main, $merge->deltaOf($main, $state));

        $handler->applyMerged($this->subject(), $merged, $this->approver(), MergeSaveMode::Publish);

        static::assertSame($switched['type'], $this->saved[0][$section]['type']);
        static::assertSame($saved, $this->saved[0][$section]['settings']);
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<string, mixed>, array<string, mixed>}> */
    public static function switches(): iterable
    {
        yield 'file format' => [
            'interpreterConfig',
            ['type' => 'csv', 'settings' => ['skipFirstRow' => true, 'delimiter' => ';']],
            ['type' => 'xlsx', 'settings' => ['skipFirstRow' => true, 'sheetName' => 'Cars']],
            ['skipFirstRow' => true, 'delimiter' => null, 'sheetName' => 'Cars'],
        ];
        yield 'loader' => [
            'loaderConfig',
            ['type' => 'asset', 'settings' => ['assetPath' => '/feeds/cars.csv']],
            ['type' => 'push', 'settings' => ['ignoreNotEmptyQueue' => true]],
            ['assetPath' => null, 'ignoreNotEmptyQueue' => true],
        ];
    }

    public function testASwitchToPushSavesNoSftpCredentialAndNoApiKey(): void
    {
        $stored = $this->stored($this->sftp());
        $state = $this->builder($stored)->build(
            self::NAME,
            ['loaderConfig' => ['type' => 'push', 'settings' => ['ignoreNotEmptyQueue' => true]]],
            $stored,
        );

        $this->handler($stored)->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);

        static::assertSame(['ignoreNotEmptyQueue' => true], $this->saved[0]['loaderConfig']['settings']);
    }

    /** two creates of one name share an empty base: the later one must not merge onto the first */
    public function testACreateIsRefusedOnceTheNameWasSavedSince(): void
    {
        // a person enters the credentials in the editor once the configuration exists
        $document = $this->sftp();
        unset($document['general']);
        $document['loaderConfig']['settings'] = ['port' => 22, 'remotePath' => self::REMOTE_PATH];
        $state = $this->builder(null)->build(self::NAME, $document, null);

        $this->expectException(InvalidChangeException::class);
        $this->expectExceptionMessage(
            'The import configuration "sftp-feed" was saved after this proposal to create it was made, '
            . 'so it was not changed. Reject this proposal and propose it again as a change of the saved configuration.'
        );
        $this->handler($this->stored($this->sftp()))
            ->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);
    }

    /** a configuration added empty under the proposed name, as a person in the Data Hub would */
    public function testACreateIsRefusedOnceTheNameWasAddedEmptySince(): void
    {
        $state = $this->builder(null)->build(self::NAME, $this->proposable(), null);

        try {
            $added = ['general' => ['name' => self::NAME, 'type' => ImportConfigPolicy::CONFIG_TYPE]];
            $this->handler($this->stored($added))
                ->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);
            static::fail('the create was applied onto the configuration added since');
        } catch (InvalidChangeException $e) {
            static::assertStringContainsString('was saved after this proposal to create it was made', $e->getMessage());
        }
        static::assertSame([], $this->saved);
    }

    /** the name another adapter holds stays the Data Hub's own refusal */
    public function testACreateOverAnotherAdaptersConfigurationIsLeftToTheDataHub(): void
    {
        $state = $this->builder(null)->build(self::NAME, $this->proposable(), null);
        $foreign = $this->createStub(Configuration::class);
        $foreign->method('getName')->willReturn(self::NAME);
        $foreign->method('getType')->willReturn('graphql');
        $foreign->method('getConfiguration')->willReturn([]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('that name belongs to a graphql configuration');
        $this->handler($foreign)->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);
    }

    public function testACreateUnderAFreeNameIsApplied(): void
    {
        $state = $this->builder(null)->build(self::NAME, $this->proposable(), null);

        $this->handler(null)->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);

        static::assertSame(self::REMOTE_PATH, $this->saved[0]['loaderConfig']['settings']['remotePath']);
    }

    private function builder(?Configuration $stored): ImportConfigProposalBuilder
    {
        return new ImportConfigProposalBuilder(
            new ImportConfigVocabulary([]),
            $this->check(),
            $this->policy($stored),
        );
    }

    /** the subject as the bundle registers it */
    private function handler(?Configuration $stored): SubjectHandlerInterface
    {
        $configurations = $this->createStub(StoredConfigurationsInterface::class);
        $configurations->method('find')->willReturn($stored);

        return new ImportConfigSubjectHandler(
            new ConfigSubjectHandler(
                $this->policy($stored),
                $this->createStub(ConfigurationServiceInterface::class),
                $configurations,
                $this->createStub(AdapterAvailabilityServiceInterface::class),
            ),
            $configurations,
        );
    }

    private function policy(?Configuration $stored): ImportConfigPolicy
    {
        $service = $this->createStub(ConfigurationServiceInterface::class);
        $service->method('updateConfiguration')->willReturnCallback(
            function (string $name, array $configuration): int {
                $this->saved[] = $configuration;

                return 1;
            }
        );
        $configurations = $this->createStub(StoredConfigurationsInterface::class);
        $configurations->method('find')->willReturn($stored);

        return new ImportConfigPolicy($service, $this->check(), $configurations);
    }

    private function check(): ImportConfigCheck
    {
        return ImportConfigCheckFixture::check([
            'sftp' => static fn (): SftpLoader => new SftpLoader(new Filesystem()),
            'push' => static fn (): PushLoader => new PushLoader(new Filesystem()),
            'http' => static fn (): HttpLoader => new HttpLoader(new Filesystem()),
        ]);
    }

    /** @param array<string, mixed> $configuration */
    private function stored(array $configuration): Configuration
    {
        $stored = $this->createStub(Configuration::class);
        $stored->method('getName')->willReturn(self::NAME);
        $stored->method('getType')->willReturn(ImportConfigPolicy::CONFIG_TYPE);
        $stored->method('getConfiguration')->willReturn($configuration);

        return $stored;
    }

    private function subject(): SubjectRef
    {
        return new SubjectRef(ImportConfigPolicy::SUBJECT_TYPE, Uuid::v4(), self::NAME);
    }

    private function approver(): UserInterface
    {
        return $this->createStub(UserInterface::class);
    }

    /**
     * A new configuration as an agent may propose it: without the credentials a person enters.
     *
     * @return array<string, mixed>
     */
    private function proposable(): array
    {
        $document = $this->sftp();
        $document['loaderConfig']['settings'] = ['port' => 22, 'remotePath' => self::REMOTE_PATH];

        return $document;
    }

    /** @return array<string, mixed> */
    private function sftp(): array
    {
        return [
            'general' => ['name' => self::NAME, 'type' => ImportConfigPolicy::CONFIG_TYPE, 'active' => false],
            'loaderConfig' => ['type' => 'sftp', 'settings' => [
                'host' => 'files.example.com',
                'port' => 22,
                'username' => 'feed',
                'password' => 'stored-secret',
                'remotePath' => self::REMOTE_PATH,
            ]],
            'interpreterConfig' => ['type' => 'json'],
            'resolverConfig' => [
                'dataObjectClassId' => ImportConfigCheckFixture::CLASS_ID,
                'loadingStrategy' => ['type' => 'notLoad'],
                'createLocationStrategy' => ['type' => 'staticPath', 'settings' => ['path' => '/import']],
                'locationUpdateStrategy' => ['type' => 'noChange'],
                'publishingStrategy' => ['type' => 'noChangeUnpublishNew'],
            ],
        ];
    }
}

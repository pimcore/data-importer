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
use LogicException;
use Pimcore\Bundle\ChangeControlBundle\Merge\MergeSaveMode;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectHandlerInterface;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectRef;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\ChangeControl\ConfigSubjectHandler;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataHubBundle\Service\AdapterAvailabilityServiceInterface;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationServiceInterface;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigCheck;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigPolicy;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\HttpLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\PushLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\SftpLoader;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ImportConfigProposalBuilder;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ImportConfigVocabulary;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ProposalRefusedException;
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

    /** the stored SFTP credentials belong to the SFTP loader: a switch away saves none of them */
    public function testALoaderSwitchSavesNoneOfThePreviousLoadersCredentials(): void
    {
        $stored = $this->stored($this->sftp());
        $state = $this->builder($stored)->build(
            self::NAME,
            ['loaderConfig' => [
                'type' => 'http',
                'settings' => ['schema' => 'https://', 'url' => 'example.com/feed.json'],
            ]],
            $stored,
        );

        $this->handler($stored)->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);

        static::assertSame(
            ['type' => 'http', 'settings' => ['schema' => 'https://', 'url' => 'example.com/feed.json']],
            $this->saved[0]['loaderConfig']
        );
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
        $document['loaderConfig']['settings'] = ['port' => 22, 'remotePath' => '/feeds/cars.csv'];
        $state = $this->builder(null)->build(self::NAME, $document, null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Propose it again as a change.');
        $this->handler($this->stored($this->sftp()))
            ->applyMerged($this->subject(), $state, $this->approver(), MergeSaveMode::Publish);
    }

    private function builder(?Configuration $stored): ImportConfigProposalBuilder
    {
        return new ImportConfigProposalBuilder(
            new ImportConfigVocabulary([]),
            $this->check(),
            $this->policy($stored),
        );
    }

    private function handler(?Configuration $stored): ConfigSubjectHandler
    {
        $configurations = $this->createStub(StoredConfigurationsInterface::class);
        $configurations->method('find')->willReturn($stored);

        return new ConfigSubjectHandler(
            $this->policy($stored),
            $this->createStub(ConfigurationServiceInterface::class),
            $configurations,
            $this->createStub(AdapterAvailabilityServiceInterface::class),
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
                'remotePath' => '/feeds/cars.csv',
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

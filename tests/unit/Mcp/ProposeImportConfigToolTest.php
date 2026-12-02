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

use Closure;
use Codeception\Test\Unit;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Capability\Attribute\McpTool;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataHubBundle\Service\AdapterAvailabilityServiceInterface;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationServiceInterface;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigPolicy;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ImportConfigProposalBuilder;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ImportConfigVocabulary;
use Pimcore\Bundle\DataImporterBundle\Mcp\Tool\ProposeImportConfigTool;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ImportConfigCheckFixture;
use Pimcore\Bundle\PimcoreAgentBundle\Mcp\McpProposalContext;
use Pimcore\Bundle\PimcoreAgentBundle\Proposal\ProposalResolverInterface;
use Pimcore\Bundle\PimcoreAgentBundle\Proposal\ProposalResolverRegistry;
use Pimcore\Bundle\PimcoreAgentBundle\Proposal\ProposalWidgetEmitter;
use Pimcore\Bundle\PimcoreAgentBundle\Repository\AgentSessionRepository;
use Pimcore\Bundle\PimcoreAgentBundle\Security\BoundSessionReferenceResolver;
use Pimcore\Bundle\PimcoreAgentBundle\Service\AgentSessionServiceInterface;
use Pimcore\Bundle\PimcoreAgentBundle\Service\TaskContextResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Exception\InvalidMcpToolArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Tool\McpToolErrorHandlerInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Authenticator\Mcp\McpAccessTokenAuthenticator;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version\CoauthorContext;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use UnexpectedValueException;

class ProposeImportConfigToolTest extends Unit
{
    /** an XML interpreter the importer can load */
    private const array XML_INTERPRETER = ['type' => 'xml', 'settings' => ['xpath' => '/cars/car', 'schema' => '']];

    private const string SESSION = 'session-7';

    private const string SECRET = 'test-secret';

    /** may configure imports and create Data Importer configurations */
    private const array CREATOR = ['plugin_datahub_config', 'plugin_datahub_adapter_dataImporterDataObject'];

    protected function _before(): void
    {
        // the Agent bundle is an optional integration this repository cannot install
        if (!interface_exists(AgentSessionServiceInterface::class)) {
            static::markTestSkipped('Agent bundle not installed');
        }
    }

    public function testTheDescriptionNamesItsSkillAndTheSkillCarriesTheFormat(): void
    {
        $attribute = (new ReflectionMethod(ProposeImportConfigTool::class, 'execute'))
            ->getAttributes(McpTool::class)[0]->newInstance();
        $path = dirname(__DIR__, 3) . '/src/Resources/skills/data-importer-configuration/SKILL.md';
        $skill = (string) preg_replace('/\s+/u', ' ', (string) file_get_contents($path));

        static::assertStringContainsString('data-importer-configuration skill', $attribute->description);
        static::assertLessThanOrEqual(450, mb_strlen($attribute->description));
        foreach ([
            'It needs a loader, a file format, a target class and the four resolver strategies',
            'A new configuration starts **inactive**',
            '`http`: `{"schema": "https://"}`, schema `https://` or `http://`; the address (`url`) is '
                . 'entered by a person in the editor',
            'Switching the type replaces the settings',
            'Anything you omit keeps its current value',
            'Take names from `list_config_principals`',
            'Empty means open.',
            'read: true',
        ] as $fact) {
            static::assertStringContainsString($fact, $skill);
        }
    }

    public function testAnUnknownNameIsProposedAsNewAndOnlyRecorded(): void
    {
        $recorded = [];
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->once())
            ->method('setProposalData')
            ->willReturnCallback(
                static function (string $session, string $id, array $data, int $user) use (&$recorded): void {
                    $recorded = [$session, $data, $user];
                }
            );

        $result = $this->tool($sessions, static fn (): null => null)
            ->execute('dealer-feed', $this->complete());

        static::assertFalse($result->isError);
        static::assertSame(self::SESSION, $recorded[0]);
        static::assertSame(42, $recorded[2]);
        static::assertTrue($recorded[1]['isNew']);
        static::assertSame('dealer-feed', $recorded[1]['subjectRef']);
        static::assertSame(ImportConfigPolicy::SUBJECT_TYPE, $recorded[1]['subjectType']);
        $builder = new ImportConfigProposalBuilder(
            new ImportConfigVocabulary([]),
            ImportConfigCheckFixture::check(),
            $this->policy(),
        );
        static::assertSame($builder->build('dealer-feed', $this->complete(), null), $recorded[1]['subjectState']);
        // the approval refuses this create once the name has been saved meanwhile
        static::assertTrue($recorded[1]['subjectState'][ConfigDocument::CREATE_MARKER]);
        static::assertSame('dealer-feed', $this->payload($result)['name']);
    }

    public function testAChangeToAStoredConfigurationIsNotNewAndWritesNothing(): void
    {
        $stored = $this->createMock(Configuration::class);
        $stored->method('getName')->willReturn('dealer-feed');
        $stored->method('getType')->willReturn(ImportConfigPolicy::CONFIG_TYPE);
        $stored->method('getConfiguration')->willReturn($this->complete());
        $stored->method('isAllowed')->willReturnCallback(
            static fn (string $type, ?User $user): bool => $type === 'read' && $user?->getId() === 42
        );
        $stored->expects($this->never())->method('save');

        $recorded = [];
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->once())
            ->method('setProposalData')
            ->willReturnCallback(static function (string $session, string $id, array $data) use (&$recorded): void {
                $recorded = $data;
            });

        $result = $this->tool($sessions, static fn (): Configuration => $stored)
            ->execute('dealer-feed', ['interpreterConfig' => self::XML_INTERPRETER]);

        static::assertFalse($result->isError);
        static::assertFalse($recorded['isNew']);
        static::assertSame('xml', $recorded['subjectState']['interpreterConfig']['type']);
        static::assertArrayNotHasKey(ConfigDocument::CREATE_MARKER, $recorded['subjectState']);
    }

    /** the create permission is for new configurations only: a readable one may be changed without it */
    public function testAChangeToAReadableConfigurationNeedsNoCreatePermission(): void
    {
        $stored = $this->createStub(Configuration::class);
        $stored->method('getName')->willReturn('dealer-feed');
        $stored->method('getType')->willReturn(ImportConfigPolicy::CONFIG_TYPE);
        $stored->method('getConfiguration')->willReturn($this->complete());
        $stored->method('isAllowed')->willReturnCallback(static fn (string $type): bool => $type === 'read');

        $recorded = [];
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->once())
            ->method('setProposalData')
            ->willReturnCallback(static function (string $session, string $id, array $data) use (&$recorded): void {
                $recorded = $data;
            });

        $result = $this->tool($sessions, static fn (): Configuration => $stored, permissions: ['plugin_datahub_config'])
            ->execute('dealer-feed', ['interpreterConfig' => self::XML_INTERPRETER]);

        static::assertFalse($result->isError);
        static::assertFalse($recorded['isNew']);
        static::assertSame('Proposed changes to the dealer-feed configuration', $recorded['label']);
    }

    /** names are unique across adapters: another adapter's document must never reach a review */
    public function testANameTakenByAnotherAdaptersConfigurationIsRefused(): void
    {
        $foreign = $this->createStub(Configuration::class);
        $foreign->method('getName')->willReturn('vendor-api');
        $foreign->method('getType')->willReturn('graphql');
        $foreign->method('getConfiguration')->willReturn([
            'general' => ['name' => 'vendor-api', 'type' => 'graphql'],
            'security' => ['method' => 'datahub_apikey', 'apikey' => ['stored-key']],
        ]);

        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $result = $this->tool($sessions, static fn (): Configuration => $foreign)->execute('vendor-api', '{}');

        static::assertTrue($result->isError);
        static::assertSame(
            'The name "vendor-api" is taken by another Data Hub configuration: choose another name.',
            $this->payload($result)['error']
        );
    }

    /** a configuration the user may not open must not show through the card label or the review */
    public function testAConfigurationTheUserMayNotReadIsAnsweredAsMissing(): void
    {
        $hidden = $this->createMock(Configuration::class);
        $hidden->method('getName')->willReturn('QA-hidden');
        $hidden->method('getType')->willReturn(ImportConfigPolicy::CONFIG_TYPE);
        $hidden->method('isAllowed')->willReturn(false);
        $hidden->expects($this->never())->method('getConfiguration');

        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $result = $this->tool($sessions, static fn (): Configuration => $hidden)
            ->execute('QA-hidden', ['interpreterConfig' => self::XML_INTERPRETER]);

        static::assertTrue($result->isError);
        static::assertSame(
            ['error' => 'No import configuration named "QA-hidden".', 'code' => 'invalid_request'],
            $this->payload($result)
        );
    }

    public function testACreateWithoutTheCreatePermissionIsRefused(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $result = $this->tool($sessions, static fn (): null => null, permissions: ['plugin_datahub_config'])
            ->execute('dealer-feed', $this->complete());

        static::assertTrue($result->isError);
        static::assertSame(
            ['error' => 'Missing permission to create an import configuration.', 'code' => 'invalid_request'],
            $this->payload($result)
        );
    }

    public function testADataHubAdminMayProposeACreate(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->once())->method('setProposalData');

        $result = $this->tool(
            $sessions,
            static fn (): null => null,
            permissions: ['plugin_datahub_config', 'plugin_datahub_admin'],
        )->execute('dealer-feed', $this->complete());

        static::assertFalse($result->isError);
    }

    /** as in the Data Hub, a switched-off adapter is unavailable to admins too */
    public function testADisabledAdapterIsRefusedBeforeAnythingIsRead(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');
        $find = static fn (): never => throw new UnexpectedValueException('must not be read');

        $result = $this->tool(
            $sessions,
            $find,
            permissions: ['plugin_datahub_config', 'plugin_datahub_admin'],
            adapterEnabled: false,
        )->execute('dealer-feed', $this->complete());

        static::assertTrue($result->isError);
        static::assertSame(
            [
                'error' => 'The dataImporterDataObject adapter is not enabled on this installation.',
                'code' => 'not_found',
            ],
            $this->payload($result)
        );
    }

    public function testACurrentUserThatIsNoPimcoreUserRecordsNothing(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $result = $this->tool($sessions, static fn (): null => null, pimcoreUser: false)
            ->execute('dealer-feed', $this->complete());

        static::assertTrue($result->isError);
        static::assertSame('permission_denied', $this->payload($result)['code']);
    }

    public function testAFailedReadIsAnErrorNotANewConfiguration(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $failingRead = static fn (): never => throw new UnexpectedValueException('storage unavailable');
        $result = $this->tool($sessions, $failingRead)->execute('dealer-feed', $this->complete());

        static::assertTrue($result->isError);
        static::assertSame('internal_error', $this->payload($result)['code']);
    }

    public function testAnArgumentErrorIsAnInvalidRequestNotAnInternalError(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $badArgument = static fn (): never => throw new InvalidMcpToolArgumentException('name must not be empty');
        $result = $this->tool($sessions, $badArgument)->execute('dealer-feed', $this->complete());

        static::assertTrue($result->isError);
        static::assertSame('invalid_request', $this->payload($result)['code']);
    }

    public function testARefusalComesBackAsAnErrorAndRecordsNothing(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $result = $this->tool($sessions, static fn (): null => null)
            ->execute('dealer-feed', ['loaderConfig' => ['type' => 'asset']]);

        static::assertTrue($result->isError);
        static::assertSame('invalid_request', $this->payload($result)['code']);
        static::assertStringContainsString('A new configuration needs', $this->payload($result)['error']);
    }

    public function testAUserWhoMayNotConfigureImportsIsRefused(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $result = $this->tool($sessions, static fn (): null => null, permissions: [])
            ->execute('dealer-feed', $this->complete());

        static::assertTrue($result->isError);
        static::assertSame('permission_denied', $this->payload($result)['code']);
    }

    public function testACallOutsideAChatSessionRecordsNothing(): void
    {
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method('setProposalData');

        $result = $this->tool($sessions, static fn (): null => null, session: null)
            ->execute('dealer-feed', $this->complete());

        static::assertTrue($result->isError);
        static::assertSame('No chat session context.', $this->payload($result)['error']);
    }

    public function testInAConfiguredMcpServerTheProposalGoesToTheServersSession(): void
    {
        $recorded = [];
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->once())
            ->method('setProposalData')
            ->willReturnCallback(
                static function (string $session) use (&$recorded): void {
                    $recorded[] = $session;
                }
            );

        $result = $this->tool($sessions, static fn (): null => null, session: null, mcpServer: 'erp-sync')
            ->execute('dealer-feed', $this->complete());

        static::assertFalse($result->isError);
        static::assertSame([McpProposalContext::sessionIdOf(self::SECRET, 42, 'erp-sync')], $recorded);
    }

    /** @param list<string> $permissions */
    private function tool(
        AgentSessionServiceInterface $sessions,
        Closure $find,
        array $permissions = self::CREATOR,
        ?string $session = self::SESSION,
        ?string $mcpServer = null,
        bool $adapterEnabled = true,
        bool $pimcoreUser = true,
    ): ProposeImportConfigTool {
        if ($pimcoreUser) {
            $user = new User();
            $user->setId(42);
            $user->setPermissions($permissions);
        } else {
            $user = $this->createStub(UserInterface::class);
            $user->method('isAllowed')->willReturn(true);
            $user->method('getId')->willReturn(42);
        }
        $adapters = $this->createStub(AdapterAvailabilityServiceInterface::class);
        $adapters->method('isEnabled')->willReturnCallback(
            static fn (string $type): bool => $adapterEnabled && $type === ImportConfigPolicy::CONFIG_TYPE
        );
        $security = $this->createStub(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);

        $resolver = $this->createStub(ProposalResolverInterface::class);
        $resolver->method('getType')->willReturn('subject-update');
        $resolver->method('getWidgetType')->willReturn('proposal-subject');

        $request = new Request();
        $request->attributes->set(McpAccessTokenAuthenticator::REQUEST_ATTR_REFERENCE, $session);
        $requests = new RequestStack();
        $requests->push($request);
        $mcpContext = null;
        if ($mcpServer !== null) {
            // an external client's call to a Studio MCP server
            $request->attributes->set('_route', McpProposalContext::SERVER_ROUTE);
            $request->attributes->set(McpProposalContext::SERVER_ROUTE_SLUG, $mcpServer);
            $mcpSessions = $this->createStub(AgentSessionRepository::class);
            $mcpSessions->method('createMcpSessionIfMissing')->willReturn(true);
            $mcpContext = new McpProposalContext(
                $requests,
                new CoauthorContext(),
                $security,
                $mcpSessions,
                self::SECRET,
            );
        }

        $errors = $this->createStub(McpToolErrorHandlerInterface::class);
        $errors->method('handle')->willReturn('Something went wrong.');

        return new ProposeImportConfigTool(
            $sessions,
            new ProposalWidgetEmitter(
                new ProposalResolverRegistry([$resolver]),
                $this->createStub(TaskContextResolverInterface::class),
            ),
            new BoundSessionReferenceResolver($requests, $mcpContext),
            $security,
            $errors,
            new ImportConfigProposalBuilder(
                new ImportConfigVocabulary([]),
                ImportConfigCheckFixture::check(),
                $this->policy(),
            ),
            $adapters,
            $find,
        );
    }

    /** @return array<string, mixed> */
    private function payload(CallToolResult $result): array
    {
        $content = $result->content[0];
        static::assertInstanceOf(TextContent::class, $content);

        return json_decode($content->text, true, flags: JSON_THROW_ON_ERROR);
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

    private function policy(): ImportConfigPolicy
    {
        return new ImportConfigPolicy(
            $this->createStub(ConfigurationServiceInterface::class),
            ImportConfigCheckFixture::check(),
            $this->createStub(StoredConfigurationsInterface::class),
        );
    }
}

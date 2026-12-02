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

namespace Pimcore\Bundle\DataImporterBundle\Mcp\Tool;

use function bin2hex;
use Closure;
use function is_string;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Service\AdapterAvailabilityServiceInterface;
use Pimcore\Bundle\DataHubBundle\Utils\Constants\PermissionConstants as DataHubPermissions;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigPolicy;
use Pimcore\Bundle\PimcoreAgentBundle\Proposal\ProposalWidgetEmitter;
use Pimcore\Bundle\PimcoreAgentBundle\Security\BoundSessionReferenceResolver;
use Pimcore\Bundle\PimcoreAgentBundle\Service\AgentSessionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Tool\McpToolErrorHandlerInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use function random_bytes;
use function sprintf;
use Throwable;

/**
 * Proposes an import configuration — a change to one, or a new one — instead of writing it.
 *
 * The configuration rides a change set the user reviews field by field, so a dropped mapping
 * is seen before the next import runs without it. Registered only when both an MCP host and
 * the Change Control bundle are installed — without the latter there is no lane to propose
 * onto and the direct-write tools are the only ones that make sense.
 *
 * @internal
 */
final readonly class ProposeImportConfigTool
{
    use DataImporterToolHelper;

    private const string TOOL_NAME = 'propose_import_config';

    private const string PROPOSAL_TYPE = 'subject-update';

    private const string CODE_NOT_FOUND = 'not_found';

    public function __construct(
        private AgentSessionServiceInterface $sessionService,
        private ProposalWidgetEmitter $widgetEmitter,
        private BoundSessionReferenceResolver $boundSessionReferenceResolver,
        private SecurityServiceInterface $securityService,
        private McpToolErrorHandlerInterface $errorHandler,
        private ImportConfigProposalBuilder $proposals,
        private AdapterAvailabilityServiceInterface $adapters,
        /** the configuration stored under a name, null when there is none */
        private ?Closure $find = null,
    ) {
    }

    #[McpTool(
        name: self::TOOL_NAME,
        title: 'Propose Import Configuration Changes',
        description: 'Load the data-importer-configuration skill before the first call. Propose a Data '
            . 'Importer configuration: a change to an existing one, or a new one under an unused name. '
            . 'Does NOT write. Read it with get_import_config first and send the COMPLETE document back '
            . 'with your changes applied, without the withheld paths; for a new one, copy a '
            . 'similar configuration and adjust it. '
            . 'Returns {proposalId, name}; end your turn after a successful proposal.',
        annotations: new ToolAnnotations(
            readOnlyHint: false,
            destructiveHint: false,
            idempotentHint: false,
            openWorldHint: false,
        )
    )]
    public function execute(
        #[Schema(
            type: 'string',
            description: 'Name of the configuration: an existing one to change, or a new one to create.'
        )]
        string $name,
        #[Schema(
            type: 'string',
            description: 'The complete configuration as JSON or YAML: general, loaderConfig, '
                . 'interpreterConfig, resolverConfig, processingConfig, mappingConfig, executionConfig '
                . 'and permissions. Take permission names from list_config_principals.'
        )]
        array|string $configuration,
        #[Schema(type: 'string', description: 'One sentence for the review card.')]
        ?string $summary = null,
    ): CallToolResult {
        $denied = $this->denyIfNotAllowed($this->securityService);
        if ($denied !== null) {
            return $denied;
        }
        // a disabled adapter type is unavailable to everyone, admins included, as in the Data Hub
        if (!$this->adapters->isEnabled(ImportConfigPolicy::CONFIG_TYPE)) {
            return $this->errorResult(
                sprintf('The %s adapter is not enabled on this installation.', ImportConfigPolicy::CONFIG_TYPE),
                self::CODE_NOT_FOUND
            );
        }

        try {
            // the chat's session, or in a configured MCP server the acting user's session on that server
            $sessionId = $this->boundSessionReferenceResolver->resolveProposalContext();
            if ($sessionId === null) {
                return $this->errorResult('No chat session context.');
            }

            $user = $this->securityService->getCurrentUser();
            if (!$user instanceof User) {
                return $this->errorResult(
                    'Missing permission to propose import configurations.',
                    self::CODE_PERMISSION_DENIED
                );
            }

            $existing = $this->load($name);
            $this->assertMayPropose($user, $name, $existing);
            $state = $this->proposals->build($name, $configuration, $existing);

            $proposalId = bin2hex(random_bytes(16));
            $label = $existing === null
                ? sprintf('A new %s configuration', $name)
                : sprintf('Proposed changes to the %s configuration', $name);

            $this->sessionService->setProposalData($sessionId, $proposalId, [
                'proposalType' => self::PROPOSAL_TYPE,
                'subjectType' => ImportConfigPolicy::SUBJECT_TYPE,
                'subjectRef' => $name,
                'subjectState' => $state,
                'label' => $label,
                // the card and the review title say "new" rather than "changed" on this
                'isNew' => $existing === null,
            ], (int) $user->getId());

            $result = ['proposalId' => $proposalId, 'name' => $name];
            $result += $this->widgetEmitter->buildAutoEmit(
                self::PROPOSAL_TYPE,
                [$proposalId],
                $summary ?? $label,
                null,
                $sessionId,
            );

            return $this->successResult($result);
        } catch (ProposalRefusedException $e) {
            return $this->errorResult($e->getMessage());
        } catch (Throwable $e) {
            return $this->handledError($this->errorHandler, $e, self::TOOL_NAME, ['name' => $name]);
        }
    }

    /**
     * @throws ProposalRefusedException
     */
    private function load(string $name): ?Configuration
    {
        // only a name nothing is stored under creates: a failed read is an error, never "new"
        $configuration = ($this->find ?? Configuration::getByName(...))($name);
        if (!is_string($configuration?->getName())) {
            return null;
        }

        // names are unique across adapters: another adapter's configuration is never folded into a proposal
        if ($configuration->getType() !== ImportConfigPolicy::CONFIG_TYPE) {
            throw new ProposalRefusedException(sprintf(
                'The name "%s" is taken by another Data Hub configuration: choose another name.',
                $name,
            ));
        }

        return $configuration;
    }

    /**
     * The Data Hub's own checks: a configuration the user may not open does not exist for them,
     * and an agent proposes no create its user could not make by hand.
     *
     * @throws ProposalRefusedException
     */
    private function assertMayPropose(User $user, string $name, ?Configuration $existing): void
    {
        if ($existing !== null) {
            if (!$existing->isAllowed(DataHubPermissions::PLUGIN_DATA_HUB_PERMISSION_READ, $user)) {
                throw new ProposalRefusedException(sprintf('No import configuration named "%s".', $name));
            }

            return;
        }

        $createPermission = DataHubPermissions::PLUGIN_DATA_HUB_ADAPTER_PREFIX . ImportConfigPolicy::CONFIG_TYPE;
        if (!$user->isAllowed(DataHubPermissions::PLUGIN_DATA_HUB_ADMIN) && !$user->isAllowed($createPermission)) {
            throw new ProposalRefusedException('Missing permission to create an import configuration.');
        }
    }
}

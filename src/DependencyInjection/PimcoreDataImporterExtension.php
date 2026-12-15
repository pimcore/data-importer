<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\DependencyInjection;

use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckHandler;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileInspector;
use Pimcore\Bundle\DataHubBundle\DependencyInjection\ConfigProposalLane;
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\XlsxFileInterpreter;
use Pimcore\Bundle\DataImporterBundle\EventListener\DataImporterListener;
use Pimcore\Bundle\DataImporterBundle\Maintenance\RestartQueueWorkersTask;
use Pimcore\Bundle\DataImporterBundle\Mapping\Suggestion\AiSuggestionStage;
use Pimcore\Bundle\DataImporterBundle\Messenger\DataImporterHandler;
use Pimcore\Contracts\ChangeControl\BranchServiceInterface;
use Pimcore\Contracts\ChangeControl\MergeProblemCode;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

/**
 * This is the class that loads and manages your bundle configuration.
 *
 * @link http://symfony.com/doc/current/cookbook/bundles/extension.html
 *
 * @internal
 */
final class PimcoreDataImporterExtension extends Extension implements PrependExtensionInterface
{
    /**
     * {@inheritdoc}
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $loader = new Loader\YamlFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.yml');
        // usage.* telemetry provider; core extension point guaranteed by the composer constraint
        $loader->load('telemetry.yaml');
        $loader->load('studio_backend.yaml');
        // a core without the change control contract, or without its problem codes, has no branch to write into
        if (interface_exists(BranchServiceInterface::class) && enum_exists(MergeProblemCode::class)) {
            $loader->load('studio_backend_change_control.yaml');
        }

        $queue = $config['messenger_queue_processing'];
        $definition = $container->getDefinition(DataImporterHandler::class);
        $definition->setArgument('$workerCountLifeTime', $queue['worker_count_lifetime']);
        $definition->setArgument('$workerItemCount', $queue['worker_item_count']);
        $definition->setArgument('$workerCountParallel', $queue['worker_count_parallel']);

        $definition = $container->getDefinition(XlsxFileInterpreter::class);
        $definition->setArgument(
            '$windowedReadCellThreshold',
            $config['xlsx_interpreter']['windowed_read_cell_threshold']
        );

        // a parameter too: the walkthrough script must not take rows that went to the workers
        $container->setParameter(
            'pimcore_data_importer.messenger_queue_processing.activated',
            $config['messenger_queue_processing']['activated']
        );

        $definition = $container->getDefinition(DataImporterListener::class);
        $definition->setArgument('$messengerQueueActivated', $queue['activated']);

        // proposals ride Change Control and are authored by an agent, both optional peers; the
        // lane itself only ships with a Data Hub recent enough to have it
        if (class_exists(ConfigProposalLane::class) && ConfigProposalLane::canReview($container)) {
            $loader->load('services/change_control.yml');
        }
        if (self::canPropose($container)) {
            $loader->load('services/mcp.yml');
        }

        $definition = $container->getDefinition(RestartQueueWorkersTask::class);
        $definition->setArgument('$messengerQueueActivated', $config['messenger_queue_processing']['activated']);

        $container->getDefinition(FileInspector::class)
            ->setArgument('$maxCells', $config['ad_hoc_import']['xlsx']['max_cells']);

        $definition = $container->getDefinition(AiSuggestionStage::class);
        $definition->setArgument('$enabled', $config['mapping_suggestions']['ai']['enabled']);
        $definition->setArgument('$sendSampleValues', $config['mapping_suggestions']['ai']['send_sample_values']);
    }

    public function prepend(ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader(
            $container,
            new FileLocator(__DIR__ . '/../Resources/config')
        );

        if ($container->hasExtension('doctrine_migrations')) {
            $loader->load('doctrine_migrations.yml');
        }

        // The Pimcore Agent Bundle reads agent skills from pimcore_agent.skills.paths.
        // Contributing the path here, guarded on the extension being registered, keeps the
        // integration optional: this bundle must not depend on the agent bundle.
        if ($container->hasExtension('pimcore_agent')) {
            $agentConfig = ['skills' => ['paths' => [__DIR__ . '/../Resources/skills']]];

            // the Configuration agent takes its configuration kinds from the bundles that own them
            if (self::canPropose($container) && self::takesAgentContributions($container)) {
                $agentConfig['agents'] = ['contributions' => ['configuration' => [
                    'pimcoreMcpServers' => ['pimcore-data-importer-read', 'pimcore-data-importer-propose'],
                    'skills' => ['data-importer-configuration'],
                ]]];
            }

            $container->prependExtensionConfig('pimcore_agent', $agentConfig);
        }

        $loader->load('studio_ui.yaml');
        $loader->load('pimcore/studio_backend.yaml');

        // its own context: a failed check fails its job run without stopping the workers, whatever the default
        if ($container->hasExtension('pimcore_generic_execution_engine')) {
            $container->prependExtensionConfig('pimcore_generic_execution_engine', [
                'execution_context' => [CheckHandler::CONTEXT => ['error_handling' => 'continue_on_error']],
            ]);
        }

        // the agent bundle is optional: with it, the mapping suggestions' agent is available
        if ($container->hasExtension('pimcore_agent')) {
            $container->prependExtensionConfig('pimcore_agent', [
                'agents' => ['paths' => [dirname(__DIR__) . '/Resources/config/agents']],
            ]);
        }
    }

    private static function canPropose(ContainerBuilder $container): bool
    {
        return class_exists(ConfigProposalLane::class) && ConfigProposalLane::canPropose($container);
    }

    /** an agent bundle released before the contributions node rejects the key */
    private static function takesAgentContributions(ContainerBuilder $container): bool
    {
        $extension = $container->getExtension('pimcore_agent');
        $configuration = $extension instanceof ConfigurationExtensionInterface
            ? $extension->getConfiguration([], $container)
            : null;
        if (!$configuration instanceof ConfigurationInterface) {
            return false;
        }

        $root = $configuration->getConfigTreeBuilder()->buildTree();
        $agents = $root instanceof ArrayNode ? ($root->getChildren()['agents'] ?? null) : null;

        return $agents instanceof ArrayNode && isset($agents->getChildren()['contributions']);
    }
}

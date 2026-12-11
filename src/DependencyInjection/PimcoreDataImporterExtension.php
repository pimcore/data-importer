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
use Pimcore\Bundle\DataImporterBundle\EventListener\DataImporterListener;
use Pimcore\Bundle\DataImporterBundle\Maintenance\RestartQueueWorkersTask;
use Pimcore\Bundle\DataImporterBundle\Mapping\Suggestion\AiSuggestionStage;
use Pimcore\Bundle\DataImporterBundle\Messenger\DataImporterHandler;
use Pimcore\Contracts\ChangeControl\BranchServiceInterface;
use Pimcore\Contracts\ChangeControl\MergeProblemCode;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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

        $definition = $container->getDefinition(DataImporterHandler::class);
        $definition->setArgument('$workerCountLifeTime', $config['messenger_queue_processing']['worker_count_lifetime']);
        $definition->setArgument('$workerItemCount', $config['messenger_queue_processing']['worker_item_count']);
        $definition->setArgument('$workerCountParallel', $config['messenger_queue_processing']['worker_count_parallel']);

        // a parameter too: the walkthrough script must not take rows that went to the workers
        $container->setParameter(
            'pimcore_data_importer.messenger_queue_processing.activated',
            $config['messenger_queue_processing']['activated']
        );

        $definition = $container->getDefinition(DataImporterListener::class);
        $definition->setArgument('$messengerQueueActivated', $config['messenger_queue_processing']['activated']);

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
}

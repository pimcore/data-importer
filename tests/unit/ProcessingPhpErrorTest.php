<?php declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit;

use Codeception\Test\Unit;
use Error;
use Pimcore\Bundle\DataImporterBundle\Cleanup\CleanupStrategyFactory;
use Pimcore\Bundle\DataImporterBundle\Cleanup\CleanupStrategyInterface;
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\DeltaChecker\DeltaChecker;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfiguration;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfigurationFactory;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportProcessingService;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportStopper;
use Pimcore\Bundle\DataImporterBundle\Queue\QueueService;
use Pimcore\Bundle\DataImporterBundle\Resolver\Load\LoadStrategyInterface;
use Pimcore\Bundle\DataImporterBundle\Resolver\Resolver;
use Pimcore\Bundle\DataImporterBundle\Resolver\ResolverFactory;
use Pimcore\Model\Element\ElementInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * A PHP \Error (not only an Exception) while a queue entry is processed or cleaned up has to be written to the import
 * log and must not escape: the queue entry is removed either way, and an escaping error leaves the worker slot
 * occupied, so further imports stall.
 */
class ProcessingPhpErrorTest extends Unit
{
    use StubbedImportKernelTrait;

    private const QUEUE_ENTRY_ID = 7;

    public function testErrorWhileProcessingAQueueEntryIsLogged(): void
    {
        $this->queueEntry = $this->queueEntry(ImportProcessingService::JOB_TYPE_PROCESS, '{"0":"row"}');

        $this->createService()->processQueueItem(self::QUEUE_ENTRY_ID);

        $this->assertCount(1, $this->loggedErrors);
        $this->assertStringContainsString('$label of type string', $this->loggedErrors[0][0]);
        $this->assertSame(self::COMPONENT, $this->loggedErrors[0][1]['component']);
        $this->assertSame([self::QUEUE_ENTRY_ID], $this->deletedIds);
    }

    public function testErrorWhileCleaningUpAnElementIsLoggedWithTheElement(): void
    {
        $this->queueEntry = $this->queueEntry(ImportProcessingService::JOB_TYPE_CLEANUP, 'the-identifier');
        $element = $this->createStub(ElementInterface::class);

        $loadingStrategy = $this->createStub(LoadStrategyInterface::class);
        $loadingStrategy->method('loadElementByIdentifier')->willReturn($element);
        $resolver = (new \ReflectionClass(Resolver::class))->newInstanceWithoutConstructor();
        $resolver->setLoadingStrategy($loadingStrategy);

        $cleanupStrategy = $this->createStub(CleanupStrategyInterface::class);
        $cleanupStrategy->method('doCleanup')->willThrowException(new Error('cleanup broke'));

        // resolver and mapping are cached per configuration: preset them to get as far as the cleanup
        $service = $this->createService(['delete' => $cleanupStrategy]);
        (new \ReflectionProperty($service, 'resolverCache'))->setValue($service, [self::CONFIG_NAME => $resolver]);
        (new \ReflectionProperty($service, 'mappingConfigurationCache'))
            ->setValue($service, [self::CONFIG_NAME => [new MappingConfiguration()]]);

        $service->processQueueItem(self::QUEUE_ENTRY_ID);

        $this->assertCount(1, $this->loggedErrors);
        $this->assertSame('Error cleaning up element: cleanup broke', $this->loggedErrors[0][0]);
        $this->assertSame($element, $this->loggedErrors[0][1]['relatedObject']);
        $this->assertSame([self::QUEUE_ENTRY_ID], $this->deletedIds);
    }

    private function createService(array $cleanupStrategies = []): ImportProcessingService
    {
        $service = new ImportProcessingService(
            new QueueService(),
            new MappingConfigurationFactory(new MappingConfiguration(), [], []),
            (new \ReflectionClass(ResolverFactory::class))->newInstanceWithoutConstructor(),
            new CleanupStrategyFactory($cleanupStrategies),
            $this->createApplicationLogger(),
            new EventDispatcher(),
            new ImportStopper(
                new QueueService(),
                (new \ReflectionClass(DeltaChecker::class))->newInstanceWithoutConstructor()
            ),
            static fn () => static::fail('no ad hoc rows here'),
        );
        $service->setLogger(new NullLogger());

        return $service;
    }

    private function queueEntry(string $jobType, string $data): array
    {
        return ['configName' => self::CONFIG_NAME, 'userOwner' => 0, 'jobType' => $jobType, 'data' => $data];
    }
}

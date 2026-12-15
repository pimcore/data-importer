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
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\DeltaChecker\DeltaChecker;
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\InterpreterFactory;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\DataLoaderFactory;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\DataLoaderInterface;
use Pimcore\Bundle\DataImporterBundle\Processing\ExecutionService;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportPreparationService;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportStopper;
use Pimcore\Bundle\DataImporterBundle\Queue\QueueService;
use Pimcore\Bundle\DataImporterBundle\Resolver\ResolverFactory;
use Pimcore\Bundle\DataImporterBundle\Settings\ConfigurationPreparationService;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * A PHP \Error during import preparation has to be written to the import log like an Exception and must not escape:
 * console and cron runs go on with the next configuration.
 */
class PreparationPhpErrorTest extends Unit
{
    use StubbedImportKernelTrait;

    public function testErrorDuringImportPreparationIsLogged(): void
    {
        $loader = $this->createStub(DataLoaderInterface::class);
        $loader->method('loadData')->willThrowException(new Error('loader broke'));

        // the preparation fails while loading the source data, before the three uninitialized services are used
        $service = new ImportPreparationService(
            (new \ReflectionClass(ResolverFactory::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(InterpreterFactory::class))->newInstanceWithoutConstructor(),
            new DataLoaderFactory(['broken' => $loader]),
            new QueueService(),
            $this->createApplicationLogger(),
            new ConfigurationPreparationService(),
            (new \ReflectionClass(ExecutionService::class))->newInstanceWithoutConstructor(),
            new EventDispatcher(),
            new ImportStopper(
                new QueueService(),
                (new \ReflectionClass(DeltaChecker::class))->newInstanceWithoutConstructor()
            )
        );
        $service->setLogger(new NullLogger());

        $this->assertFalse($service->prepareImport(self::CONFIG_NAME));
        $this->assertCount(1, $this->loggedErrors);
        $this->assertSame('Error preparing Import: loader broke', $this->loggedErrors[0][0]);
        $this->assertSame(self::COMPONENT, $this->loggedErrors[0][1]['component']);
    }
}

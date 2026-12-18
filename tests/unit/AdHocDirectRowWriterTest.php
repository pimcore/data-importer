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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\DirectRowWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RowWrite;
use Pimcore\Bundle\DataImporterBundle\Event\DataObject\PostSaveEvent;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Model\DataObject\Concrete;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

class AdHocDirectRowWriterTest extends Unit
{
    public function testAnObjectIsSavedAsTheUserAndPostSaveFollowsWithoutAConfigurationName(): void
    {
        $calls = [];
        $object = $this->createMock(Concrete::class);
        $object->expects($this->once())
            ->method('setUserModification')
            ->with(AdHocRunFixtures::USER_ID)
            ->willReturnSelf();
        $object->expects($this->never())->method('setUserOwner');
        $object->expects($this->once())->method('save')->willReturnCallback(static function () use (&$calls, $object) {
            $calls[] = 'save';

            return $object;
        });

        $events = new EventDispatcher();
        $seen = null;
        $events->addListener(PostSaveEvent::class, static function (PostSaveEvent $event) use (&$calls, &$seen): void {
            $calls[] = 'post';
            $seen = $event;
        });

        (new DirectRowWriter($events, new NullLogger(), self::searchIndex()))->write(
            new RowWrite($object, ['sku' => 'SKU-1'], false, AdHocRunFixtures::user())
        );

        $this->assertSame(['save', 'post'], $calls);
        $this->assertSame('', $seen->getConfigName());
        $this->assertSame(['sku' => 'SKU-1'], $seen->getRawData());
        $this->assertSame($object, $seen->getDataObject());
    }

    public function testANewObjectBelongsToTheUser(): void
    {
        $object = $this->createMock(Concrete::class);
        $object->expects($this->once())->method('setUserOwner')->with(AdHocRunFixtures::USER_ID)->willReturnSelf();
        $object->method('setUserModification')->willReturnSelf();

        (new DirectRowWriter(new EventDispatcher(), new NullLogger(), self::searchIndex()))
            ->write(new RowWrite($object, [], true, AdHocRunFixtures::user()));
    }

    public function testAFailedSaveSendsNoPostSave(): void
    {
        $object = $this->createStub(Concrete::class);
        $object->method('setUserModification')->willReturnSelf();
        $object->method('save')->willThrowException(new \RuntimeException('no'));
        $events = new EventDispatcher();
        $events->addListener(PostSaveEvent::class, function (): void {
            $this->fail('nothing was saved');
        });

        $write = new RowWrite($object, [], false, AdHocRunFixtures::user());

        $this->expectException(\RuntimeException::class);
        (new DirectRowWriter($events, new NullLogger(), self::searchIndex()))->write($write);
    }

    public function testAListenerFailingAfterTheSaveLeavesTheRowSavedAndIsLogged(): void
    {
        $object = $this->createMock(Concrete::class);
        $object->expects($this->once())->method('save')->willReturnSelf();
        $object->method('setUserModification')->willReturnSelf();
        $object->method('getId')->willReturn(42);
        $events = new EventDispatcher();
        $events->addListener(PostSaveEvent::class, static function (): void {
            throw new \UnexpectedValueException('search index is down');
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->logicalAnd(
            $this->stringContains('object 42'),
            $this->stringContains('search index is down')
        ));

        (new DirectRowWriter($events, $logger, self::searchIndex()))
            ->write(new RowWrite($object, [], false, AdHocRunFixtures::user()));
    }

    public function testADirectRunHasNothingToOpenOrToFindOutAtTheEnd(): void
    {
        $writer = new DirectRowWriter(new EventDispatcher(), new NullLogger(), self::searchIndex());

        $run = AdHocRunFixtures::run();

        $this->assertSame(
            $run,
            $writer->open($run, AdHocRunFixtures::user()),
            'it writes into nothing but the objects'
        );

        $this->assertSame([], $writer->close(AdHocRunFixtures::run()));
    }

    public function testAnObjectIsInTheSearchIndexOnceSavedAndTheWorkerKeepsItsWayAfterwards(): void
    {
        $searchIndex = self::searchIndex();
        $object = $this->createStub(Concrete::class);
        $object->method('setUserModification')->willReturnSelf();
        $indexedWhenSaved = null;
        $object->method('save')->willReturnCallback(static function () use (&$indexedWhenSaved, $searchIndex, $object) {
            $indexedWhenSaved = $searchIndex->isEnabled();

            return $object;
        });
        $writer = new DirectRowWriter(new EventDispatcher(), new NullLogger(), $searchIndex);

        $writer->write(new RowWrite($object, [], false, AdHocRunFixtures::user()));
        $this->assertTrue($indexedWhenSaved, 'the save updates the index itself, not through the queue');
        $this->assertFalse($searchIndex->isEnabled(), 'later messages of the worker queue their index updates again');

        $searchIndex->enable();
        $writer->write(new RowWrite($object, [], false, AdHocRunFixtures::user()));
        $this->assertTrue($searchIndex->isEnabled(), 'a caller that indexes at once still does');
    }

    public function testAFailedSaveLeavesTheIndexingAsItWas(): void
    {
        $searchIndex = self::searchIndex();
        $object = $this->createStub(Concrete::class);
        $object->method('setUserModification')->willReturnSelf();
        $object->method('save')->willThrowException(new \RuntimeException('no'));

        try {
            (new DirectRowWriter(new EventDispatcher(), new NullLogger(), $searchIndex))
                ->write(new RowWrite($object, [], false, AdHocRunFixtures::user()));
            $this->fail('the save failed');
        } catch (\RuntimeException) {
            $this->assertFalse($searchIndex->isEnabled());
        }
    }

    public static function searchIndex(): SynchronousProcessingServiceInterface
    {
        return new class() implements SynchronousProcessingServiceInterface {
            private bool $enabled = false;

            public function enable(): void
            {
                $this->enabled = true;
            }

            public function disable(): void
            {
                $this->enabled = false;
            }

            public function isEnabled(): bool
            {
                return $this->enabled;
            }
        };
    }
}

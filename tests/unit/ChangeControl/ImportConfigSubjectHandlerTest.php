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
use Pimcore\Bundle\ChangeControlBundle\Merge\MergeSaveMode;
use Pimcore\Bundle\ChangeControlBundle\Merge\StateShapeInterface;
use Pimcore\Bundle\ChangeControlBundle\Sdk\Exception\InvalidChangeException;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectHandlerInterface;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectRef;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigPolicy;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigSubjectHandler;
use Pimcore\Model\UserInterface;
use Symfony\Component\Uid\Uuid;

class ImportConfigSubjectHandlerTest extends Unit
{
    private const string NAME = 'car-feed';

    protected function _before(): void
    {
        // Change Control is an optional integration this repository cannot install
        if (!interface_exists(SubjectHandlerInterface::class)
            || !class_exists(InvalidChangeException::class)
            || !class_exists(ConfigDocument::class)) {
            static::markTestSkipped('Change Control bundle or Data Hub proposal lane not installed');
        }
    }

    public function testReadsAndGatesAreTheDataHubs(): void
    {
        $subject = $this->subject();
        $user = $this->createStub(UserInterface::class);
        $shape = $this->createStub(StateShapeInterface::class);
        $inner = $this->createMock(SubjectHandlerInterface::class);
        $inner->method('outOfDraftScope')->willReturn(['permissions']);
        $inner->method('shape')->with($subject)->willReturn($shape);
        $inner->method('readState')->with($subject)->willReturn(['general' => ['active' => false]]);
        $inner->expects(static::once())->method('authorize')->with($subject, $user, MergeSaveMode::Publish);
        $inner->expects(static::once())->method('authorizeRead')->with($subject, $user);

        $handler = new ImportConfigSubjectHandler($inner, $this->stored(null));
        $handler->authorize($subject, $user, MergeSaveMode::Publish);
        $handler->authorizeRead($subject, $user);

        static::assertSame(['permissions'], $handler->outOfDraftScope());
        static::assertSame($shape, $handler->shape($subject));
        static::assertSame(['general' => ['active' => false]], $handler->readState($subject));
    }

    /** a change of a stored configuration carries no create marker and lands as before */
    public function testAChangeOfAStoredConfigurationIsApplied(): void
    {
        $state = ['general' => ['active' => true]];
        $inner = $this->createMock(SubjectHandlerInterface::class);
        $inner->expects(static::once())->method('applyMerged')->willReturn(['permissions' => 'withheld']);

        $applied = (new ImportConfigSubjectHandler($inner, $this->stored(ImportConfigPolicy::CONFIG_TYPE)))
            ->applyMerged($this->subject(), $state, $this->createStub(UserInterface::class), MergeSaveMode::Publish);

        static::assertSame(['permissions' => 'withheld'], $applied);
    }

    public function testACreateOfANameSavedSinceWritesNothing(): void
    {
        $state = ['general' => ['active' => false], ConfigDocument::CREATE_MARKER => true];
        $inner = $this->createMock(SubjectHandlerInterface::class);
        $inner->expects(static::never())->method('applyMerged');

        $this->expectException(InvalidChangeException::class);
        $this->expectExceptionMessage(
            'The import configuration "car-feed" was saved after this proposal to create it was made'
        );
        (new ImportConfigSubjectHandler($inner, $this->stored(ImportConfigPolicy::CONFIG_TYPE)))
            ->applyMerged($this->subject(), $state, $this->createStub(UserInterface::class), MergeSaveMode::Publish);
    }

    private function stored(?string $type): StoredConfigurationsInterface
    {
        $configuration = null;
        if ($type !== null) {
            $configuration = $this->createStub(Configuration::class);
            $configuration->method('getType')->willReturn($type);
        }
        $stored = $this->createStub(StoredConfigurationsInterface::class);
        $stored->method('find')->willReturn($configuration);

        return $stored;
    }

    private function subject(): SubjectRef
    {
        return new SubjectRef(ImportConfigPolicy::SUBJECT_TYPE, Uuid::v4(), self::NAME);
    }
}

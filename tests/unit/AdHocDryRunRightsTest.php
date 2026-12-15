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
use Doctrine\Persistence\ConnectionRegistry;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\FieldWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\ValueError;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RowImporter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RowWriterInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatch;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatchOutcome;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\User;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * What the preview tells of an object: only what the user's rights let them see.
 */
class AdHocDryRunRightsTest extends Unit
{
    private const array NAMES = ['en' => 'Chair', 'fr' => 'Chaise secrète'];

    private ?KernelInterface $previousKernel = null;

    // a dry run collects garbage through the container
    protected function _before(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $helper = new LongRunningHelper($this->createStub(ConnectionRegistry::class));
        $helper->setLogger(new NullLogger());
        $container->method('get')->willReturn($helper);
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $this->previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
        \Pimcore::setKernel($kernel);
    }

    protected function _after(): void
    {
        (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
        $this->previousKernel = null;
    }

    public function testAValueInALanguageTheUserMayNotViewIsNotShown(): void
    {
        $writers = [AdHocRunFixtures::writer(language: 'en'), AdHocRunFixtures::writer(language: 'fr')];

        $row = $this->dryRun($this->object(view: ['en'], edit: ['en', 'fr']), $writers, AdHocRunFixtures::user(false));

        $this->assertSame(DryRunRow::UPDATE, $row->action);
        $this->assertSame([['old' => 'Chair', 'new' => 'Chair'], ['old' => null, 'new' => 'bad']], $row->values);
        $this->assertStringNotContainsString('Chaise', (string) json_encode($row->toArray()));
    }

    public function testAUserWithoutLanguageRestrictionsOrAnAdministratorSeesEveryLanguage(): void
    {
        $writers = [AdHocRunFixtures::writer(language: 'fr')];

        $unrestricted = $this->dryRun($this->object(), $writers, AdHocRunFixtures::user(false));
        $admin = $this->dryRun($this->object(view: ['en'], edit: ['en']), $writers, AdHocRunFixtures::user());

        $french = ['old' => self::NAMES['fr'], 'new' => self::NAMES['fr']];
        $this->assertSame([$french], $unrestricted->values);
        $this->assertSame([$french], $admin->values);
    }

    /**
     * @return array<string, array{\Closure(self): Concrete, list<FieldWriter>, bool, string}>
     */
    public static function rowsTheRunRefuses(): array
    {
        return [
            'a live object without publish' => [
                static fn (self $test): Concrete => $test->object(rights: ['publish' => false], published: true),
                [AdHocRunFixtures::writer()],
                false,
                'data-importer.ad-hoc-import.run.may-not-save {"{{folder}}":"/Products/Archive"}',
            ],
            'an unpublished object without save' => [
                static fn (self $test): Concrete => $test->object(rights: ['save' => false]),
                [AdHocRunFixtures::writer()],
                false,
                'data-importer.ad-hoc-import.run.may-not-save {"{{folder}}":"/Products/Archive"}',
            ],
            'a new object without create in its folder' => [
                static fn (self $test): Concrete => $test->newObject(false),
                [AdHocRunFixtures::writer()],
                true,
                'data-importer.ad-hoc-import.run.may-not-create {"{{folder}}":"/Products/New"}',
            ],
            'a language the user may not edit' => [
                static fn (self $test): Concrete => $test->object(edit: ['en']),
                [AdHocRunFixtures::writer(language: 'en'), AdHocRunFixtures::writer(language: 'de')],
                false,
                'data-importer.ad-hoc-import.run.may-not-edit-language'
                . ' {"{{language}}":"de","{{folder}}":"/Products/Archive"}',
            ],
        ];
    }

    /**
     * @dataProvider rowsTheRunRefuses
     *
     * @param \Closure(self): Concrete $object
     * @param list<FieldWriter> $writers
     */
    public function testARowTheRunWouldRefuseIsAnErrorRowWithTheRunsMessage(
        \Closure $object,
        array $writers,
        bool $isNew,
        string $message
    ): void {
        $user = AdHocRunFixtures::user(false);
        $outcome = $isNew ? RowMatchOutcome::New : RowMatchOutcome::Existing;

        $row = $this->dryRun($object($this), $writers, $user, $outcome);
        $run = (new RowImporter(
            $this->createStub(RowWriterInterface::class),
            new MappingApplicationScope(),
            AdHocRunFixtures::dryRunMessages(),
            AdHocRunFixtures::runMessages(),
            new EventDispatcher(),
            new NullLogger(),
            AdHocRunFixtures::rowRights()
        ))->import(
            AdHocRunFixtures::plan([new RowMatch($outcome, 'SKU-1', $object($this))], $writers, $user),
            $user,
            0,
            []
        );

        $this->assertNull($row->action, 'not counted as updated or created');
        $this->assertSame($message, $row->error);
        $this->assertSame($message, $run->message, 'the run refuses it alike');
    }

    public function testAnObjectFoundByAKeyInALanguageTheUserMayNotViewIsRefusedAsNotViewable(): void
    {
        $user = AdHocRunFixtures::user(false);
        $writers = [AdHocRunFixtures::writer(language: 'en')];
        $message = AdHocRunFixtures::dryRunMessages()->notViewable('SKU', 'SKU-1', $user);

        $row = $this->dryRun($this->object(view: ['en']), $writers, $user, matchLanguage: 'fr');
        $run = (new RowImporter(
            $this->createStub(RowWriterInterface::class),
            new MappingApplicationScope(),
            AdHocRunFixtures::dryRunMessages(),
            AdHocRunFixtures::runMessages(),
            new EventDispatcher(),
            new NullLogger(),
            AdHocRunFixtures::rowRights()
        ))->import(
            AdHocRunFixtures::plan(
                [new RowMatch(RowMatchOutcome::Existing, 'SKU-1', $this->object(view: ['en']))],
                $writers,
                $user,
                matchLanguage: 'fr'
            ),
            $user,
            0,
            []
        );

        $this->assertNull($row->action);
        $this->assertSame($message, $row->error);
        $this->assertSame($message, $run->message, 'the run refuses it alike');
        $this->assertSame(
            DryRunRow::UPDATE,
            $this->dryRun($this->object(view: ['en']), $writers, $user, matchLanguage: 'en')->action
        );
    }

    public function testALanguageTheUserMayNotEditIsNoRefusalWhenItsValueIsLeftOut(): void
    {
        $writers = [AdHocRunFixtures::writer(language: 'en'), AdHocRunFixtures::writer(ValueError::Invalid, 'de')];

        $row = $this->dryRun($this->object(edit: ['en']), $writers, AdHocRunFixtures::user(false));

        $this->assertSame(DryRunRow::UPDATE, $row->action);
        $this->assertNull($row->error);
        $this->assertSame([1], $row->leftOut);
    }

    /**
     * @param list<FieldWriter> $writers
     */
    private function dryRun(
        Concrete $object,
        array $writers,
        User $user,
        RowMatchOutcome $outcome = RowMatchOutcome::Existing,
        ?string $matchLanguage = null
    ): DryRunRow {
        $plan = AdHocRunFixtures::plan([new RowMatch($outcome, 'SKU-1', $object)], $writers, $user);
        $dryRun = $plan->dryRun;
        $rows = (new DryRunner(
            new MappingApplicationScope(),
            AdHocRunFixtures::dryRunMessages(),
            AdHocRunFixtures::rowRights()
        ))->run(
            new DryRunPlan(
                $dryRun->rows,
                $dryRun->firstRowNumber,
                $dryRun->matcher,
                $writers,
                array_keys($writers),
                $dryRun->matchField,
                $dryRun->targetFolder,
                $dryRun->newObjectFolder,
                $user,
                $matchLanguage
            )
        );

        return $rows[0];
    }

    /**
     * @param array<string, bool> $rights
     * @param list<string>|null $view the languages the user may view; null is all of them
     * @param list<string>|null $edit the languages the user may edit; null is all of them
     */
    private function object(
        array $rights = [],
        ?array $view = null,
        ?array $edit = null,
        bool $published = false
    ): Concrete {
        $object = new class(self::NAMES, 11) extends AdHocTestObject {
            public ?Folder $folder = null;

            /** @var array<string, bool> */
            public array $rights = [];

            /** @var array<string, list<string>|null> */
            public array $languages = [];

            public function get(string $fieldName, ?string $language = null): mixed
            {
                return $this->values[$language] ?? null;
            }

            public function isAllowed(string $type, ?User $user = null): bool
            {
                return $this->rights[$type] ?? true;
            }

            public function getParent(): ?Folder
            {
                return $this->folder;
            }

            // getPermissions() reaches the data object's dao through __call
            public function __call(string $method, array $arguments): mixed
            {
                $languages = $this->languages[$arguments[0] ?? ''] ?? null;

                return $method === 'getPermissions' && $languages !== null
                    ? [$arguments[0] => implode(',', $languages)]
                    : null;
            }
        };
        $object->rights = $rights;
        $object->languages = ['lView' => $view, 'lEdit' => $edit];
        $object->setPath('/Products/Archive/');
        $object->setPublished($published);

        return $object;
    }

    private function newObject(bool $mayCreate): Concrete
    {
        $folder = $this->createStub(Folder::class);
        $folder->method('getRealFullPath')->willReturn('/Products/New');
        $folder->method('isAllowed')->willReturnCallback(
            static fn (string $type): bool => $type === 'create' && $mayCreate
        );
        $object = $this->object();
        $object->setId(null);
        $object->folder = $folder;

        return $object;
    }
}

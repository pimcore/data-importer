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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\LoadByField;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\TransformationAllowList;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\TransformationChain;
use Pimcore\Bundle\DataImporterBundle\Mapping\Type\TransformationDataTypeService as Types;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportTransformationCell;
use Pimcore\Bundle\DataImporterBundle\Tests\UnitTester;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\User;
use Pimcore\Model\User\Workspace\DataObject as ObjectWorkspace;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * Loading an object by a field of it: a Car's manufacturer column holds "Porsche", the Manufacturer object's name.
 */
class AdHocLoadByFieldTest extends Unit
{
    private const string OTHER_CLASS = 'takes no objects of class';

    private const string NO_RELATION = 'only a relation to data objects';

    private const string NO_LANGUAGE = 'needs a valid language';

    private const string NO_FIELD = 'is no field to find an object by';

    private const string MAKER = 'DiLoadByFieldMaker';

    private const string CAR = 'DiLoadByFieldCar';

    protected UnitTester $tester;

    private ClassDefinition $maker;

    private ClassDefinition $car;

    private Concrete $porsche;

    private ?User $user = null;

    protected function _before(): void
    {
        $this->maker = $this->makerClass();
        $this->car = $this->carClass();

        $class = '\\Pimcore\\Model\\DataObject\\' . self::MAKER;
        $porsche = new $class();
        \assert($porsche instanceof Concrete);
        $porsche->setKey(uniqid('porsche-', true));
        $porsche->setParentId(1);
        $porsche->setPublished(true);
        $porsche->set('name', 'Porsche');
        $porsche->set('title', 'Porsche', 'en');
        $porsche->set('title', 'Porsche', 'de');
        $porsche->save();
        $this->porsche = $porsche;
    }

    protected function _after(): void
    {
        TestHelper::cleanUp();
        $this->user?->delete();
        $this->car->delete();
        $this->maker->delete();
    }

    public function testAnObjectIsLoadedByAFieldOfAClassTheRelationTakes(): void
    {
        $step = $this->step('name');
        LoadByField::assertSteps([$step], $this->target('maker'), $this->admin(), true);

        $this->assertSame([[$this->porsche->getRealFullPath()], []], $this->loaded($step, ['Porsche', 'Volvo']));
    }

    public function testAnObjectIsLoadedByItsKeyOrALocalizedFieldInALanguage(): void
    {
        $byKey = $this->step('key');
        $byTitle = $this->step('title', 'en');
        LoadByField::assertSteps([$byKey, $byTitle], $this->target('maker'), $this->admin(), true);

        $path = $this->porsche->getRealFullPath();
        $this->assertSame([[$path]], $this->loaded($byKey, [(string) $this->porsche->getKey()]));
        $this->assertSame([[$path]], $this->loaded($byTitle, ['Porsche']));
    }

    public function testAMatchInALanguageTheUserMayNotViewCountsAsNotFound(): void
    {
        $user = $this->userViewing('de');
        $path = $this->porsche->getRealFullPath();

        $this->assertSame([[]], $this->loaded($this->step('title', 'en'), ['Porsche'], $user));
        $this->assertSame([[$path]], $this->loaded($this->step('title', 'de'), ['Porsche'], $user));
    }

    public function testARelationOfAnyClassTakesAnyClassTheUserMaySee(): void
    {
        $step = $this->step('color', '', (string) $this->car->getId());

        LoadByField::assertSteps([$step], $this->target('anyObjects'), $this->admin(), true);
        $classes = LoadByField::classes($this->target('anyObjects'), $this->admin());
        $this->assertArrayHasKey((string) $this->maker->getId(), $classes);

        $user = $this->admin();
        $user->setAdmin(false);
        $user->setClasses([(string) $this->maker->getId()]);
        $this->assertRefused(self::OTHER_CLASS, [$step], 'anyObjects', $user);
    }

    public function testAClassTheRelationDoesNotTakeIsRefused(): void
    {
        $this->assertRefused(self::OTHER_CLASS, [$this->step('color', '', (string) $this->car->getId())]);
        $this->assertRefused(self::OTHER_CLASS, [$this->step('name', '', 'NO_SUCH_CLASS')]);
    }

    public function testAFieldThatTakesNoObjectsIsRefused(): void
    {
        $this->assertRefused(self::NO_RELATION, [$this->step('name')], 'color');
        $this->assertRefused(self::NO_RELATION, [$this->step('name')], 'image');
        $this->assertRefused(self::NO_RELATION, [$this->step('name')], null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fieldsNoObjectIsFoundBy(): iterable
    {
        yield 'an object brick container' => ['bricks'];
        yield 'a field of an object brick' => ['bricks.Engine.code'];
        yield 'a relation' => ['parentMaker'];
        yield 'a number' => ['founded'];
        yield 'no field of the class' => ['nope'];
        yield 'a query fragment' => ['name OR 1=1'];
    }

    /**
     * @dataProvider fieldsNoObjectIsFoundBy
     */
    public function testAFieldNoObjectIsFoundByIsRefused(string $field): void
    {
        $this->assertRefused(self::NO_FIELD, [$this->step($field)]);
    }

    public function testAStepWithoutItsFieldIsRefusedButPreviewedAsAFailingStep(): void
    {
        $this->assertRefused('choose the field to find the object by', [$this->step('')]);

        LoadByField::assertSteps([$this->step('')], $this->target('maker'), $this->admin(), false);
        $chain = $this->chain();
        $result = $chain->run(['Porsche'], [$this->step('')], [Types::DATA_OBJECT], $this->admin());
        $this->assertNotNull($result->getSteps()[0]['error']);
        $this->assertFalse($result->getFits());
    }

    public function testALocalizedFieldNeedsAValidLanguageAndAnotherFieldNone(): void
    {
        $this->assertRefused(self::NO_LANGUAGE, [$this->step('title')]);
        $this->assertRefused(self::NO_LANGUAGE, [$this->step('title', 'xx')]);
        $this->assertRefused(self::NO_LANGUAGE, [$this->step('name', 'en')]);
    }

    public function testAnObjectFoundByIdOrPathTakesNoClassFieldOrLanguage(): void
    {
        $step = TransformationAllowList::step([
            'type' => TransformationAllowList::LOAD_OBJECT,
            'settings' => ['loadStrategy' => 'id', 'attributeName' => 'name'],
        ], 1);

        $this->assertRefused('only finding an object by a field', [$step]);
    }

    public function testTheOptionsAreTheClassesWithTheirFields(): void
    {
        $classes = LoadByField::classes($this->target('maker'), $this->admin());
        $this->assertSame([(string) $this->maker->getId()], array_map(strval(...), array_keys($classes)));

        $fields = LoadByField::fields($classes[(string) $this->maker->getId()]);
        $this->assertSame(['key', 'name', 'notes', 'title'], array_keys($fields));
        $this->assertSame(['key' => 'title', 'title' => 'Title', 'localized' => true], $fields['title']);
        $this->assertFalse($fields['name']['localized']);
    }

    /**
     * @param list<array{type: string, settings: array<string, string>}> $steps
     */
    private function assertRefused(string $reason, array $steps, ?string $field = 'maker', ?User $user = null): void
    {
        $target = $field === null ? null : $this->target($field);
        try {
            LoadByField::assertSteps($steps, $target, $user ?? $this->admin(), true);
            $this->fail('The steps were not refused: ' . $reason);
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith('Transformation 1: ', $exception->getMessage());
            $this->assertStringContainsString($reason, $exception->getMessage());
        }
    }

    /**
     * @return array{type: string, settings: array<string, string>}
     */
    private function step(string $field, string $language = '', ?string $classId = null): array
    {
        return TransformationAllowList::step([
            'type' => TransformationAllowList::LOAD_OBJECT,
            'settings' => [
                'loadStrategy' => LoadByField::STRATEGY,
                LoadByField::CLASS_ID => $classId ?? (string) $this->maker->getId(),
                LoadByField::FIELD => $field,
                LoadByField::LANGUAGE => $language,
            ],
        ], 1);
    }

    private function target(string $field): ?Data
    {
        return LoadByField::target((string) $this->car->getId(), $field);
    }

    /**
     * @param array{type: string, settings: array<string, string>} $step
     * @param list<string> $values
     *
     * @return list<list<string>>
     */
    private function loaded(array $step, array $values, ?User $user = null): array
    {
        $result = $this->chain()->run($values, [$step], [Types::DATA_OBJECT], $user ?? $this->admin());

        $this->assertTrue($result->getFits());

        return array_map(
            static fn (AdHocImportTransformationCell $cell): array => $cell->getItems(),
            $result->getResults()
        );
    }

    private function chain(): TransformationChain
    {
        $chain = $this->tester->grabService(TransformationChain::class);
        $this->assertInstanceOf(TransformationChain::class, $chain);

        return $chain;
    }

    private function admin(): User
    {
        $admin = new User();
        $admin->setAdmin(true);

        return $admin;
    }

    /**
     * A saved user who may view every object, its localized fields in the given language only.
     */
    private function userViewing(string $language): User
    {
        $workspace = new ObjectWorkspace();
        $workspace->setCid(1);
        $workspace->setCpath('/');
        $workspace->setList(true);
        $workspace->setView(true);
        $workspace->setLView($language);

        $user = new User();
        $user->setParentId(0);
        $user->setName(uniqid('ad-hoc-load-by-field-', true));
        $user->setActive(true);
        $user->setAdmin(false);
        $user->setPermission('objects', true);
        $user->setWorkspacesObject([$workspace]);
        $user->save();
        $this->user = $user;

        return $user;
    }

    private function makerClass(): ClassDefinition
    {
        $name = new Data\Input();
        $name->setName('name');
        $notes = new Data\Textarea();
        $notes->setName('notes');
        $founded = new Data\Numeric();
        $founded->setName('founded');
        $parentMaker = new Data\ManyToOneRelation();
        $parentMaker->setName('parentMaker');
        $parentMaker->setObjectsAllowed(true);
        $bricks = new Data\Objectbricks();
        $bricks->setName('bricks');
        $title = new Data\Input();
        $title->setName('title');
        $title->setTitle('Title');
        $localized = new Data\Localizedfields();
        $localized->setName('localizedfields');
        $localized->addChild($title);

        return $this->savedClass(self::MAKER, [$name, $notes, $founded, $parentMaker, $bricks, $localized]);
    }

    private function carClass(): ClassDefinition
    {
        $maker = new Data\ManyToOneRelation();
        $maker->setName('maker');
        $maker->setObjectsAllowed(true);
        $maker->setClasses([['classes' => self::MAKER]]);
        $anyObjects = new Data\ManyToManyObjectRelation();
        $anyObjects->setName('anyObjects');
        $image = new Data\ManyToOneRelation();
        $image->setName('image');
        $image->setAssetsAllowed(true);
        $color = new Data\Input();
        $color->setName('color');

        return $this->savedClass(self::CAR, [$maker, $anyObjects, $image, $color]);
    }

    /**
     * @param list<Data> $fields
     */
    private function savedClass(string $name, array $fields): ClassDefinition
    {
        ClassDefinition::getByName($name)?->delete();

        $panel = new Panel();
        $panel->setName('pimcore_root');
        foreach ($fields as $field) {
            $panel->addChild($field);
        }

        $definition = new ClassDefinition();
        $definition->setName($name);
        $definition->setLayoutDefinitions($panel);
        $definition->save();

        return $definition;
    }
}

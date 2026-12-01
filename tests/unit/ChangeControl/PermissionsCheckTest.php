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

namespace Pimcore\Bundle\DataImporterBundle\Tests\Unit\ChangeControl;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\PermissionsCheck;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ImportConfigCheckFixture;

class PermissionsCheckTest extends Unit
{
    private const string USER = ImportConfigCheckFixture::USER;

    private const string ROLE = ImportConfigCheckFixture::ROLE;

    private const string TAKE_THE_NAME = 'take the name from list_config_principals.';

    private PermissionsCheck $check;

    protected function _before(): void
    {
        $this->check = new PermissionsCheck(ImportConfigCheckFixture::principals());
    }

    public function testNoAclIsNoProblem(): void
    {
        static::assertSame([], $this->check->problems(null, null));
        static::assertSame([], $this->check->problems([], null));
        static::assertSame([], $this->check->problems(['user' => [], 'role' => []], null));
    }

    /** the name list_config_principals offers for one list is not a principal of the other */
    public function testANameIsLookedUpInTheListThatCarriesIt(): void
    {
        static::assertSame(
            [
                'permissions.user[0].name "' . self::ROLE . '" is not a user here; ' . self::TAKE_THE_NAME,
                'permissions.role[0].name "' . self::USER . '" is not a role here; ' . self::TAKE_THE_NAME,
            ],
            $this->check->problems([
                'user' => [['name' => self::ROLE, 'read' => true]],
                'role' => [['name' => self::USER, 'read' => true]],
            ], null)
        );
    }

    /** Configuration::isAllowed reads the name of every entry, unchecked */
    public function testAnEntryWithoutANameIsAProblem(): void
    {
        static::assertSame(
            [
                'permissions.user[0].name is missing: every entry names a user.',
                'permissions.role[0].name is missing: every entry names a role.',
            ],
            $this->check->problems(['user' => [['read' => true]], 'role' => [['name' => '', 'read' => true]]], null)
        );
    }

    /** a user's flag is returned as it is, so "false" would grant */
    public function testAFlagThatIsNotABooleanIsAProblem(): void
    {
        static::assertSame(
            [
                'permissions.user[0].read must be true or false, not "false".',
                'permissions.user[0].update must be true or false, not "1".',
                'permissions.user[0].delete must be true or false, not a list or an object.',
            ],
            $this->check->problems(['user' => [[
                'name' => self::USER,
                'read' => 'false',
                'update' => 1,
                'delete' => ['yes'],
            ]]], null)
        );
    }

    public function testANullFlagIsAProblem(): void
    {
        static::assertSame(
            ['permissions.role[0].read must be true or false, not null.'],
            $this->check->problems(['role' => [['name' => self::ROLE, 'read' => null, 'update' => false]]], null)
        );
    }

    public function testAKeyThatIsNoPermissionIsAProblem(): void
    {
        static::assertSame(
            ['permissions.role[0].write is not a permission; use read, update, delete.'],
            $this->check->problems(['role' => [['name' => self::ROLE, 'write' => true]]], null)
        );
    }

    public function testAMisshapenSectionIsAProblem(): void
    {
        $notAnObject = ['permissions must be an object with a user and a role list.'];
        static::assertSame($notAnObject, $this->check->problems('everyone', null));
        static::assertSame($notAnObject, $this->check->problems([['name' => self::USER]], null));

        static::assertSame(
            [
                'permissions.users is not a permissions list; use user or role.',
                'permissions.user must be a list of entries.',
                'permissions.role[0] must be an entry: an object with a name and read, update and delete flags.',
                'permissions.role[1] must be an entry: an object with a name and read, update and delete flags.',
            ],
            $this->check->problems([
                'users' => [],
                'user' => ['name' => self::USER],
                'role' => [self::ROLE, [self::ROLE]],
            ], null)
        );
    }

    public function testOnlyEntriesThatDifferFromAStoredOneAreJudged(): void
    {
        $gone = ['id' => 12, 'read' => true, 'name' => 'left-the-company'];
        $stored = ['user' => [$gone]];
        $reordered = ['name' => 'left-the-company', 'read' => true, 'id' => 12];

        static::assertSame([], $this->check->problems(['user' => [$reordered]], $stored));
        static::assertSame(
            ['permissions.user[0].name "left-the-company" is not a user here; ' . self::TAKE_THE_NAME],
            $this->check->problems(['user' => [[...$gone, 'update' => true]]], $stored)
        );
    }
}

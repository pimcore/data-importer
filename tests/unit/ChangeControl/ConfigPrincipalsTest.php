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
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ConfigPrincipals;
use Pimcore\Model\User;
use Pimcore\Model\User\Role;

class ConfigPrincipalsTest extends Unit
{
    private const string USER = 'principals-check-user';

    private const string ROLE = 'principals-check-role';

    /** @var list<User|Role> */
    private array $created = [];

    protected function _after(): void
    {
        foreach ($this->created as $principal) {
            $principal->delete();
        }
        $this->created = [];
    }

    public function testAUserAndARoleAreFoundByNameInTheirOwnKind(): void
    {
        $this->created[] = User::create(['name' => self::USER, 'parentId' => 0]);
        $this->created[] = Role::create(['name' => self::ROLE, 'parentId' => 0]);
        $principals = new ConfigPrincipals();

        static::assertTrue($principals->hasUser(self::USER));
        static::assertTrue($principals->hasRole(self::ROLE));
        static::assertFalse($principals->hasUser(self::ROLE));
        static::assertFalse($principals->hasRole(self::USER));
        static::assertFalse($principals->hasUser('principals-check-nobody'));
    }

    /** the Data Hub matches an entry on its exact name, while the lookup ignores case and trailing spaces */
    public function testANameThatDiffersInCaseOrATrailingSpaceIsNotFound(): void
    {
        $this->created[] = User::create(['name' => self::USER, 'parentId' => 0]);
        $this->created[] = Role::create(['name' => self::ROLE, 'parentId' => 0]);
        $principals = new ConfigPrincipals();

        static::assertFalse($principals->hasUser(strtoupper(self::USER)));
        static::assertFalse($principals->hasUser(self::USER . ' '));
        static::assertFalse($principals->hasRole(strtoupper(self::ROLE)));
        static::assertFalse($principals->hasRole(self::ROLE . ' '));
    }
}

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

namespace Pimcore\Bundle\DataImporterBundle\ChangeControl;

use Pimcore\Model\User;
use Pimcore\Model\User\Role;

/**
 * @internal
 */
final readonly class ConfigPrincipals implements ConfigPrincipalsInterface
{
    public function hasUser(string $name): bool
    {
        return User::getByName($name) instanceof User;
    }

    public function hasRole(string $name): bool
    {
        return Role::getByName($name) instanceof Role;
    }
}

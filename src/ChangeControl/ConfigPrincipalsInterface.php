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

/**
 * Whether a name a configuration's permissions entry carries belongs to anybody here.
 *
 * @internal
 */
interface ConfigPrincipalsInterface
{
    public function hasUser(string $name): bool;

    public function hasRole(string $name): bool;
}

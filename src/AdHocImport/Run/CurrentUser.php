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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Run;

use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\User;

/**
 * A worker lives through many rows, and what the user may do can change meanwhile: the user and their roles are read
 * again for each row.
 *
 * @internal
 */
final readonly class CurrentUser
{
    public function __construct(private UserResolverInterface $userResolver)
    {
    }

    public function get(int $userId): ?User
    {
        $this->forget($userId);
        $user = $this->userResolver->getById($userId);
        foreach ($user?->getRoles() ?? [] as $roleId) {
            $this->forget((int) $roleId);
        }

        return $user;
    }

    private function forget(int $id): void
    {
        // not set to null: getById would take that for a user that does not exist
        $key = 'user_' . $id;
        if (RuntimeCache::isRegistered($key)) {
            RuntimeCache::getInstance()->offsetUnset($key);
        }
    }
}

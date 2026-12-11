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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Check;

use Pimcore\Model\User;
use Pimcore\Security\User\User as SecurityUser;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Work done in a worker as the user who asked for it: what reads the current user reads this one, and nothing falls
 * back to having no user.
 *
 * @internal
 */
final readonly class ActingUser
{
    private const string FIREWALL = 'pimcore_studio';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(User $user, callable $work): mixed
    {
        $previous = $this->tokenStorage->getToken();
        $securityUser = new SecurityUser($user);
        $this->tokenStorage->setToken(
            new UsernamePasswordToken($securityUser, self::FIREWALL, $securityUser->getRoles())
        );

        try {
            return $work();
        } finally {
            $this->tokenStorage->setToken($previous);
        }
    }
}

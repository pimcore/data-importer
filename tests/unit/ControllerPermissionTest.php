<?php

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Commercial License (PCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 *  @license    http://www.pimcore.org/license     GPLv3 and PCL
 */

namespace Pimcore\Bundle\DataImporterBundle\Tests;

use Codeception\Test\Unit;
use PHPUnit\Framework\Attributes\DataProvider;
use Pimcore\Bundle\CoreBundle\EventListener\EventedControllerListener;
use Pimcore\Bundle\DataImporterBundle\Controller\ConfigDataObjectController;
use Pimcore\Bundle\DataImporterBundle\Controller\ConnectionController;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as UserProxy;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Sends every routed action of the admin controllers through the same `kernel.controller` listener the framework
 * uses, once per kind of user, and checks whether the request is let through or rejected.
 */
class ControllerPermissionTest extends Unit
{
    private const PERMISSION = 'plugin_datahub_config';

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function routedActions(): array
    {
        $cases = [];
        foreach ([ConfigDataObjectController::class, ConnectionController::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class === $class && str_ends_with($method->name, 'Action')) {
                    $cases[$class . '::' . $method->name] = [$class, $method->name];
                }
            }
        }

        return $cases;
    }

    public function testActionsAreDiscovered(): void
    {
        // guards the data provider: it must not silently turn into an empty list
        $this->assertGreaterThanOrEqual(19, count(static::routedActions()));
    }

    /**
     * @dataProvider routedActions
     */
    #[DataProvider('routedActions')]
    public function testUserWithoutPermissionIsDenied(string $class, string $action): void
    {
        $user = $this->createUser(['assets', 'plugin_datahub_adapter_dataImporterDataObject']);

        $this->expectException(AccessDeniedHttpException::class);
        $this->dispatch($class, $action, $user);
    }

    /**
     * @dataProvider routedActions
     */
    #[DataProvider('routedActions')]
    public function testRequestWithoutUserIsDenied(string $class, string $action): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->dispatch($class, $action, null);
    }

    /**
     * @dataProvider routedActions
     */
    #[DataProvider('routedActions')]
    public function testUserWithPermissionIsAllowed(string $class, string $action): void
    {
        $this->dispatch($class, $action, $this->createUser([self::PERMISSION]));

        $this->addToAssertionCount(1); // reaching this line means that nothing was thrown
    }

    /**
     * @dataProvider routedActions
     */
    #[DataProvider('routedActions')]
    public function testAdminIsAllowed(string $class, string $action): void
    {
        $this->dispatch($class, $action, $this->createUser([], true));

        $this->addToAssertionCount(1);
    }

    /**
     * @param string[] $permissions
     */
    private function createUser(array $permissions, bool $admin = false): User
    {
        $user = new User();
        $user->setName('importer-test-user');
        $user->setAdmin($admin);
        $user->setPermissions($permissions);

        return $user;
    }

    private function dispatch(string $class, string $action, ?User $user): void
    {
        $tokenStorage = new TokenStorage();
        if ($user !== null) {
            $proxy = new UserProxy($user);
            $tokenStorage->setToken(new UsernamePasswordToken($proxy, 'pimcore_admin', $proxy->getRoles()));
        }

        // the controllers' constructor arguments do not take part in the permission check
        $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $controller->setTokenResolver(new TokenStorageUserResolver($tokenStorage));

        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            [$controller, $action],
            new Request(),
            HttpKernelInterface::MAIN_REQUEST
        );

        (new EventedControllerListener())->onKernelController($event);
    }
}

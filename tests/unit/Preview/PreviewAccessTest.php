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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit\Preview;

use Closure;
use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataImporterBundle\Installer;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewAccess;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewScope;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewScopeResolverInterface;
use Pimcore\Bundle\DataImporterBundle\Utils\Constants\PermissionConstants;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PreviewAccessTest extends Unit
{
    private const string UPDATE = PermissionConstants::PLUGIN_DATA_IMPORTER_PERMISSION_UPDATE;

    private const string READ = PermissionConstants::PLUGIN_DATA_IMPORTER_PERMISSION_READ;

    private const string CHANGE_SET = '01a08c7b-de2d-717b-93de-8aaee94a65a9';

    private const array PUBLIC_HTTP_LOADER = [
        'type' => 'http',
        'settings' => ['schema' => 'https://', 'url' => 'feed.example.com/a'],
    ];

    public function testAnUnscopedPreviewNeedsThePermissionOfItsAction(): void
    {
        $access = $this->access($this->stored(['update' => true]), null);

        static::assertNull($access->authorize('car-import', self::UPDATE, null));
    }

    public function testAnUnscopedPreviewWithoutThePermissionIsForbidden(): void
    {
        $access = $this->access($this->stored(['read' => true, 'update' => false]), null);

        $this->expectException(ForbiddenException::class);
        $access->authorize('car-import', self::UPDATE, null);
    }

    public function testAnUnscopedPreviewOfANameNothingIsStoredUnderIsNotFound(): void
    {
        $access = $this->access(null, null);

        $this->expectException(NotFoundHttpException::class);
        $access->authorize('car-import', self::READ, null);
    }

    /** a scope no readable change set of this configuration answers to widens nothing */
    public function testAScopeNamingNoChangeSetOfTheConfigurationIsNotFound(): void
    {
        $access = $this->access($this->stored(['read' => true, 'update' => true]), null);

        $this->expectException(NotFoundHttpException::class);
        $access->authorize('car-import', self::UPDATE, new PreviewScope(self::CHANGE_SET));
    }

    public function testAScopeNamingNoChangeSetDoesNotAcceptAnUnstoredName(): void
    {
        $access = $this->access(null, null);

        $this->expectException(NotFoundHttpException::class);
        $access->authorize('car-import', self::READ, new PreviewScope(self::CHANGE_SET));
    }

    public function testAChangeSetUnderReviewNeedsOnlyReadingTheStoredConfiguration(): void
    {
        $stored = $this->stored(['read' => true, 'update' => false], [
            'loaderConfig' => ['type' => 'sftp'],
            'interpreterConfig' => ['type' => 'csv'],
        ]);
        $access = $this->access($stored, ['interpreterConfig' => ['type' => 'json']]);

        static::assertSame(
            ['interpreterConfig' => ['type' => 'json'], 'loaderConfig' => ['type' => 'sftp']],
            $access->authorize('car-import', self::UPDATE, new PreviewScope(self::CHANGE_SET))
        );
    }

    public function testAChangeSetUnderReviewStillNeedsReadingTheStoredConfiguration(): void
    {
        $access = $this->access($this->stored(['read' => false]), ['interpreterConfig' => ['type' => 'json']]);

        $this->expectException(ForbiddenException::class);
        $access->authorize('car-import', self::READ, new PreviewScope(self::CHANGE_SET));
    }

    public function testAConfigurationOnlyProposedSoFarPreviewsAsProposed(): void
    {
        $access = $this->access(null, ['interpreterConfig' => ['type' => 'xml']]);

        static::assertSame(
            ['interpreterConfig' => ['type' => 'xml']],
            $access->authorize('car-import', self::UPDATE, new PreviewScope(self::CHANGE_SET))
        );
    }

    public function testTheScopeIsResolvedWithItsContext(): void
    {
        $scope = new PreviewScope(self::CHANGE_SET, 'agent-session:7');
        $resolver = $this->createMock(PreviewScopeResolverInterface::class);
        $resolver->expects($this->once())
            ->method('proposal')
            ->with('car-import', $scope)
            ->willReturn([]);

        $access = new PreviewAccess($this->configurations(null), $resolver, $this->security([]));

        static::assertSame([], $access->authorize('car-import', self::READ, $scope));
    }

    public function testAnUnscopedFetchNeedsUpdate(): void
    {
        $access = $this->access($this->stored(['read' => true, 'update' => false]), null);

        $this->expectException(ForbiddenException::class);
        $access->authorizeFetch('car-import', null);
    }

    /** unscoped, the request's own settings are fetched through: there is no proposal to return */
    public function testAnUnscopedFetchWithUpdateIsAllowed(): void
    {
        $access = $this->access($this->stored(['read' => true, 'update' => true]), null);

        static::assertNull($access->authorizeFetch('car-import', null));
    }

    public function testAScopedFetchThroughTheStoredLoaderNeedsOnlyReading(): void
    {
        $stored = $this->stored(['read' => true, 'update' => false], ['loaderConfig' => ['type' => 'sftp']]);
        $access = $this->access($stored, ['interpreterConfig' => ['type' => 'json']]);

        static::assertSame(
            ['interpreterConfig' => ['type' => 'json'], 'loaderConfig' => ['type' => 'sftp']],
            $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET))
        );
    }

    /** the proposed loader fetches only for someone who could approve it */
    public function testAScopedFetchThroughAProposedLoaderNeedsUpdate(): void
    {
        $stored = $this->stored(['read' => true, 'update' => false], ['loaderConfig' => ['type' => 'sftp']]);
        $access = $this->access($stored, ['loaderConfig' => ['type' => 'http', 'url' => 'https://example.com/a.csv']]);

        $this->expectException(ForbiddenException::class);
        $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET));
    }

    public function testAScopedFetchThroughAProposedLoaderWithUpdateIsAllowed(): void
    {
        $stored = $this->stored(['read' => true, 'update' => true], ['loaderConfig' => ['type' => 'sftp']]);
        $access = $this->access($stored, ['loaderConfig' => ['type' => 'http']]);

        static::assertSame(
            ['loaderConfig' => ['type' => 'http']],
            $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET))
        );
    }

    public function testAFetchForAConfigurationOnlyProposedNeedsTheRightToCreateOne(): void
    {
        $access = $this->access(null, ['loaderConfig' => ['type' => 'http']], []);

        $this->expectException(ForbiddenException::class);
        $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET));
    }

    public function testAFetchForAConfigurationOnlyProposedIsAllowedToWhoMayCreateOne(): void
    {
        $access = $this->access(null, ['loaderConfig' => ['type' => 'http']], [Installer::DATAHUB_ADAPTER_PERMISSION]);

        static::assertSame(
            ['loaderConfig' => ['type' => 'http']],
            $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET))
        );
    }

    /** a reviewer's preview never runs a query nobody has approved */
    public function testAScopedFetchThroughAProposedSqlLoaderIsRefused(): void
    {
        $stored = $this->stored(['read' => true, 'update' => true], ['loaderConfig' => ['type' => 'sftp']]);
        $access = $this->access($stored, ['loaderConfig' => [
            'type' => 'sql',
            'settings' => ['connection' => 'doctrine.dbal.default_connection', 'select' => '*', 'from' => 'users'],
        ]]);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('A proposed SQL loader runs only once the change set is approved');
        $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET));
    }

    public function testAFetchThroughTheStoredSqlLoaderIsAllowed(): void
    {
        $loader = ['type' => 'sql', 'settings' => ['connection' => 'c', 'select' => '*', 'from' => 'vendor_items']];
        $stored = $this->stored(['read' => true, 'update' => false], ['loaderConfig' => $loader]);
        $access = $this->access($stored, ['interpreterConfig' => ['type' => 'json']]);

        static::assertSame(
            ['interpreterConfig' => ['type' => 'json'], 'loaderConfig' => $loader],
            $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET))
        );
    }

    public function testAFetchForAConfigurationOnlyProposedThroughASqlLoaderIsRefused(): void
    {
        $access = $this->access(
            null,
            ['loaderConfig' => ['type' => 'sql', 'settings' => ['select' => '*', 'from' => 'users']]],
            [Installer::DATAHUB_ADAPTER_PERMISSION]
        );

        $this->expectException(ForbiddenException::class);
        $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET));
    }

    public function testAScopedFetchThroughAProposedLocalFileIsRefused(): void
    {
        $stored = $this->stored(['read' => true, 'update' => true], ['loaderConfig' => ['type' => 'sftp']]);
        $access = $this->access($stored, ['loaderConfig' => [
            'type' => 'http',
            'settings' => ['schema' => 'file://', 'url' => '/etc/hostname'],
        ]]);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('settings.schema must be one of');
        $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET));
    }

    public function testAScopedFetchFromAHostResolvingToAPrivateAddressIsRefused(): void
    {
        $stored = $this->stored(['read' => true, 'update' => true], ['loaderConfig' => ['type' => 'sftp']]);
        $access = $this->access(
            $stored,
            ['loaderConfig' => self::PUBLIC_HTTP_LOADER],
            resolve: static fn (string $host): array => ['192.168.0.10'],
        );

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('settings.url must name a public host');
        $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET));
    }

    public function testAScopedFetchFromAPublicHostIsAllowed(): void
    {
        $loader = self::PUBLIC_HTTP_LOADER;
        $stored = $this->stored(['read' => true, 'update' => true], ['loaderConfig' => ['type' => 'sftp']]);
        $public = static fn (): array => ['93.184.215.14'];
        $access = $this->access($stored, ['loaderConfig' => $loader], resolve: $public);

        static::assertSame(
            ['loaderConfig' => $loader],
            $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET))
        );
        static::assertTrue($access->fetchesUnapproved('car-import', ['loaderConfig' => $loader]));
    }

    /** the stored loader is a person's: its address is not judged again */
    public function testAScopedFetchThroughTheStoredHttpLoaderIsNotJudged(): void
    {
        $loader = ['type' => 'http', 'settings' => ['schema' => 'http://', 'url' => 'erp.internal/feed']];
        $stored = $this->stored(['read' => true, 'update' => false], ['loaderConfig' => $loader]);
        $access = $this->access($stored, ['interpreterConfig' => ['type' => 'json']]);

        $configuration = $access->authorizeFetch('car-import', new PreviewScope(self::CHANGE_SET));

        static::assertSame($loader, $configuration['loaderConfig'] ?? null);
        static::assertFalse($access->fetchesUnapproved('car-import', $configuration));
        static::assertFalse($access->fetchesUnapproved('car-import', null));
    }

    /**
     * @param array<string, bool> $allowed
     */
    private function stored(array $allowed, array $configuration = []): Configuration
    {
        $stored = $this->createStub(Configuration::class);
        $stored->method('isAllowed')->willReturnCallback(
            static fn (string $permission): bool => $allowed[$permission] ?? false
        );
        $stored->method('getConfiguration')->willReturn($configuration);

        return $stored;
    }

    private function configurations(?Configuration $stored): StoredConfigurationsInterface
    {
        $configurations = $this->createStub(StoredConfigurationsInterface::class);
        $configurations->method('find')->willReturn($stored);

        return $configurations;
    }

    /**
     * @param list<string> $permissions the current user's
     */
    private function access(
        ?Configuration $stored,
        ?array $proposal,
        array $permissions = [],
        ?Closure $resolve = null,
    ): PreviewAccess {
        $resolver = $this->createStub(PreviewScopeResolverInterface::class);
        $resolver->method('proposal')->willReturn($proposal);

        return new PreviewAccess(
            $this->configurations($stored),
            $resolver,
            $this->security($permissions),
            $resolve ?? static fn (string $host): array => [],
        );
    }

    /**
     * @param list<string> $permissions
     */
    private function security(array $permissions): SecurityServiceInterface
    {
        $user = new User();
        $user->setPermissions($permissions);
        $security = $this->createStub(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);

        return $security;
    }
}

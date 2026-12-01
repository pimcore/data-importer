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

namespace Pimcore\Bundle\DataImporterBundle\Tests\Fixture;

use DateTimeImmutable;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ConfigPrincipalsInterface;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigCheck;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\LoaderSettingsCheck;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\PermissionsCheck;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\AssetLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\HttpLoader;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Objectbrick;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * An ImportConfigCheck built from the importer's own components, with an in-memory target class,
 * so the checks run without a container or stored class definitions.
 */
final class ImportConfigCheckFixture
{
    public const string CLASS_ID = 'CAR';

    public const string CLASS_NAME = 'DiConfigCheckCar';

    public const string BRICK_NAME = 'DiConfigCheckEngine';

    public const string USER = 'data-steward';

    public const string ROLE = 'catalog-editors';

    /** a fixed now, so a scheduled date in a test stays in the future */
    public const string NOW = '2026-06-01 12:00:00';

    /**
     * @param array<string, callable> $loaders loader type => factory, besides asset and http
     */
    public static function check(array $loaders = [], ?ClockInterface $clock = null): ImportConfigCheck
    {
        self::registerClass();

        return new ImportConfigCheck(
            new LoaderSettingsCheck(
                new ServiceLocator($loaders + [
                    'asset' => static fn (): AssetLoader => new AssetLoader(),
                    'http' => static fn (): HttpLoader => new HttpLoader(new Filesystem()),
                ]),
                ['default' => 'doctrine.dbal.default_connection'],
            ),
            ImporterBlueprints::interpreters(),
            ResolverBlueprints::resolvers(),
            ImporterBlueprints::mappings(),
            ImporterBlueprints::cleanupStrategies(),
            new PermissionsCheck(self::principals()),
            $clock ?? self::clockAt(self::NOW),
        );
    }

    /** MockClock reads a string as UTC, the scheduler reads scheduledAt in the default time zone */
    public static function clockAt(string $now): MockClock
    {
        return new MockClock(new DateTimeImmutable($now));
    }

    /**
     * The one user and the one role this installation has.
     */
    public static function principals(): ConfigPrincipalsInterface
    {
        return new class() implements ConfigPrincipalsInterface {
            public function hasUser(string $name): bool
            {
                return $name === ImportConfigCheckFixture::USER;
            }

            public function hasRole(string $name): bool
            {
                return $name === ImportConfigCheckFixture::ROLE;
            }
        };
    }

    /**
     * Drops the class and the brick check() registered.
     */
    public static function forget(): void
    {
        foreach (['class_' . self::CLASS_ID, 'objectbrick_' . self::BRICK_NAME] as $key) {
            if (RuntimeCache::isRegistered($key)) {
                RuntimeCache::getInstance()->offsetUnset($key);
            }
        }
    }

    /**
     * A class with an own field, a localized one, an object brick and a classification store.
     */
    private static function registerClass(): void
    {
        // an object brick field keeps only the bricks it can find
        $brick = new Objectbrick\Definition();
        $brick->setKey(self::BRICK_NAME);
        $brick->setFieldDefinitions(['power' => self::input('power')]);
        RuntimeCache::set('objectbrick_' . self::BRICK_NAME, $brick);

        $localized = new Data\Localizedfields();
        $localized->setName('localizedfields');
        $localized->setChildren([self::input('description')]);

        $bricks = new Data\Objectbricks();
        $bricks->setName('bricks');
        $bricks->setAllowedTypes([self::BRICK_NAME]);

        $store = new Data\Classificationstore();
        $store->setName('attributes');

        $class = new ClassDefinition();
        $class->setId(self::CLASS_ID);
        $class->setName(self::CLASS_NAME);
        $class->setFieldDefinitions([
            'vin' => self::input('vin'),
            'name' => self::input('name'),
            'localizedfields' => $localized,
            'bricks' => $bricks,
            'attributes' => $store,
        ]);
        RuntimeCache::set('class_' . self::CLASS_ID, $class);
    }

    private static function input(string $name): Data\Input
    {
        $input = new Data\Input();
        $input->setName($name);

        return $input;
    }
}

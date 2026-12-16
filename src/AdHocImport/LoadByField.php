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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToOneRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Pimcore\Model\DataObject\ClassDefinition\Listing as ClassListing;
use Pimcore\Model\DataObject\Objectbrick\Definition as ObjectbrickDefinition;
use Pimcore\Model\User;
use Pimcore\Tool;

/**
 * Loading a data object by a field of it: the classes a relation field takes, their fields an object can be found by,
 * and the check of a step against them. The field's name reaches the loader's query, so only these are taken.
 *
 * @phpstan-type LoadField array{key: string, title: string, localized: bool}
 *
 * @internal
 */
final class LoadByField
{
    public const string STRATEGY = 'attribute';

    public const string CLASS_ID = 'attributeDataObjectClassId';

    public const string FIELD = 'attributeName';

    public const string LANGUAGE = 'attributeLanguage';

    // the object's key: no field of the class, the loader queries its column
    private const string KEY = 'key';

    // the loader compares these as text; a number column would read any other text as 0 and match it
    private const array FIELD_TYPES = ['input', 'textarea', 'select'];

    /**
     * The definition of a field an ad hoc import writes into: of the class, of its localized fields or of an object
     * brick (`container.brick.field`).
     */
    public static function target(string $classId, string $key): ?Data
    {
        $class = ClassDefinition::getById($classId);
        $parts = explode('.', $key);
        if (count($parts) === 3) {
            [$container, $brickType, $field] = $parts;
            $bricks = $class?->getFieldDefinition($container);

            return $bricks instanceof Objectbricks && in_array($brickType, $bricks->getAllowedTypes(), true)
                ? ObjectbrickDefinition::getByKey($brickType)?->getFieldDefinition($field)
                : null;
        }

        $localized = $class?->getFieldDefinition('localizedfields');

        return $class?->getFieldDefinition($key)
            ?? ($localized instanceof Localizedfields ? $localized->getFieldDefinition($key) : null);
    }

    /**
     * The classes, by ID, whose objects the field takes and the user may see; none for a field that takes no object.
     *
     * @return array<string, ClassDefinition>
     */
    public static function classes(?Data $target, User $user): array
    {
        if (!self::takesObjects($target)) {
            return [];
        }
        // no class named: the relation takes objects of any class
        $allowed = array_column($target->getClasses(), 'classes');

        $classes = [];
        foreach ((new ClassListing())->load() as $class) {
            $id = (string) $class->getId();
            if (($allowed === [] || in_array($class->getName(), $allowed, true))
                && $user->isAllowed($id, ElementTypes::CLASS_TYPE)
            ) {
                $classes[$id] = $class;
            }
        }

        return $classes;
    }

    /**
     * The fields of the class an object can be found by, by key: its key, and its text fields directly on it or among
     * its localized fields. No field of a brick, a field collection or a relation.
     *
     * @return array<string, LoadField>
     */
    public static function fields(ClassDefinition $class): array
    {
        $fields = [self::KEY => ['key' => self::KEY, 'title' => 'Key', 'localized' => false]];
        $localized = $class->getFieldDefinition('localizedfields');
        $definitions = [
            [$class->getFieldDefinitions(), false],
            [$localized instanceof Localizedfields ? $localized->getFieldDefinitions() : [], true],
        ];
        foreach ($definitions as [$fieldDefinitions, $isLocalized]) {
            foreach ($fieldDefinitions as $definition) {
                $name = (string) $definition->getName();
                if (in_array($definition->getFieldType(), self::FIELD_TYPES, true)) {
                    $fields[$name] = [
                        'key' => $name,
                        'title' => $definition->getTitle() !== '' ? $definition->getTitle() : $name,
                        'localized' => $isLocalized,
                    ];
                }
            }
        }

        return $fields;
    }

    /**
     * Checks the load steps of a column going into the field: by a field, only a class the field takes, a field of
     * that class and, for a localized field, a valid language.
     *
     * @param list<array{type: string, settings: array<string, string>}> $steps checked against the allow list
     * @param Data|null $target the field the column goes into; null for one with no definition, as a store key
     * @param bool $complete false lets a preview run a step whose field is not chosen yet, which fails there
     *
     * @throws InvalidArgumentException
     */
    public static function assertSteps(array $steps, ?Data $target, User $user, bool $complete): void
    {
        foreach ($steps as $index => $step) {
            if ($step['type'] === TransformationAllowList::LOAD_OBJECT) {
                self::assertStep($step['settings'], $target, $user, $complete, $index + 1);
            }
        }
    }

    /**
     * @param array<string, string> $settings
     *
     * @throws InvalidArgumentException
     */
    private static function assertStep(
        array $settings,
        ?Data $target,
        User $user,
        bool $complete,
        int $position
    ): void {
        $classId = $settings[self::CLASS_ID] ?? '';
        $name = $settings[self::FIELD] ?? '';
        $language = $settings[self::LANGUAGE] ?? '';
        if (($settings['loadStrategy'] ?? null) !== self::STRATEGY) {
            if ($classId !== '' || $name !== '' || $language !== '') {
                throw self::refused($position, 'only finding an object by a field takes a class, field and language');
            }

            return;
        }
        if (!self::takesObjects($target)) {
            throw self::refused($position, 'only a relation to data objects takes an object found by a field');
        }
        $class = self::classes($target, $user)[$classId]
            ?? throw self::refused($position, sprintf('the field takes no objects of class "%s"', $classId));
        if ($name === '') {
            if ($complete || $language !== '') {
                throw self::refused($position, 'choose the field to find the object by');
            }

            return;
        }
        $field = self::fields($class)[$name]
            ?? throw self::refused($position, sprintf('"%s" is no field to find an object by', $name));
        if ($field['localized'] !== ($language !== '')
            || ($language !== '' && !in_array($language, Tool::getValidLanguages(), true))
        ) {
            throw self::refused($position, sprintf('field "%s" needs a valid language, and only it', $name));
        }
    }

    /**
     * @phpstan-assert-if-true ManyToOneRelation|ManyToManyRelation|ManyToManyObjectRelation $target
     */
    private static function takesObjects(?Data $target): bool
    {
        // the advanced relations take objects with metadata, which a load does not give
        if ($target instanceof AdvancedManyToManyRelation || $target instanceof AdvancedManyToManyObjectRelation) {
            return false;
        }

        return ($target instanceof ManyToOneRelation || $target instanceof ManyToManyRelation)
            ? $target->getObjectsAllowed()
            : $target instanceof ManyToManyObjectRelation;
    }

    private static function refused(int $position, string $reason): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('Transformation %d: %s.', $position, $reason));
    }
}

<?php declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\Resolver\Factory\FactoryInterface;
use Pimcore\Bundle\DataImporterBundle\Resolver\Load\LoadStrategyInterface;
use Pimcore\Bundle\DataImporterBundle\Resolver\Location\FindParentStrategy;
use Pimcore\Bundle\DataImporterBundle\Resolver\Location\NoChangeStrategy;
use Pimcore\Bundle\DataImporterBundle\Resolver\Publish\AlwaysPublishStrategy;
use Pimcore\Bundle\DataImporterBundle\Resolver\Resolver;
use Pimcore\Bundle\DataImporterBundle\Tool\DataObjectLoader;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\Service;

/**
 * The switch "As Variant" is stored as `true` by Pimcore Studio and as "on" by older
 * configurations. Both have to turn an imported element into a variant of the parent that was
 * found (pimcore/platform-version#1040).
 */
class FindParentStrategyAsVariantTest extends Unit
{
    private const int PARENT_ID = 1040001;

    protected $tester;

    protected function _before(): void
    {
        $parent = $this->createObject(self::PARENT_ID, AbstractObject::OBJECT_TYPE_OBJECT);
        RuntimeCache::set(Service::getElementCacheTag('object', self::PARENT_ID), $parent);
    }

    protected function _after(): void
    {
        RuntimeCache::set(Service::getElementCacheTag('object', self::PARENT_ID), null);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function provideSettings(): array
    {
        return [
            'switched on in Studio' => [['asVariant' => true], AbstractObject::OBJECT_TYPE_VARIANT],
            'switched on in an older configuration' => [['asVariant' => 'on'], AbstractObject::OBJECT_TYPE_VARIANT],
            'switched off in Studio' => [['asVariant' => false], AbstractObject::OBJECT_TYPE_OBJECT],
            'empty' => [['asVariant' => null], AbstractObject::OBJECT_TYPE_OBJECT],
            'unknown text' => [['asVariant' => 'off'], AbstractObject::OBJECT_TYPE_OBJECT],
            'never set' => [[], AbstractObject::OBJECT_TYPE_OBJECT],
        ];
    }

    /**
     * @dataProvider provideSettings
     */
    public function testANewElementGetsTheConfiguredType(array $settings, string $expectedType): void
    {
        $resolver = $this->createResolver(null);
        $resolver->setCreateLocationStrategy($this->createStrategy($settings));

        $element = $resolver->loadOrCreateAndPrepareElement([self::PARENT_ID]);

        $this->assertInstanceOf(Concrete::class, $element);
        $this->assertSame($expectedType, $element->getType());
        $this->assertSame(self::PARENT_ID, $element->getParentId());
    }

    /**
     * @dataProvider provideSettings
     */
    public function testAnExistingObjectGetsTheConfiguredType(array $settings, string $expectedType): void
    {
        $existing = $this->createObject(1040002, AbstractObject::OBJECT_TYPE_OBJECT);
        $existing->setParentId(self::PARENT_ID);

        $this->assertSame($expectedType, $this->updateLocation($existing, $settings)->getType());
    }

    /**
     * @dataProvider provideSettings
     */
    public function testAnExistingVariantGetsTheConfiguredType(array $settings, string $expectedType): void
    {
        $existing = $this->createObject(1040003, AbstractObject::OBJECT_TYPE_VARIANT);
        $existing->setParentId(self::PARENT_ID);

        $this->assertSame($expectedType, $this->updateLocation($existing, $settings)->getType());
    }

    private function updateLocation(Concrete $existing, array $settings): Concrete
    {
        $resolver = $this->createResolver($existing);
        $resolver->setLocationUpdateStrategy($this->createStrategy($settings));

        $element = $resolver->loadOrCreateAndPrepareElement([self::PARENT_ID]);

        $this->assertSame($existing, $element);

        return $existing;
    }

    private function createStrategy(array $settings): FindParentStrategy
    {
        $strategy = new FindParentStrategy(new DataObjectLoader());
        $strategy->setSettings(['dataSourceIndex' => 0, 'findStrategy' => 'id', ...$settings]);

        return $strategy;
    }

    private function createResolver(?Concrete $existing): Resolver
    {
        $loadingStrategy = $this->createStub(LoadStrategyInterface::class);
        $loadingStrategy->method('loadElement')->willReturn($existing);
        $factory = $this->createStub(FactoryInterface::class);
        $factory->method('createNewElement')->willReturn(
            $this->createObject(null, AbstractObject::OBJECT_TYPE_OBJECT)
        );

        $resolver = new Resolver();
        $resolver->setLoadingStrategy($loadingStrategy);
        $resolver->setElementFactory($factory);
        $resolver->setCreateLocationStrategy(new NoChangeStrategy());
        $resolver->setLocationUpdateStrategy(new NoChangeStrategy());
        $resolver->setPublishingStrategy(new AlwaysPublishStrategy());

        return $resolver;
    }

    private function createObject(?int $id, string $type): Concrete
    {
        $class = new ClassDefinition();
        $class->setName('AsVariantProduct');
        $class->setAllowInherit(true);
        $class->setAllowVariants(true);

        $object = new class() extends Concrete {
            public function hasChildren(
                array $objectTypes = [self::OBJECT_TYPE_OBJECT, self::OBJECT_TYPE_VARIANT, self::OBJECT_TYPE_FOLDER],
                ?bool $includingUnpublished = null
            ): bool {
                return false;
            }
        };
        $object->setClass($class);
        $object->setType($type);
        if ($id !== null) {
            $object->setId($id);
        }

        return $object;
    }
}

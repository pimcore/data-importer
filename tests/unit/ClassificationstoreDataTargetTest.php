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
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\Classificationstore;
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\ClassificationstoreBatch;
use Pimcore\Model\DataObject\Classificationstore as ClassificationstoreModel;
use Pimcore\Model\DataObject\Concrete;

/**
 * The Studio UI only offers a language for localized classification store fields, so mappings to a non-localized
 * field are saved without `language`. Such a mapping must not throw, for the single key and the batch target.
 */
class ClassificationstoreDataTargetTest extends Unit
{
    protected $tester;

    private const REQUIRED = ['fieldName' => 'attributes', 'keyId' => '5-29'];

    protected function _before(): void
    {
        // From 2026.x on the targets take services and are covered by tests of their own
        if (method_exists(Classificationstore::class, '__construct')) {
            $this->markTestSkipped('Covers the data targets without constructor arguments only.');
        }
    }

    private function readProperty(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    public function testSettingsWithoutLanguageKeepItUnset(): void
    {
        $target = new Classificationstore();

        $target->setSettings(self::REQUIRED);

        $this->assertNull($this->readProperty($target, 'language'));
        $this->assertSame(5, $this->readProperty($target, 'groupId'));
        $this->assertSame(29, $this->readProperty($target, 'keyId'));
    }

    public function testKeepsLanguage(): void
    {
        $target = new Classificationstore();

        $target->setSettings(self::REQUIRED + ['language' => 'en']);

        $this->assertSame('en', $this->readProperty($target, 'language'));
    }

    public function testBatchSettingsWithoutLanguageKeepItUnset(): void
    {
        $target = new ClassificationstoreBatch();

        $target->setSettings(['fieldName' => 'attributes']);

        $this->assertNull($this->readProperty($target, 'language'));
    }

    public function testBatchKeepsLanguage(): void
    {
        $target = new ClassificationstoreBatch();

        $target->setSettings(['fieldName' => 'attributes', 'language' => 'en']);

        $this->assertSame('en', $this->readProperty($target, 'language'));
    }

    public function testWritesValueWithoutLanguage(): void
    {
        $target = new Classificationstore();
        $target->setSettings(self::REQUIRED);

        $target->assignData($this->elementExpectingDefaultLanguageWrite(), 'red');
    }

    public function testBatchWritesValueWithoutLanguage(): void
    {
        $target = new ClassificationstoreBatch();
        $target->setSettings(['fieldName' => 'attributes']);

        $target->assignData($this->elementExpectingDefaultLanguageWrite(), ['5-29' => 'red']);
    }

    /**
     * The store writes a value without language (null) into its default language.
     */
    private function elementExpectingDefaultLanguageWrite(): Concrete
    {
        $store = $this->createMock(ClassificationstoreModel::class);
        $store->method('getActiveGroups')->willReturn([]);
        $store->expects($this->once())->method('setLocalizedKeyValue')->with(5, 29, 'red', null);

        $element = new class() extends Concrete {
            public ClassificationstoreModel $store;

            public function getAttributes(): ClassificationstoreModel
            {
                return $this->store;
            }
        };
        $element->store = $store;

        return $element;
    }
}

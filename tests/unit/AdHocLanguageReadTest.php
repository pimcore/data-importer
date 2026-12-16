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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit;

use Codeception\Test\Unit;
use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\ConfigurationItemWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\ImportField;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\UserReferenceVisibility;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\ValueError;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\LanguageVisibilityInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\PreparedMapping;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceQuery;
use Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\DataTargetInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfiguration;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\LoadDataObject;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple\ObjectField;
use Pimcore\Bundle\DataImporterBundle\Processing\ImportProcessingService;
use Pimcore\Bundle\DataImporterBundle\Tool\DataObjectLoader;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\DataObject\Objectbrick\Data\AbstractData;
use Pimcore\Model\DataObject\Objectbrick\Definition;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore;

/**
 * A configuration's mapping reads a localized field only in the languages its user may view: the row is refused
 * instead of reading or matching by a value the user may not see.
 */
class AdHocLanguageReadTest extends Unit
{
    private bool $fallbackValues;

    // Pimcore's bootstrap turns fallback values on, a request's context may turn them off
    protected function _before(): void
    {
        $this->fallbackValues = Localizedfield::doGetFallbackValues();
    }

    protected function _after(): void
    {
        Localizedfield::setGetFallbackValues($this->fallbackValues);
    }

    public function testALanguageTheUserMayViewIsRead(): void
    {
        $references = new UserReferenceVisibility(AdHocRunFixtures::user(false));

        $this->assertTrue($references->mayRead($this->product(['de']), 'name', 'de'));
    }

    public function testALanguageTheUserMayNotViewIsNotRead(): void
    {
        $references = new UserReferenceVisibility(AdHocRunFixtures::user(false));

        $this->assertFalse($references->mayRead($this->product(['de']), 'name', 'en'));
    }

    public function testAnAdministratorOrAUserWithoutLanguageRestrictionsReadsEveryLanguage(): void
    {
        $this->assertTrue((new UserReferenceVisibility(AdHocRunFixtures::user()))->mayRead(
            $this->product(['de']),
            'name',
            'en'
        ));
        $this->assertTrue((new UserReferenceVisibility(AdHocRunFixtures::user(false)))->mayRead(
            $this->product(null),
            'name',
            'en'
        ));
    }

    public function testAFieldThatIsNotLocalizedOrNoDataObjectNeedsNoLanguageRight(): void
    {
        $references = new UserReferenceVisibility(AdHocRunFixtures::user(false));

        $this->assertTrue($references->mayRead($this->product([]), 'price', 'en'));
        $this->assertTrue($references->mayRead($this->product([]), 'unknown', 'en'));
        $this->assertTrue($references->mayRead($this->createStub(ElementInterface::class), 'name', 'en'));
    }

    public function testWithoutALanguageTheFieldIsCheckedInTheLanguagePimcoreReadsItIn(): void
    {
        if (!Pimcore::hasContainer()) {
            $this->markTestSkipped('Pimcore resolves the current language through the container');
        }
        $references = new UserReferenceVisibility(AdHocRunFixtures::user(false));
        $language = $this->product(null)->getLocalizedfields()?->getLanguage();
        $this->assertNotNull($language);

        $this->assertTrue($references->mayRead($this->product([$language]), 'name', null));
        $this->assertFalse($references->mayRead($this->product([$language . '_XX']), 'name', null));
    }

    public function testALocalizedFieldOfAnObjectBrickIsCheckedAsWell(): void
    {
        $references = new UserReferenceVisibility(AdHocRunFixtures::user(false));

        $field = 'bricks.Specs.name';

        $this->assertFalse($references->mayRead($this->withBrick(['de'], ['en' => 'Hidden']), $field, 'en'));
        $this->assertTrue($references->mayRead($this->withBrick(['en'], ['en' => 'Shown']), $field, 'en'));
        $this->assertTrue(
            $references->mayRead($this->withBrick(['de'], []), 'bricks.Specs.weight', 'en'),
            'a brick field that is not localized'
        );
        $this->assertTrue(
            $references->mayRead($this->withBrick(['de'], null), 'bricks.Specs.name', 'en'),
            'the object holds no such brick'
        );
    }

    public function testAnEmptyValueIsReadFromItsFallbackLanguageWhichMustBeViewableToo(): void
    {
        Localizedfield::setGetFallbackValues(true);
        $references = new UserReferenceVisibility(
            AdHocRunFixtures::user(false),
            static fn (string $language): array => ['de_AT' => ['de'], 'de' => ['en']][$language] ?? []
        );

        $this->assertFalse(
            $references->mayRead($this->product(['de_AT'], ['de' => 'Hidden']), 'name', 'de_AT'),
            'the value comes from de'
        );
        $this->assertTrue(
            $references->mayRead($this->product(['de_AT'], ['de_AT' => 'Own', 'de' => 'Hidden']), 'name', 'de_AT'),
            'de_AT has a value of its own'
        );
        $this->assertTrue($references->mayRead($this->product(['de_AT', 'de'], ['de' => 'Shown']), 'name', 'de_AT'));
        $this->assertFalse(
            $references->mayRead($this->product(['de_AT', 'de'], ['en' => 'Hidden']), 'name', 'de_AT'),
            'de falls back to en in turn'
        );
        $this->assertFalse(
            $references->mayRead($this->product(['de_AT', 'de']), 'name', 'de_AT'),
            'Pimcore looks into en as well, even though no language has a value'
        );
    }

    public function testWithoutFallbackValuesOnlyTheLanguageItselfIsRead(): void
    {
        Localizedfield::setGetFallbackValues(false);
        $references = new UserReferenceVisibility(
            AdHocRunFixtures::user(false),
            static fn (string $language): array => ['de_AT' => ['de']][$language] ?? []
        );

        $this->assertTrue($references->mayRead($this->product(['de_AT'], ['de' => 'Hidden']), 'name', 'de_AT'));
    }

    public function testObjectFieldRefusesALanguageTheLookupDoesNotLetReadWithAWarning(): void
    {
        $operator = new ObjectField($this->createMock(ApplicationLogger::class));
        $operator->setSettings(['attribute' => 'name', 'forwardParameter' => 'en']);
        $scope = new MappingApplicationScope();
        $operator->setMappingApplicationScope($scope);
        $product = $this->product([], ['en' => 'Secret']);

        [$value, $warnings] = $scope->run(
            $this->languages([]),
            static fn (): array => [
                $operator->process($product),
                $scope->takeWarnings(),
            ]
        );

        $this->assertNull($value);
        $this->assertSame([LanguageVisibilityInterface::REFUSED], $warnings);

        [$value, $warnings] = $scope->run(
            $this->languages(['en']),
            static fn (): array => [
                $operator->process($product),
                $scope->takeWarnings(),
            ]
        );

        $this->assertSame('Secret', $value);
        $this->assertSame([], $warnings);
    }

    public function testObjectFieldAsksForTheLanguagePimcoreReadsInWithoutAForwardedOne(): void
    {
        $operator = new ObjectField($this->createMock(ApplicationLogger::class));
        $operator->setSettings(['attribute' => 'name']);
        $scope = new MappingApplicationScope();
        $operator->setMappingApplicationScope($scope);
        $asked = new \ArrayObject();

        $scope->run($this->languages([], $asked), fn (): mixed => $operator->process($this->product([])));

        $this->assertSame([['name', null]], $asked->getArrayCopy());
    }

    public function testAnObjectMatchedByAnAttributeInALanguageTheLookupDoesNotLetReadIsNotFound(): void
    {
        $product = $this->product([]);
        $asked = new \ArrayObject();

        [$found, $warnings] = $this->loadByAttribute($product, $this->languages([], $asked), 'en');
        $this->assertSame([], $found);
        $this->assertCount(1, $warnings, 'a miss, which refuses the row');
        $this->assertSame(
            'Could not load data object from `SKU-1`',
            $warnings[0],
            'the warning of a value that matches nothing: it must not tell whether the value matched'
        );
        $this->assertSame([['sku', 'en']], $asked->getArrayCopy());

        $this->assertSame([[$product], []], $this->loadByAttribute($product, $this->languages(['en']), 'en'));
        $this->assertSame([[$product], []], $this->loadByAttribute($product, $this->languages(['en']), ''));
    }

    public function testTheWriterSaysTheLanguageIsNotViewableWhenTheMappingWasRefusedOne(): void
    {
        $source = $this->product(['de'], ['en' => 'Secret', 'de' => 'Offen']);
        $row = ['holder' => $source];

        $this->assertSame(ValueError::LanguageNotViewable, $this->writer('en')->write($this->product(null), 0, $row));
        $this->assertSame(
            ValueError::LanguageNotViewable,
            $this->writer('de')->forUser(AdHocRunFixtures::user(false))->write($this->product(null), 0, [
                'holder' => $this->product(['fr'], ['de' => 'Offen']),
            ]),
            'the row is checked for the user of the run'
        );
        $this->assertNull($this->writer('de')->write($this->product(null), 0, $row));
        $this->assertNull($this->writer('en')->forUser(AdHocRunFixtures::user())->write($this->product(null), 0, $row));
    }

    private function writer(string $language): ConfigurationItemWriter
    {
        $scope = new MappingApplicationScope();
        $operator = (new \ReflectionClass(ObjectField::class))->newInstanceWithoutConstructor();
        $operator->setSettings(['attribute' => 'name', 'forwardParameter' => $language]);
        $operator->setMappingApplicationScope($scope);
        $target = new class() implements DataTargetInterface {
            public function setSettings(array $settings): void
            {
                // writes nowhere: only the warnings count here
            }

            public function assignData(ElementInterface $element, $data): void
            {
                // writes nowhere: only the warnings count here
            }
        };
        $item = new MappingConfiguration();
        $item->setLabel('Name');
        $item->setDataSourceIndex('holder');
        $item->setTransformationPipeline([$operator]);
        $item->setDataTarget($target);
        $mapping = new PreparedMapping(
            [$item],
            (new \ReflectionClass(ImportProcessingService::class))->newInstanceWithoutConstructor(),
            $scope
        );

        return new ConfigurationItemWriter(
            new ImportField('name', null, 'Name'),
            $mapping,
            ['holder'],
            new UserReferenceVisibility(AdHocRunFixtures::user(false))
        );
    }

    /**
     * @return array{0: mixed, 1: list<string>} what the operator loads, the warnings it leaves
     */
    private function loadByAttribute(
        Concrete $found,
        LanguageVisibilityInterface $lookup,
        string $language
    ): array {
        $operator = new LoadDataObject($this->createMock(ApplicationLogger::class));
        $operator->setDataObjectLoader(new DataObjectLoader());
        $operator->setSettings([
            'loadStrategy' => 'attribute',
            'attributeDataObjectClassId' => 'product',
            'attributeName' => 'sku',
            'attributeLanguage' => $language,
        ]);
        $scope = new MappingApplicationScope();
        $operator->setMappingApplicationScope($scope);
        $lookup->found = $found;

        // the lookup finds the element, which skips the operator's own query and its database
        return $scope->run(
            $lookup,
            static fn (): array => [
                $operator->process(['SKU-1']),
                $scope->takeWarnings(),
            ]
        );
    }

    /**
     * A lookup that finds the element it is given and lets the mapping read only the given languages; null for no
     * language counts as `en`.
     *
     * @param list<string> $languages
     */
    private function languages(array $languages, ?\ArrayObject $asked = null): LanguageVisibilityInterface
    {
        return new class($languages, $asked ?? new \ArrayObject()) implements LanguageVisibilityInterface {
            public ?ElementInterface $found = null;

            /**
             * @param list<string> $languages
             */
            public function __construct(private readonly array $languages, private readonly \ArrayObject $asked)
            {
            }

            public function find(ReferenceQuery $query): ?ElementInterface
            {
                return $this->found;
            }

            public function mayRead(ElementInterface $element, string $field, ?string $language): bool
            {
                $this->asked[] = [$field, $language];

                return in_array($language ?? 'en', $this->languages, true);
            }
        };
    }

    /**
     * A product with a brick `Specs` in its field `bricks`; the brick has a localized `name` and a plain `weight`.
     *
     * @param list<string> $viewable
     * @param array<string, string>|null $names null: the product holds no such brick
     */
    private function withBrick(array $viewable, ?array $names): Concrete
    {
        $product = $this->product($viewable);
        $brick = null;
        if ($names !== null) {
            $brick = new class($product) extends AbstractData {
                public ?Localizedfield $values = null;

                public function getDefinition(): Definition
                {
                    $localized = new Data\Localizedfields();
                    $localized->setName('localizedfields');
                    $name = new Data\Input();
                    $name->setName('name');
                    $localized->addChild($name);
                    $definition = new Definition();
                    $definition->setKey('Specs');
                    $definition->addFieldDefinition('localizedfields', $localized);
                    $definition->addFieldDefinition('weight', new Data\Numeric());

                    return $definition;
                }

                public function getLocalizedfields(): ?Localizedfield
                {
                    return $this->values;
                }
            };
            $items = [];
            foreach ($names as $language => $name) {
                $items[$language] = ['name' => $name];
            }
            // the brick's values resolve `name` through the product's class, as no brick definition is stored
            $brick->values = new Localizedfield($items);
            $brick->values->setObject($product);
        }
        $product->bricks = new class($brick) {
            public function __construct(private readonly ?AbstractData $specs)
            {
            }

            public function getSpecs(): ?AbstractData
            {
                return $this->specs;
            }
        };

        return $product;
    }

    /**
     * A product with a localized `name` and a plain `price`.
     *
     * @param list<string>|null $viewable the languages the user may view; null is all of them
     * @param array<string, string> $names
     */
    private function product(?array $viewable, array $names = []): Concrete
    {
        $product = new class() extends Concrete {
            /** @var list<string>|null */
            public ?array $viewable = null;

            public ?Localizedfield $values = null;

            public ?object $bricks = null;

            public function getBricks(): ?object
            {
                return $this->bricks;
            }

            public function getClass(): ClassDefinition
            {
                $localized = new Data\Localizedfields();
                $localized->setName('localizedfields');
                $name = new Data\Input();
                $name->setName('name');
                $localized->addChild($name);
                $definition = new ClassDefinition();
                $definition->setName('Product');
                $definition->addFieldDefinition('localizedfields', $localized);
                $definition->addFieldDefinition('price', new Data\Numeric());

                return $definition;
            }

            public function getLocalizedfields(): ?Localizedfield
            {
                return $this->values;
            }

            public function getName(?string $language = null): ?string
            {
                return $this->values?->getLocalizedValue('name', $language);
            }

            // getPermissions() reaches the data object's dao through __call
            public function __call(string $method, array $arguments): mixed
            {
                return $method === 'getPermissions' && $this->viewable !== null
                    ? ['lView' => implode(',', $this->viewable)]
                    : null;
            }
        };
        $product->viewable = $viewable;
        $items = [];
        foreach ($names as $language => $name) {
            $items[$language] = ['name' => $name];
        }
        $product->values = new Localizedfield($items);
        $product->values->setObject($product);

        return $product;
    }
}

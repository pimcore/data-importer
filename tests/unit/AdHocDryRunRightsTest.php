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
use Doctrine\Persistence\ConnectionRegistry;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunner;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\FieldWriter;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatch;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatchOutcome;
use Pimcore\Helper\LongRunningHelper;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\User;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * What the preview tells of an object: only what the user's rights let them see.
 */
class AdHocDryRunRightsTest extends Unit
{
    private const array NAMES = ['en' => 'Chair', 'fr' => 'Chaise secrète'];

    private ?KernelInterface $previousKernel = null;

    // a dry run collects garbage through the container
    protected function _before(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $helper = new LongRunningHelper($this->createStub(ConnectionRegistry::class));
        $helper->setLogger(new NullLogger());
        $container->method('get')->willReturn($helper);
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $this->previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
        \Pimcore::setKernel($kernel);
    }

    protected function _after(): void
    {
        (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
        $this->previousKernel = null;
    }

    public function testAValueInALanguageTheUserMayNotViewIsNotShown(): void
    {
        $writers = [AdHocRunFixtures::writer(language: 'en'), AdHocRunFixtures::writer(language: 'fr')];

        $row = $this->dryRun($this->object(view: ['en'], edit: ['en', 'fr']), $writers, AdHocRunFixtures::user(false));

        $this->assertSame(DryRunRow::UPDATE, $row->action);
        $this->assertSame([['old' => 'Chair', 'new' => 'Chair'], ['old' => null, 'new' => 'bad']], $row->values);
        $this->assertStringNotContainsString('Chaise', (string) json_encode($row->toArray()));
    }

    public function testAUserWithoutLanguageRestrictionsOrAnAdministratorSeesEveryLanguage(): void
    {
        $writers = [AdHocRunFixtures::writer(language: 'fr')];

        $unrestricted = $this->dryRun($this->object(), $writers, AdHocRunFixtures::user(false));
        $admin = $this->dryRun($this->object(view: ['en'], edit: ['en']), $writers, AdHocRunFixtures::user());

        $this->assertSame([['old' => 'Chaise secrète', 'new' => 'Chaise secrète']], $unrestricted->values);
        $this->assertSame([['old' => 'Chaise secrète', 'new' => 'Chaise secrète']], $admin->values);
    }

    /**
     * @param list<FieldWriter> $writers
     */
    private function dryRun(Concrete $object, array $writers, User $user): DryRunRow
    {
        $plan = AdHocRunFixtures::plan([new RowMatch(RowMatchOutcome::Existing, 'SKU-1', $object)], $writers, $user);
        $dryRun = $plan->dryRun;
        $rows = (new DryRunner(new MappingApplicationScope(), AdHocRunFixtures::dryRunMessages()))->run(
            new DryRunPlan(
                $dryRun->rows,
                $dryRun->firstRowNumber,
                $dryRun->matcher,
                $writers,
                array_keys($writers),
                $dryRun->matchField,
                $dryRun->targetFolder,
                $dryRun->newObjectFolder,
                $user
            )
        );

        return $rows[0];
    }

    /**
     * @param array<string, bool> $rights
     * @param list<string>|null $view the languages the user may view; null is all of them
     * @param list<string>|null $edit the languages the user may edit; null is all of them
     */
    private function object(array $rights = [], ?array $view = null, ?array $edit = null): Concrete
    {
        $object = new class(self::NAMES, 11) extends AdHocTestObject {
            /** @var array<string, bool> */
            public array $rights = [];

            /** @var array<string, list<string>|null> */
            public array $languages = [];

            public function get(string $fieldName, ?string $language = null): mixed
            {
                return $this->values[$language] ?? null;
            }

            public function isAllowed(string $type, ?User $user = null): bool
            {
                return $this->rights[$type] ?? true;
            }

            // getPermissions() reaches the data object's dao through __call
            public function __call(string $method, array $arguments): mixed
            {
                $languages = $this->languages[$arguments[0] ?? ''] ?? null;

                return $method === 'getPermissions' && $languages !== null
                    ? [$arguments[0] => implode(',', $languages)]
                    : null;
            }
        };
        $object->rights = $rights;
        $object->languages = ['lView' => $view, 'lEdit' => $edit];
        $object->setPath('/Products/Archive/');

        return $object;
    }
}

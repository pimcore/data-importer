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

namespace Pimcore\Bundle\DataImporterBundle\Tests\Unit\ChangeControl;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigCheck;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\AssetLoader;
use Pimcore\Bundle\DataImporterBundle\DataSource\Loader\SqlLoader;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ImportConfigCheckFixture;
use Symfony\Component\Filesystem\Filesystem;

class ImportConfigCheckTest extends Unit
{
    private const string FIRST_TARGET = 'mappingConfig.0.dataTarget';

    private const string FIRST_FIELD = 'mappingConfig.0.dataTarget.settings.fieldName';

    private const string CREATE_LOCATION = 'resolverConfig.createLocationStrategy';

    private const string LOADING = 'resolverConfig.loadingStrategy';

    private const string EXECUTION = 'executionConfig';

    private const string CRON = 'executionConfig.cronDefinition';

    private const string JOB = 'job';

    private const string LOADER = 'loaderConfig';

    private const string INTERPRETER = 'interpreterConfig';

    private const string MAPPING = 'mappingConfig';

    private const string CLASS_ID_PATH = 'resolverConfig.dataObjectClassId';

    private const string NOT_A_FIELD = 'mappingConfig[%d].dataTarget.settings.fieldName "%s" is not a field of class '
        . ImportConfigCheckFixture::CLASS_NAME . '.';

    private const string MISSING_FIELD = 'doesNotExist';

    private const string CLEANUP = 'processingConfig.cleanup';

    private const string NOT_A_STRING = 'non-string';

    private const string NIGHTLY = '0 3 * * *';

    private const string NEW_YEARS_EVE = '31-12-2026 23:30';

    private const string PERMISSIONS = 'permissions';

    private const string EXECUTION_TYPE = 'processingConfig.executionType';

    private const string NOT_AN_EXECUTION_TYPE
        = 'processingConfig.executionType "%s" is not an execution type: use "sequential" or "parallel".';

    private const string TARGET_FIELD = 'dataTarget.settings.fieldName';

    private const array CONFIGURATION = [
        'general' => ['name' => 'dealer-feed', 'active' => true],
        // neither the file nor the folder below exist yet: an import may only find them later
        'loaderConfig' => ['type' => 'asset', 'settings' => ['assetPath' => '/feeds/not-uploaded-yet.json']],
        'interpreterConfig' => ['type' => 'json', 'settings' => ['path' => '']],
        'resolverConfig' => [
            'dataObjectClassId' => ImportConfigCheckFixture::CLASS_ID,
            'loadingStrategy' => ['type' => 'notLoad'],
            'createLocationStrategy' => ['type' => 'staticPath', 'settings' => ['path' => '/import/not/created/yet']],
            'locationUpdateStrategy' => ['type' => 'noChange'],
            'publishingStrategy' => ['type' => 'noChangeUnpublishNew'],
        ],
        'processingConfig' => [
            'executionType' => 'sequential',
            'idDataIndex' => '',
            'cleanup' => ['doCleanup' => false],
        ],
        'mappingConfig' => [[
            'label' => 'VIN',
            'dataSourceIndex' => ['vin'],
            'transformationPipeline' => [['type' => 'trim', 'settings' => ['mode' => 'both']]],
            'dataTarget' => ['type' => 'direct', 'settings' => ['fieldName' => 'vin']],
        ]],
        'executionConfig' => ['scheduleType' => 'cron', 'cronDefinition' => ''],
    ];

    private ImportConfigCheck $check;

    protected function _before(): void
    {
        $this->check = ImportConfigCheckFixture::check(['asset' => static fn (): AssetLoader => new AssetLoader()]);
    }

    protected function _after(): void
    {
        ImportConfigCheckFixture::forget();
    }

    public function testACompleteConfigurationIsNoProblem(): void
    {
        static::assertSame([], $this->check->problems(self::CONFIGURATION, null));
    }

    /** an empty mapping, an empty label, extra stored keys and switching on are the review's to judge */
    public function testWhatTheReviewDecidesIsNoProblem(): void
    {
        $state = self::with(self::CONFIGURATION, 'mappingConfig.0.label', '');
        $state = self::with($state, 'general.vendorFlag', 'kept');
        $state = self::with($state, 'resolverConfig.vendorOption', ['kept' => true]);
        static::assertSame([], $this->check->problems($state, null));

        static::assertSame([], $this->check->problems(self::with(self::CONFIGURATION, self::MAPPING, []), null));
    }

    public function testAnSqlLoaderWithoutWhereAndGroupByIsNoProblem(): void
    {
        $check = ImportConfigCheckFixture::check([
            'sql' => static fn (): SqlLoader => new SqlLoader(new Filesystem()),
        ]);
        $state = self::with(self::CONFIGURATION, self::LOADER, [
            'type' => 'sql',
            'settings' => ['connection' => 'doctrine.dbal.default_connection', 'select' => '*', 'from' => 'cars'],
        ]);

        static::assertSame([], $check->problems($state, null));
    }

    public function testAnSqlLoaderWhoseConnectionIsNoDatabaseConnectionIsAProblem(): void
    {
        $check = ImportConfigCheckFixture::check([
            'sql' => static fn (): SqlLoader => new SqlLoader(new Filesystem()),
        ]);
        $state = self::with(self::CONFIGURATION, self::LOADER, [
            'type' => 'sql',
            'settings' => ['connection' => 'no_such_service', 'select' => '*', 'from' => 'cars'],
        ]);

        static::assertSame(
            ['loaderConfig: settings.connection "no_such_service" is not a database connection here; '
                . 'use one of: "doctrine.dbal.default_connection".'],
            $check->problems($state, null)
        );
    }

    public function testAnXmlInterpreterWithoutASchemaIsNoProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::INTERPRETER, [
            'type' => 'xml',
            'settings' => ['xpath' => '/cars/car'],
        ]);

        static::assertSame([], $this->check->problems($state, null));
    }

    public function testAnXmlInterpreterWithoutItsXPathIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::INTERPRETER, ['type' => 'xml', 'settings' => []]);

        static::assertSame(['interpreterConfig: Empty XPath.'], $this->check->problems($state, null));
    }

    public function testAnInterpreterTheInstallationLacksIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::INTERPRETER, ['type' => 'vendor.format']);

        static::assertSame(
            ['interpreterConfig: Unknown loader type `vendor.format`'],
            $this->check->problems($state, null)
        );
    }

    public function testAStaticPathWithoutItsPathIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::CREATE_LOCATION, ['type' => 'staticPath', 'settings' => []]);

        static::assertSame(['resolverConfig: Empty path.'], $this->check->problems($state, null));
    }

    public function testAnAttributeStrategyWithoutItsAttributeIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::LOADING, [
            'type' => 'attribute',
            'settings' => ['dataSourceIndex' => 'vin'],
        ]);

        static::assertSame(['resolverConfig: Empty attribute name.'], $this->check->problems($state, null));
    }

    public function testALoadingStrategyWithoutItsDataSourceIndexIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::LOADING, ['type' => 'id', 'settings' => []]);

        static::assertSame(['resolverConfig: Empty data source index.'], $this->check->problems($state, null));
    }

    public function testAClassTheInstallationLacksIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::CLASS_ID_PATH, 'DI_NO_SUCH_CLASS');

        static::assertSame(
            ['resolverConfig.dataObjectClassId "DI_NO_SUCH_CLASS" is not a data object class here.'],
            $this->check->problems($state, null)
        );
    }

    public function testADirectTargetWithoutItsFieldNameIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::FIRST_TARGET, ['type' => 'direct', 'settings' => []]);

        static::assertSame(['mappingConfig[0]: Empty field name.'], $this->check->problems($state, null));
    }

    public function testAMappingEntryWithoutADataTargetIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::FIRST_TARGET, null);

        static::assertSame(
            ['mappingConfig[0].dataTarget.type is missing: every mapping entry needs a data target.'],
            $this->check->problems($state, null)
        );
    }

    public function testAMappingEntryThatIsNoObjectIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, 'mappingConfig.1', 'vin');

        static::assertSame(
            ['mappingConfig[1] must be a mapping entry: an object with a dataSourceIndex and a dataTarget.'],
            $this->check->problems($state, null)
        );
    }

    /**
     * @dataProvider missingFields
     */
    public function testAFieldTheClassLacksIsAProblem(string $fieldName): void
    {
        $state = self::with(self::CONFIGURATION, self::FIRST_FIELD, $fieldName);

        static::assertSame([sprintf(self::NOT_A_FIELD, 0, $fieldName)], $this->check->problems($state, null));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function missingFields(): array
    {
        return [
            'no such field' => [self::MISSING_FIELD],
            'no such brick field' => ['bricks.' . ImportConfigCheckFixture::BRICK_NAME . '.torque'],
            'a brick the container does not allow' => ['bricks.DiOtherBrick.power'],
            'a field that holds no bricks' => ['vin.' . ImportConfigCheckFixture::BRICK_NAME . '.power'],
            'a path the importer cannot split' => ['bricks.power'],
        ];
    }

    /**
     * @dataProvider writableFields
     */
    public function testAFieldTheImporterCanWriteIsNoProblem(string $fieldName): void
    {
        $state = self::with(self::CONFIGURATION, self::FIRST_FIELD, $fieldName);

        static::assertSame([], $this->check->problems($state, null));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writableFields(): array
    {
        return [
            'an own field' => ['name'],
            'a localized field' => ['description'],
            'a brick field' => ['bricks.' . ImportConfigCheckFixture::BRICK_NAME . '.power'],
            'the key' => ['key'],
            'the path' => ['path'],
            'another setter of the object' => ['published'],
        ];
    }

    public function testAClassificationStoreTargetNeedsAClassificationStoreField(): void
    {
        $target = ['type' => 'classificationstore', 'settings' => [
            'fieldName' => 'attributes',
            'keyId' => '1-2',
            'language' => '',
        ]];
        $state = self::with(self::CONFIGURATION, self::FIRST_TARGET, $target);
        static::assertSame([], $this->check->problems($state, null));

        static::assertSame(
            ['mappingConfig[0].dataTarget.settings.fieldName "vin" is not a classification store field of class '
                . ImportConfigCheckFixture::CLASS_NAME . '.'],
            $this->check->problems(self::with($state, self::FIRST_FIELD, 'vin'), null)
        );
    }

    public function testACronDefinitionTheSchedulerCannotReadIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::CRON, 'every night');

        static::assertSame(
            ['executionConfig.cronDefinition "every night" is not a cron expression like "0 3 * * *".'],
            $this->check->problems($state, null)
        );
        static::assertSame(
            [],
            $this->check->problems(self::with(self::CONFIGURATION, self::CRON, self::NIGHTLY), null)
        );
        static::assertSame(
            ['executionConfig.cronDefinition "0" is not a cron expression like "0 3 * * *".'],
            $this->check->problems(self::with(self::CONFIGURATION, self::CRON, '0'), null)
        );
        static::assertSame([], $this->check->problems(self::with(self::CONFIGURATION, self::CRON, null), null));
    }

    /**
     * @dataProvider unreadableDates
     */
    public function testAScheduledDateTheSchedulerCannotReadIsAProblem(string $scheduledAt): void
    {
        $state = self::with(self::CONFIGURATION, self::EXECUTION, [
            'scheduleType' => self::JOB,
            'scheduledAt' => $scheduledAt,
        ]);

        static::assertSame(
            [sprintf(
                'executionConfig.scheduledAt "%s" is not a date and time like "31-12-2026 23:30" (d-m-Y H:i).',
                $scheduledAt,
            )],
            $this->check->problems($state, null)
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadableDates(): array
    {
        return [
            'another format' => ['2026-12-31 23:30'],
            'a zero' => ['0'],
            'a day that does not exist' => ['32-13-2026 23:30'],
        ];
    }

    public function testAScheduledDateTheSchedulerReadsIsNoProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::EXECUTION, [
            'scheduleType' => self::JOB,
            'scheduledAt' => self::NEW_YEARS_EVE,
        ]);

        static::assertSame([], $this->check->problems($state, null));
    }

    /**
     * @dataProvider unknownScheduleTypes
     */
    public function testAScheduleTypeTheSchedulerDoesNotKnowIsAProblem(mixed $scheduleType, string $printed): void
    {
        $state = self::with(self::CONFIGURATION, self::EXECUTION, [
            'scheduleType' => $scheduleType,
            'scheduledAt' => self::NEW_YEARS_EVE,
            'cronDefinition' => self::NIGHTLY,
        ]);

        static::assertSame(
            [sprintf(
                'executionConfig.scheduleType "%s" is not a schedule type; use "cron", "recurring" or "job".',
                $printed,
            )],
            $this->check->problems($state, null)
        );
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function unknownScheduleTypes(): array
    {
        return [
            'a misspelt job' => ['Job', 'Job'],
            'another word' => ['foo', 'foo'],
            'a number' => [0, '0'],
            'a list' => [[self::JOB], self::NOT_A_STRING],
        ];
    }

    /**
     * @dataProvider knownScheduleTypes
     */
    public function testAScheduleTypeTheSchedulerKnowsIsNoProblem(?string $scheduleType): void
    {
        $state = self::with(self::CONFIGURATION, self::EXECUTION, [
            'scheduleType' => $scheduleType,
            'scheduledAt' => self::NEW_YEARS_EVE,
            'cronDefinition' => self::NIGHTLY,
        ]);

        static::assertSame([], $this->check->problems($state, null));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function knownScheduleTypes(): array
    {
        return [
            'cron' => ['cron'],
            'the editor\'s cron' => ['recurring'],
            'job' => [self::JOB],
            // the scheduler reads an unset type as cron
            'unset' => [null],
            'empty' => [''],
        ];
    }

    /**
     * The scheduler runs a job only when the configuration was saved before it, and approving saves now.
     *
     * @dataProvider scheduledDatesNotInTheFuture
     */
    public function testAScheduledDateNotInTheFutureIsAProblem(string $scheduledAt): void
    {
        static::assertSame([self::notInTheFuture($scheduledAt)], $this->check->problems(self::job($scheduledAt), null));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scheduledDatesNotInTheFuture(): array
    {
        return [
            'a past date' => ['01-01-2026 00:00'],
            'a minute ago' => ['01-06-2026 11:59'],
            'now' => ['01-06-2026 12:00'],
        ];
    }

    public function testAScheduledDateAMinuteFromNowIsNoProblem(): void
    {
        static::assertSame([], $this->check->problems(self::job('01-06-2026 12:01'), null));
    }

    /** an empty schedule never runs, which is the review's to judge */
    public function testAnUnsetScheduledDateIsNoProblem(): void
    {
        static::assertSame([], $this->check->problems(self::job(''), null));
        static::assertSame([], $this->check->problems(self::job(null), null));
    }

    /** the check runs again at the approval, which saves at its own time */
    public function testAScheduledDateThatPassedBeforeTheApprovalIsAProblemThen(): void
    {
        $state = self::job('02-06-2026 08:00');
        static::assertSame([], $this->check->problems($state, null));

        $approvedLater = ImportConfigCheckFixture::check(
            ['asset' => static fn (): AssetLoader => new AssetLoader()],
            ImportConfigCheckFixture::clockAt('2026-06-02 08:30:00'),
        );
        static::assertSame(
            [self::notInTheFuture('02-06-2026 08:00')],
            $approvedLater->problems($state, self::CONFIGURATION),
        );
    }

    /**
     * @dataProvider unloadableCleanupStrategies
     */
    public function testACleanupStrategyTheImportCannotLoadIsAProblem(mixed $strategy, string $printed): void
    {
        $state = self::with(self::CONFIGURATION, self::CLEANUP, ['doCleanup' => true, 'strategy' => $strategy]);

        static::assertSame(
            [sprintf('processingConfig.cleanup.strategy "%s" is not a cleanup strategy here.', $printed)],
            $this->check->problems($state, null)
        );
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function unloadableCleanupStrategies(): array
    {
        return [
            'missing' => [null, self::NOT_A_STRING],
            'empty' => ['', ''],
            'a number' => [0, '0'],
            'a list' => [['delete'], self::NOT_A_STRING],
        ];
    }

    public function testACleanupStrategyTheImportCanLoadIsNoProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::CLEANUP, ['doCleanup' => true, 'strategy' => 'delete']);

        static::assertSame([], $this->check->problems($state, null));
    }

    /** the import never loads a strategy while cleanup is off */
    public function testAnyCleanupStrategyIsNoProblemWhileCleanupIsOff(): void
    {
        foreach ([['doCleanup' => false, 'strategy' => ''], ['doCleanup' => false]] as $cleanup) {
            $state = self::with(self::CONFIGURATION, self::CLEANUP, $cleanup);
            static::assertSame([], $this->check->problems($state, null));
        }
    }

    public function testACleanupStrategyTheInstallationLacksIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::CLEANUP, [
            'doCleanup' => true,
            'strategy' => 'archive',
        ]);

        static::assertSame(
            ['processingConfig.cleanup.strategy "archive" is not a cleanup strategy here.'],
            $this->check->problems($state, null)
        );
    }

    /**
     * @dataProvider unprocessedExecutionTypes
     */
    public function testAnExecutionTypeNoQueueCommandProcessesIsAProblem(mixed $executionType, string $printed): void
    {
        $state = self::with(self::CONFIGURATION, self::EXECUTION_TYPE, $executionType);

        static::assertSame(
            [sprintf(self::NOT_AN_EXECUTION_TYPE, $printed)],
            $this->check->problems($state, null)
        );
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function unprocessedExecutionTypes(): array
    {
        return [
            'unknown' => ['foo', 'foo'],
            'capitalised' => ['Sequential', 'Sequential'],
            'empty' => ['', ''],
            'a list' => [['parallel'], self::NOT_A_STRING],
        ];
    }

    /**
     * @dataProvider processedExecutionTypes
     */
    public function testAnExecutionTypeAQueueCommandProcessesIsNoProblem(?string $executionType): void
    {
        // a missing one is queued as sequential
        $state = self::with(self::CONFIGURATION, self::EXECUTION_TYPE, $executionType);

        static::assertSame([], $this->check->problems($state, null));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function processedExecutionTypes(): array
    {
        return [
            'sequential' => ['sequential'],
            'parallel' => ['parallel'],
            'missing' => [null],
        ];
    }

    public function testAStoredExecutionTypeIsNotJudgedAgain(): void
    {
        $stored = self::with(self::CONFIGURATION, self::EXECUTION_TYPE, 'foo');
        $state = self::with($stored, 'processingConfig.doDeltaCheck', true);

        static::assertSame([], $this->check->problems($state, $stored));
        static::assertSame(
            [sprintf(self::NOT_AN_EXECUTION_TYPE, 'bar')],
            $this->check->problems(self::with($state, self::EXECUTION_TYPE, 'bar'), $stored)
        );
    }

    public function testAStoredExecutionTypeTheInterpreterCannotTakeStillFailsAChangedInterpreter(): void
    {
        $stored = self::with(self::CONFIGURATION, self::EXECUTION_TYPE, ['parallel']);
        $state = self::with($stored, 'interpreterConfig.settings.path', 'cars');

        static::assertSame(
            ['interpreterConfig: a setting of the "json" interpreter is missing or has the wrong type.'],
            $this->check->problems($state, $stored)
        );
    }

    public function testALoaderTheInstallationLacksIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::LOADER, ['type' => 'vendor.feed']);

        static::assertSame(
            ['loaderConfig.type: "vendor.feed" is not a loader here.'],
            $this->check->problems($state, null)
        );
    }

    public function testASectionThatIsNoObjectIsAProblem(): void
    {
        static::assertSame(
            ['loaderConfig must be an object.'],
            $this->check->problems(self::with(self::CONFIGURATION, self::LOADER, 'asset'), null)
        );
        static::assertSame(
            ['mappingConfig must be a list of mapping entries, one per column.'],
            $this->check->problems(self::with(self::CONFIGURATION, self::MAPPING, 'vin'), null)
        );
    }

    /** a stored section the update leaves alone is not the update's to refuse */
    public function testAnUpdateIsJudgedOnlyWhereItChangesTheStoredConfiguration(): void
    {
        $stored = self::with(self::CONFIGURATION, self::INTERPRETER, ['type' => 'xml', 'settings' => []]);
        $stored = self::with($stored, self::FIRST_FIELD, self::MISSING_FIELD);
        $stored = self::with($stored, self::CRON, 'every night');
        $stored = self::with($stored, 'mappingConfig.0.mappingId', 'm-vin');

        static::assertSame([], $this->check->problems(self::with($stored, 'general.active', false), $stored));

        // the stored row is matched without the id the editor minted; the row copied from it is new
        $copy = self::with(self::CONFIGURATION[self::MAPPING][0], self::TARGET_FIELD, self::MISSING_FIELD);
        $state = self::with($stored, 'mappingConfig.0', self::with($stored[self::MAPPING][0], 'mappingId', 'm-new'));
        $state = self::with($state, 'mappingConfig.1', self::with($copy, 'label', 'VIN again'));

        static::assertSame(
            [sprintf(self::NOT_A_FIELD, 1, self::MISSING_FIELD)],
            $this->check->problems($state, $stored)
        );
    }

    public function testAnUpdateThatChangesTheClassJudgesEveryRowAgain(): void
    {
        $stored = self::with(self::CONFIGURATION, self::CLASS_ID_PATH, 'DI_OTHER_CLASS');
        $stored = self::with($stored, self::FIRST_FIELD, self::MISSING_FIELD);
        $state = self::with($stored, self::CLASS_ID_PATH, ImportConfigCheckFixture::CLASS_ID);

        static::assertSame(
            [sprintf(self::NOT_A_FIELD, 0, self::MISSING_FIELD)],
            $this->check->problems($state, $stored)
        );
    }

    /** an entry for nobody would still replace the adapter permission every non-admin has */
    public function testAPermissionEntryForNoUserHereIsAProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::PERMISSIONS, [
            'user' => [['name' => 'data-stewrad', 'read' => true, 'update' => true]],
        ]);

        static::assertSame(
            ['permissions.user[0].name "data-stewrad" is not a user here; take the name from list_config_principals.'],
            $this->check->problems($state, null)
        );
    }

    public function testExistingPrincipalsWithFlagsAreNoProblem(): void
    {
        $state = self::with(self::CONFIGURATION, self::PERMISSIONS, [
            'user' => [[
                'id' => 7,
                'name' => ImportConfigCheckFixture::USER,
                'read' => true,
                'update' => false,
                'delete' => false,
            ]],
            'role' => [['name' => ImportConfigCheckFixture::ROLE, 'read' => true]],
        ]);

        static::assertSame([], $this->check->problems($state, null));
    }

    /** a stored entry for a user deleted since is not the proposal's to refuse */
    public function testPermissionsAreJudgedOnlyWhereAnUpdateChangesThem(): void
    {
        $gone = ['name' => 'left-the-company', 'read' => true];
        $stored = self::with(self::CONFIGURATION, self::PERMISSIONS, ['user' => [$gone]]);

        static::assertSame([], $this->check->problems(self::with($stored, 'general.active', false), $stored));

        $state = self::with($stored, self::PERMISSIONS, [
            'user' => [$gone],
            'role' => [['name' => ImportConfigCheckFixture::ROLE, 'read' => 'true']],
        ]);
        static::assertSame(
            ['permissions.role[0].read must be true or false, not "true".'],
            $this->check->problems($state, $stored)
        );
    }

    /** @return array<string, mixed> */
    private static function job(?string $scheduledAt): array
    {
        return self::with(self::CONFIGURATION, self::EXECUTION, [
            'scheduleType' => self::JOB,
            'scheduledAt' => $scheduledAt,
        ]);
    }

    private static function notInTheFuture(string $scheduledAt): string
    {
        return sprintf(
            'executionConfig.scheduledAt "%s" is not in the future: a job is run only when it is scheduled after '
                . 'the configuration is saved, so this one would never run.',
            $scheduledAt,
        );
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private static function with(array $state, string $path, mixed $value): array
    {
        $node = &$state;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($node)) {
                $node = [];
            }
            $node = &$node[$segment];
        }
        $node = $value;

        return $state;
    }
}

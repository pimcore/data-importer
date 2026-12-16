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
use League\Flysystem\FilesystemOperator;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Branch\BranchMerge;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileType;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\CurrentUser;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\MergeFollowMessage;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RecordedRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RowFailure;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunNotifier;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunRecord;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunStoreInterface;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\WorkerMemory;
use Pimcore\Bundle\DataImporterBundle\Event\DataObject\PostSaveEvent;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Notification\Schema\SendNotificationParameters;
use Pimcore\Bundle\StudioBackendBundle\Notification\Service\SendNotificationServiceInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Contracts\ChangeControl\ConflictPolicy;
use Pimcore\Contracts\ChangeControl\Exception\BranchNotFoundException;
use Pimcore\Contracts\ChangeControl\Exception\BranchNotWritableException;
use Pimcore\Contracts\ChangeControl\MergeMode;
use Pimcore\Contracts\ChangeControl\MergeProblem;
use Pimcore\Contracts\ChangeControl\MergeProblemCode;
use Pimcore\Contracts\ChangeControl\MergeStatus;
use Pimcore\Contracts\ChangeControl\ObjectRef;
use Pimcore\Helper\LongRunningHelper;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

class AdHocBranchMergeTest extends Unit // NOSONAR php:S1200 a fake for every collaborator of the merge
{
    private const string FOLDER = '/Products/Outdoor';

    private const string MAY_NOT_SAVE = 'may not save';
    private const string BEING_MERGED = 'Branch is being merged.';

    private string $storage;

    private FileStore $files;

    private RunStoreInterface $runs;

    private AdHocFakeBranches $branches;

    private LockFactory $locks;

    private string $fileId;

    /** @var list<string> the notifications' titles */
    private array $notified = [];

    /** @var list<string> the notifications' texts */
    private array $notifiedTexts = [];

    /** @var list<Envelope> */
    private array $dispatched = [];

    /** @var list<array{int, array<int|string, mixed>}> per PostSaveEvent: the object's id and the row */
    private array $saved = [];

    /** @var list<string> */
    private array $logged = [];

    private ?\Throwable $busFailure = null;

    private ?\Throwable $listenerFailure = null;

    /** @var list<int>|null per PostSaveEvent, what the runtime cache held; null when the objects are not cached */
    private ?array $cachedAtEvent = null;

    protected function _before(): void
    {
        $this->storage = sys_get_temp_dir() . '/' . uniqid('ad-hoc-branch-merge-', true);
        mkdir($this->storage);
        $this->files = AdHocCsvFiles::store($this->storage);
        $this->runs = AdHocRunFixtures::memoryStore();
        $this->branches = new AdHocFakeBranches();
        $this->locks = new LockFactory(new InMemoryStore());

        $source = tempnam(sys_get_temp_dir(), 'ad-hoc-branch');
        file_put_contents($source, "sku;name\nSKU-1;Chair\n");
        $this->fileId = $this->files->store(AdHocRunFixtures::USER_ID, FileType::Csv, $source);
        unlink($source);
    }

    protected function _after(): void
    {
        foreach (glob($this->storage . '/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->storage . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            @rmdir($directory);
        }
        @rmdir($this->storage);
    }

    private function merge(bool $userExists = true): BranchMerge
    {
        $notifications = $this->createStub(SendNotificationServiceInterface::class);
        $notifications->method('sendNotification')->willReturnCallback(
            function (SendNotificationParameters $parameters): void {
                $this->notified[] = $parameters->getTitle();
                $this->notifiedTexts[] = $parameters->getMessage();
            }
        );

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps): Envelope {
            if ($this->busFailure !== null) {
                throw $this->busFailure;
            }
            $envelope = new Envelope($message, $stamps);
            $this->dispatched[] = $envelope;

            return $envelope;
        });

        $events = new EventDispatcher();
        $events->addListener(PostSaveEvent::class, function (PostSaveEvent $event): void {
            if ($this->listenerFailure !== null) {
                throw $this->listenerFailure;
            }
            $this->saved[] = [(int) $event->getDataObject()->getId(), $event->getRawData()];
            if ($this->cachedAtEvent !== null) {
                $this->cachedAtEvent[] = count(RuntimeCache::getInstance());
            }
        });

        $objects = $this->createStub(ConcreteObjectResolverInterface::class);
        $objects->method('getById')->willReturnCallback(function (int $id): AdHocTestObject {
            $object = new AdHocTestObject([], $id);
            if ($this->cachedAtEvent !== null) {
                // as Pimcore's getById() keeps every object it loads
                RuntimeCache::set('object_' . $id, $object);
            }

            return $object;
        });

        $users = $this->createStub(UserResolverInterface::class);
        $users->method('getById')->willReturn($userExists ? AdHocRunFixtures::user() : null);

        $logger = new class($this->logged) extends AbstractLogger {
            /** @param list<string> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = (string) $message;
            }
        };

        $messages = AdHocRunFixtures::runMessages();

        return new BranchMerge(
            $this->runs,
            $this->files,
            new RunNotifier($notifications, $messages, $logger),
            $messages,
            $bus,
            $events,
            $objects,
            new CurrentUser($users),
            $this->locks,
            $logger,
            new WorkerMemory($this->longRunningHelper()),
            $this->branches
        );
    }

    /**
     * Rows 2 and 3 update objects 42 and 43, row 4 creates a new object.
     *
     * @param array<string, mixed> $given
     */
    private function branchRun(array $given = []): RunRecord
    {
        $run = AdHocRunFixtures::run([
            'fileId' => $this->fileId,
            'total' => 3,
            'updated' => 2,
            'created' => 1,
            'branch' => AdHocFakeBranches::BRANCH,
            'targetFolder' => self::FOLDER,
            'columns' => ['SKU', 'Name'],
            ...$given,
        ]);
        foreach ([[2, 42, null], [3, 43, null], [4, null, 'row-4']] as [$row, $id, $token]) {
            $this->runs->addRecorded($run, new RecordedRow(
                $row,
                $id,
                $token,
                'SKU-' . $row,
                $token === null ? 'update' : 'create',
                'SKU-' . $row,
                self::FOLDER,
                ['SKU-' . $row, 'Chair'],
                ['sku' => 'SKU-' . $row]
            ));
        }
        $this->runs->save($run);

        return $run;
    }

    private function stored(): RunRecord
    {
        return $this->runs->find(AdHocRunFixtures::USER_ID, $this->fileId) ?? throw new \LogicException('no run');
    }

    /**
     * @return array<int, string> per row, why it was not saved
     */
    private function failures(): array
    {
        $stored = json_decode((string) $this->files->readFailedRows(AdHocRunFixtures::USER_ID, $this->fileId), true);
        $failures = [];
        foreach ($stored['rows'] ?? [] as $row) {
            $failures[$row['row']] = $row['message'];
        }

        return $failures;
    }

    private function storeFailures(RowFailure ...$failures): void
    {
        $this->files->storeFailedRows(AdHocRunFixtures::USER_ID, $this->fileId, (string) json_encode([
            'columns' => ['SKU', 'Name'],
            'rows' => array_map(static fn (RowFailure $failure): array => $failure->toArray(), $failures),
        ]));
    }

    /**
     * A lock store that counts how often a lock is extended; with a lifetime, every lock is taken for that long.
     */
    private function lockStore(?float $lifetime): InMemoryStore
    {
        $store = new class() extends InMemoryStore {
            public int $extended = 0;

            public function putOffExpiration(Key $key, float $ttl): void
            {
                // as a store whose locks expire, such as the database's
                $key->reduceLifetime($ttl);
                ++$this->extended;
            }
        };
        $this->locks = new class($store, $lifetime) extends LockFactory {
            public function __construct(PersistingStoreInterface $store, private ?float $lifetime)
            {
                parent::__construct($store);
            }

            public function createLock(
                string $resource,
                ?float $ttl = 300.0,
                bool $autoRelease = true
            ): SharedLockInterface {
                return parent::createLock($resource, $this->lifetime ?? $ttl, $autoRelease);
            }
        };

        return $store;
    }

    /**
     * A merging run whose rows update objects 1002 onwards, and a merge that wrote every one of them.
     */
    private function recordRows(int $rows): void
    {
        $run = $this->branchRun(['state' => RunRecord::MERGING, 'total' => $rows, 'updated' => $rows, 'created' => 0]);
        $this->runs->forgetRecorded($run);
        for ($row = 2; $row < $rows + 2; ++$row) {
            $sku = 'SKU-' . $row;
            $this->runs->addRecorded(
                $run,
                new RecordedRow(
                    $row,
                    1000 + $row,
                    null,
                    $sku,
                    'update',
                    $sku,
                    self::FOLDER,
                    [$sku, 'Chair'],
                    ['sku' => $sku]
                )
            );
        }
        $this->branches->statusAnswers = [MergeStatus::merged(
            self::branch(),
            array_map(static fn (int $row): ObjectRef => ObjectRef::of(1000 + $row), range(2, $rows + 1))
        )];
    }

    /**
     * Follows the merge as a worker does, whose memory is let go through the container.
     */
    private function followInAWorker(): void
    {
        $previousKernel = (new \ReflectionProperty(\Pimcore::class, 'kernel'))->getValue();
        $container = $this->createStub(ContainerInterface::class);
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        \Pimcore::setKernel($kernel);
        RuntimeCache::clear();

        try {
            $this->merge()->follow(AdHocRunFixtures::USER_ID, $this->fileId);
        } finally {
            RuntimeCache::clear();
            (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $previousKernel);
        }
    }

    private function longRunningHelper(): LongRunningHelper
    {
        $helper = new LongRunningHelper($this->createStub(ConnectionRegistry::class));
        $helper->setLogger(new NullLogger());

        return $helper;
    }

    private function uploadExists(): bool
    {
        return $this->files->findType(AdHocRunFixtures::USER_ID, $this->fileId) !== null;
    }

    private static function branch(): \Symfony\Component\Uid\Uuid
    {
        return AdHocFakeBranches::branch();
    }

    public function testABranchWithEveryRowIsMergedAtOnceAsTheUserAndTheFileWins(): void
    {
        $this->branches->mergeAnswers = [MergeStatus::merged(
            self::branch(),
            [ObjectRef::of(42), ObjectRef::of(43), ObjectRef::created('row-4', 77)]
        )];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $this->assertSame(
            [[MergeMode::Save, ConflictPolicy::BranchWins, 'run-user']],
            $this->branches->merges,
            'new objects stay unpublished, changed ones keep their state'
        );
        $run = $this->stored();
        $this->assertSame([RunRecord::DONE, 2, 1, 0], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame(
            [[42, 43], [77]],
            [$run->updatedIds, $run->createdIds],
            'the new object is known by the id the merge gave it, for the list of the import\'s objects'
        );
        $this->assertNotNull($run->finishedAt);
        $this->assertSame(
            [[42, ['sku' => 'SKU-2']], [43, ['sku' => 'SKU-3']], [77, ['sku' => 'SKU-4']]],
            $this->saved,
            'the import\'s events follow the merge, for each object written'
        );
        $this->assertSame([], $this->runs->recorded($run));
        $this->assertFalse($this->uploadExists(), 'the file goes once the import is merged');
        $this->assertSame(
            ['data-importer.ad-hoc-import.run.notification.title {"{{file}}":"autumn.csv"}'],
            $this->notified
        );
    }

    public function testAnObjectThatAlreadyHoldsTheFilesValuesCountsAsUpdated(): void
    {
        $this->branches->mergeAnswers = [MergeStatus::merged(
            self::branch(),
            [ObjectRef::of(42), ObjectRef::created('row-4', 77)],
            [ObjectRef::of(43)]
        )];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $run = $this->stored();
        $this->assertSame([2, 1, 0], [$run->updated, $run->created, $run->failed]);
        $this->assertSame([42, 77], array_column($this->saved, 0), 'nothing was saved for it');
    }

    public function testRowsTheMergeHadNothingToWriteForCountAsSaved(): void
    {
        // importing an unchanged file again: the branch holds no change, so the merge covers no object
        $this->branches->mergeAnswers = [MergeStatus::merged(self::branch(), [])];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $run = $this->stored();
        $this->assertSame([RunRecord::DONE, 2, 1, 0], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame([], $this->failures(), 'no row reads as interrupted');
        $this->assertSame([], $this->saved, 'nothing was saved, so no event follows');
    }

    public function testARowThatCouldNotBeWrittenHoldsTheMergeForADecision(): void
    {
        $failure = new RowFailure(
            5,
            'SKU-5',
            'update',
            'You may not save objects in /Products/Archive',
            ['SKU-5', 'Chair']
        );

        $this->merge()->rowsWritten(
            $this->branchRun(['total' => 4, 'failed' => 1]),
            null,
            AdHocRunFixtures::user(),
            [$failure]
        );

        $this->assertSame([], $this->branches->calls, 'nothing is merged, and the branch stays');
        $run = $this->stored();
        $this->assertSame(RunRecord::DECISION, $run->state);
        $this->assertNotNull($run->waitingSince);
        $this->assertSame([5 => 'You may not save objects in /Products/Archive'], $this->failures());
        $this->assertTrue($this->uploadExists(), 'the file stays until the user decided');
        $this->assertSame(
            ['data-importer.ad-hoc-import.merge.decision.title {"{{file}}":"autumn.csv"}'],
            $this->notified
        );
        $this->assertStringContainsString(
            '"{{ready}}":"3","{{failed}}":"1","{{folder}}":"/Products/Outdoor"',
            $this->notifiedTexts[0]
        );
    }

    public function testARefusedMergeNamesTheRowOfEachProblemInTheImportsOwnWords(): void
    {
        $this->branches->mergeAnswers = [MergeStatus::refused(self::branch(), 3, [
            new MergeProblem(
                ObjectRef::of(42),
                null,
                'User 7 may not publish object 42',
                code: MergeProblemCode::NotAllowed
            ),
            new MergeProblem(ObjectRef::token('row-4'), null, 'key taken', code: MergeProblemCode::InvalidPlace),
            new MergeProblem(null, null, 'SQLSTATE[23000]: duplicate entry in objects', code: MergeProblemCode::Other),
        ])];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $run = $this->stored();
        $this->assertSame([RunRecord::DECISION, 1, 0, 2], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame([
            2 => 'data-importer.ad-hoc-import.run.may-not-save {"{{folder}}":"/Products/Outdoor"}',
            4 => 'data-importer.ad-hoc-import.check.key-taken {"{{key}}":"SKU-4","{{folder}}":"/Products/Outdoor"}',
        ], $this->failures());
        $this->assertSame(
            'data-importer.ad-hoc-import.merge.notice'
            . ' {"{{reason}}":"data-importer.ad-hoc-import.run.save-failed-unknown"}',
            $run->notice,
            'a problem of no row is told above the table'
        );
        $this->assertStringNotContainsString(
            'SQLSTATE',
            (string) json_encode([$run->toArray(), $this->failures(), $this->notifiedTexts])
        );
        $this->assertStringContainsString('SQLSTATE', implode("\n", $this->logged), 'the reason goes to the log');
        $this->assertSame(['merge'], $this->branches->calls, 'the branch stays open for the decision');
    }

    public function testARefusalThatNamesNoRowEndsTheRunInsteadOfAskingForADecision(): void
    {
        $this->branches->mergeAnswers = [MergeStatus::refused(self::branch(), 3, [
            new MergeProblem(null, null, 'x', code: MergeProblemCode::Other),
            new MergeProblem(ObjectRef::of(99), null, 'not of this import', code: MergeProblemCode::ObjectGone),
        ])];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $run = $this->stored();
        $this->assertSame([RunRecord::DONE, 0, 0, 3], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame(['merge', 'discard'], $this->branches->calls, 'leaving out no row would be refused again');
        $this->assertNotNull($run->notice);
        $this->assertSame(array_fill(2, 3, $run->notice), $this->failures());
        $this->assertFalse($this->uploadExists());
    }

    public function testAMergedImportWhoseUploadCannotBeDeletedEndsAllTheSame(): void
    {
        $run = $this->branchRun();
        $storage = $this->createStub(FilesystemOperator::class);
        $storage->method('delete')->willThrowException(new \RuntimeException('disk gone'));
        $this->files = new FileStore($storage, new LockFactory(new InMemoryStore()));
        $this->branches->mergeAnswers = [MergeStatus::merged(
            self::branch(),
            [ObjectRef::of(42), ObjectRef::of(43), ObjectRef::created('row-4', 77)]
        )];

        $this->merge()->rowsWritten($run, null, AdHocRunFixtures::user(), []);

        $this->assertSame(RunRecord::DONE, $this->stored()->state);
        $this->assertStringContainsString('disk gone', implode("\n", $this->logged));
        $this->assertCount(1, $this->notified, 'the user is still told');
    }

    public function testMergingWithoutTheRowsThatCannotBeSavedTakesOnlyTheirObjectsOut(): void
    {
        $run = $this->branchRun(['state' => RunRecord::DECISION, 'updated' => 1, 'failed' => 2, 'total' => 4]);
        $this->storeFailures(
            new RowFailure(2, 'SKU-2', 'update', self::MAY_NOT_SAVE, ['SKU-2', 'Chair']),
            new RowFailure(9, 'SKU-9', 'update', 'listener left it out', ['SKU-9', 'Chair'])
        );
        $this->branches->mergeAnswers = [
            MergeStatus::merged(self::branch(), [ObjectRef::of(43), ObjectRef::created('row-4', 77)]),
        ];

        $run = $this->merge()->mergeLeavingOut($run, AdHocRunFixtures::user());

        $this->assertEquals([ObjectRef::of(42)], $this->branches->takenOut, 'row 9 never was in the branch');
        $this->assertSame(['take out 1', 'merge'], $this->branches->calls);
        $this->assertSame([RunRecord::DONE, 1, 1, 2], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame(
            [2 => self::MAY_NOT_SAVE, 9 => 'listener left it out'],
            $this->failures(),
            'the rows left out are told as not saved'
        );
    }

    public function testMergingWithoutTheRowsThatCannotBeSavedReadsTheRunsRowsOneAtATime(): void
    {
        $this->runs = AdHocRunFixtures::memoryStore(true);
        $run = $this->branchRun(['state' => RunRecord::DECISION, 'updated' => 1, 'created' => 0, 'failed' => 2]);
        $this->storeFailures(
            new RowFailure(2, 'SKU-2', 'update', self::MAY_NOT_SAVE, ['SKU-2', 'Chair']),
            new RowFailure(4, 'SKU-4', 'create', self::MAY_NOT_SAVE, ['SKU-4', 'Chair'])
        );
        $this->branches->mergeAnswers = [MergeStatus::merged(self::branch(), [ObjectRef::of(43)])];

        $run = $this->merge()->mergeLeavingOut($run, AdHocRunFixtures::user());

        $this->assertEquals([ObjectRef::of(42), ObjectRef::token('row-4')], $this->branches->takenOut);
        $this->assertSame([RunRecord::DONE, 1, 0], [$run->state, $run->updated, $run->created]);
    }

    public function testASecondRefusalShowsTheTableAgainWithItsNewNumbers(): void
    {
        $run = $this->branchRun(['state' => RunRecord::DECISION, 'updated' => 1, 'failed' => 1]);
        $this->storeFailures(new RowFailure(2, 'SKU-2', 'update', self::MAY_NOT_SAVE, ['SKU-2', 'Chair']));
        $this->branches->mergeAnswers = [MergeStatus::refused(self::branch(), 2, [
            new MergeProblem(ObjectRef::of(43), 'name', 'gone', code: MergeProblemCode::ObjectGone),
        ])];

        $run = $this->merge()->mergeLeavingOut($run, AdHocRunFixtures::user());

        $this->assertSame([RunRecord::DECISION, 0, 1, 2], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame(
            [2 => self::MAY_NOT_SAVE, 3 => 'data-importer.ad-hoc-import.merge.object-gone'],
            $this->failures()
        );
        $this->assertSame(
            ['data-importer.ad-hoc-import.merge.decision.title {"{{file}}":"autumn.csv"}'],
            $this->notified,
            'the user is asked again'
        );
    }

    public function testLeavingOutEveryRowClosesTheBranchWithoutAMerge(): void
    {
        $run = $this->branchRun(['state' => RunRecord::DECISION, 'updated' => 0, 'created' => 0, 'failed' => 3]);
        $this->storeFailures(
            new RowFailure(2, 'SKU-2', 'update', 'no', []),
            new RowFailure(3, 'SKU-3', 'update', 'no', []),
            new RowFailure(4, 'SKU-4', 'create', 'no', [])
        );

        $run = $this->merge()->mergeLeavingOut($run, AdHocRunFixtures::user());

        $this->assertSame(['take out 3', 'discard'], $this->branches->calls);
        $this->assertSame(RunRecord::DONE, $run->state);
    }

    public function testARunWhoseRowsInTheBranchAreNoLongerKnownSavesNoneOfThem(): void
    {
        $run = $this->branchRun(['state' => RunRecord::DECISION, 'updated' => 1, 'created' => 1, 'failed' => 1]);
        $this->runs->forgetRecorded($run);
        $this->storeFailures(new RowFailure(2, 'SKU-2', 'update', 'no', []));

        $run = $this->merge()->mergeLeavingOut($run, AdHocRunFixtures::user());

        $this->assertSame(['discard'], $this->branches->calls, 'nothing is merged');
        $this->assertSame([RunRecord::DONE, 0, 0, 3], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame(AdHocRunFixtures::runMessages()->cannotGoOn(AdHocRunFixtures::user()), $run->notice);
        $this->assertSame([2 => 'no'], $this->failures());
        $this->assertFalse($this->uploadExists());
    }

    public function testOnlyARunWaitingForADecisionCanBeMergedWithoutRows(): void
    {
        $this->expectException(\LogicException::class);

        $this->merge()->mergeLeavingOut($this->branchRun(['state' => RunRecord::MERGING]), AdHocRunFixtures::user());
    }

    public function testAPartialMergeKeepsWhatItWroteAndTellsTheRest(): void
    {
        $this->branches->mergeAnswers = [MergeStatus::partial(self::branch(), 3, [ObjectRef::of(42)], [
            new MergeProblem(
                ObjectRef::token('row-4'),
                null,
                'Deadlock found when trying to get lock',
                code: MergeProblemCode::WriteFailed
            ),
        ])];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $run = $this->stored();
        $this->assertSame([RunRecord::DONE, 1, 0, 2], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame([[42], []], [$run->updatedIds, $run->createdIds], 'only the objects written are listed');
        $this->assertSame([
            3 => 'data-importer.ad-hoc-import.merge.interrupted',
            4 => 'data-importer.ad-hoc-import.run.save-failed-unknown',
        ], $this->failures(), 'no choice is left: the written rows stay');
        $this->assertSame([42], array_column($this->saved, 0));
    }

    public function testARowAPartialMergeHadNothingToWriteForCountsAsSaved(): void
    {
        // row 3 held no change, so the merge covers only 42 and the new object, which it could not write
        $this->branches->mergeAnswers = [MergeStatus::partial(self::branch(), 2, [ObjectRef::of(42)], [
            new MergeProblem(ObjectRef::token('row-4'), null, 'x', code: MergeProblemCode::WriteFailed),
        ])];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $run = $this->stored();
        $this->assertSame([RunRecord::DONE, 2, 0, 1], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame([4 => 'data-importer.ad-hoc-import.run.save-failed-unknown'], $this->failures());
        $this->assertSame([42], array_column($this->saved, 0));
    }

    public function testARunningMergeIsFollowedUntilItEnds(): void
    {
        $this->branches->mergeAnswers = [MergeStatus::running(self::branch(), 3, 0)];
        $merge = $this->merge();

        $merge->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $run = $this->stored();
        $this->assertSame([RunRecord::MERGING, 3, 0], [$run->state, $run->mergeTotal, $run->mergeDone]);
        $this->assertCount(1, $this->dispatched);
        $this->assertEquals(
            new MergeFollowMessage(AdHocRunFixtures::USER_ID, $this->fileId),
            $this->dispatched[0]->getMessage()
        );
        $this->assertSame(2000, $this->dispatched[0]->last(DelayStamp::class)?->getDelay());

        $this->branches->statusAnswers = [
            MergeStatus::running(self::branch(), 3, 2),
            MergeStatus::merged(
                self::branch(),
                [ObjectRef::of(42), ObjectRef::of(43), ObjectRef::created('row-4', 77)]
            ),
        ];
        $merge->follow(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame([RunRecord::MERGING, 2], [$this->stored()->state, $this->stored()->mergeDone]);
        $this->assertCount(2, $this->dispatched);

        $merge->follow(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->assertSame(
            [RunRecord::DONE, 2, 1],
            [$this->stored()->state, $this->stored()->updated, $this->stored()->created]
        );
    }

    public function testAMergeThatWritesNothingForHalfAnHourIsGivenUp(): void
    {
        $this->branchRun(
            ['state' => RunRecord::MERGING, 'mergeTotal' => 3, 'mergeDone' => 1, 'waitingSince' => time() - 1800]
        );
        $this->branches->statusAnswers = [MergeStatus::running(self::branch(), 3, 1)];

        $this->merge()->follow(AdHocRunFixtures::USER_ID, $this->fileId);

        $run = $this->stored();
        $this->assertSame([RunRecord::DONE, 0, 0, 3], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame('data-importer.ad-hoc-import.merge.timed-out', $run->notice);
        $this->assertSame(array_fill(2, 3, 'data-importer.ad-hoc-import.merge.timed-out'), $this->failures());
        $this->assertSame([], $this->dispatched, 'nobody looks again');
    }

    public function testAMergeThatGetsOnIsWaitedFor(): void
    {
        $this->branchRun(
            ['state' => RunRecord::MERGING, 'mergeTotal' => 3, 'mergeDone' => 1, 'waitingSince' => time() - 1800]
        );
        $this->branches->statusAnswers = [MergeStatus::running(self::branch(), 3, 2)];

        $this->merge()->follow(AdHocRunFixtures::USER_ID, $this->fileId);

        $this->assertSame(RunRecord::MERGING, $this->stored()->state);
        $this->assertGreaterThan(time() - 60, (int) $this->stored()->waitingSince);
    }

    public function testFollowingARunThatIsNotMergingDoesNothing(): void
    {
        $this->branchRun(['state' => RunRecord::DONE]);

        $this->merge()->follow(AdHocRunFixtures::USER_ID, $this->fileId);
        $this->merge()->follow(AdHocRunFixtures::USER_ID, 'no-such-file');

        $this->assertSame([], $this->branches->calls);
    }

    public function testFollowingWhileAnotherWorkerFollowsDoesNothing(): void
    {
        $this->branchRun(['state' => RunRecord::MERGING]);
        $lock = $this->locks->createLock(
            sprintf('data_importer_ad_hoc_merge_%d_%s', AdHocRunFixtures::USER_ID, $this->fileId)
        );
        $lock->acquire();

        $this->merge()->follow(AdHocRunFixtures::USER_ID, $this->fileId);

        $this->assertSame([], $this->branches->calls);
    }

    public function testAMergeWhoseStatusIsGoneFailsItsRows(): void
    {
        $this->branchRun(['state' => RunRecord::MERGING]);
        $this->branches->statusAnswers = [null];

        $this->merge()->follow(AdHocRunFixtures::USER_ID, $this->fileId);

        $this->assertSame([RunRecord::DONE, 3], [$this->stored()->state, $this->stored()->failed]);
        $this->assertSame(array_fill(2, 3, 'data-importer.ad-hoc-import.merge.interrupted'), $this->failures());
    }

    public function testAMergeOfAUserDeletedMeanwhileEnds(): void
    {
        $this->branchRun(['state' => RunRecord::MERGING]);

        $this->merge(false)->follow(AdHocRunFixtures::USER_ID, $this->fileId);

        $this->assertSame(RunRecord::DONE, $this->stored()->state);
        $this->assertSame([], $this->branches->calls, 'nobody is left to ask as');
    }

    public function testRowsWrittenForAUserDeletedMeanwhileEndWithoutAMergeOrANotification(): void
    {
        $this->merge()->rowsWritten(
            $this->branchRun(),
            null,
            null,
            [new RowFailure(2, 'SKU-2', 'update', 'no', [])]
        );

        $this->assertSame([], $this->branches->calls, 'nobody is left to merge as');
        $this->assertSame(RunRecord::DONE, $this->stored()->state);
        $this->assertSame([2 => 'no'], $this->failures());
        $this->assertSame([], $this->notified);
        $this->assertFalse($this->uploadExists());
    }

    public function testAMergeThatCannotStartClosesTheBranchAndFailsTheRows(): void
    {
        $this->branches->mergeAnswers = [new BranchNotWritableException(self::BEING_MERGED)];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $this->assertSame(['merge', 'discard'], $this->branches->calls);
        $run = $this->stored();
        $this->assertSame([RunRecord::DONE, 0, 0, 3], [$run->state, $run->updated, $run->created, $run->failed]);
        $this->assertSame(array_fill(2, 3, 'data-importer.ad-hoc-import.run.save-failed-unknown'), $this->failures());
    }

    public function testAFailedMergeListsNoObjectAsSaved(): void
    {
        $this->branches->mergeAnswers = [new BranchNotWritableException(self::BEING_MERGED)];

        $this->merge()->rowsWritten(
            $this->branchRun(['updatedIds' => [42, 43]]),
            null,
            AdHocRunFixtures::user(),
            []
        );

        $run = $this->stored();
        $this->assertSame(
            [[], []],
            [$run->updatedIds, $run->createdIds],
            'the objects counted while writing into the branch were never saved'
        );
    }

    public function testABranchWithoutARowIsClosedWithoutAMerge(): void
    {
        $run = $this->branchRun(['updated' => 0, 'created' => 0, 'total' => 1]);
        $this->runs->forgetRecorded($run);

        $this->merge()->rowsWritten($run, AdHocRunFixtures::plan([], []), AdHocRunFixtures::user(), []);

        $this->assertSame(['discard'], $this->branches->calls);
        $this->assertSame(RunRecord::DONE, $this->stored()->state);
    }

    public function testEveryRowRefusedBeforeTheBranchStillWaitsForADecision(): void
    {
        $run = $this->branchRun(['updated' => 0, 'created' => 0, 'failed' => 1, 'total' => 1]);
        $this->runs->forgetRecorded($run);

        $this->merge()->rowsWritten(
            $run,
            AdHocRunFixtures::plan([], []),
            AdHocRunFixtures::user(),
            [new RowFailure(2, 'SKU-2', 'update', 'no', [])]
        );

        $this->assertSame([], $this->branches->calls, 'the branch stays until the user decided');
        $this->assertSame(RunRecord::DECISION, $this->stored()->state);
        $this->assertSame(['SKU', 'Name'], $this->stored()->columns, 'the plan\'s columns head the download');
        $this->assertSame([2 => 'no'], $this->failures());
        $this->assertTrue($this->uploadExists(), 'the file stays for going back to the mapping');

        $merged = $this->merge()->mergeLeavingOut($this->stored(), AdHocRunFixtures::user());

        $this->assertSame(['discard'], $this->branches->calls, 'with no row left there is nothing to merge');
        $this->assertSame(RunRecord::DONE, $merged->state);
        $this->assertSame([2 => 'no'], $this->failures());
    }

    public function testDiscardingABranchThatIsGoneAlreadyForgetsTheRun(): void
    {
        $run = $this->branchRun(['state' => RunRecord::DECISION]);
        $this->branches->discardRefusal = new BranchNotFoundException('gone');

        $this->merge()->discard($run, AdHocRunFixtures::user());

        $this->assertSame([], $this->runs->recorded($run));
    }

    public function testAListenerThatFailsAfterTheMergeDoesNotUndoIt(): void
    {
        $this->listenerFailure = new \RuntimeException('listener broke');
        $this->branches->mergeAnswers = [MergeStatus::merged(self::branch(), [ObjectRef::of(42), ObjectRef::of(99)])];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $this->assertSame(RunRecord::DONE, $this->stored()->state);
        $this->assertStringContainsString(
            'a listener failed after object 42 was saved: listener broke',
            implode("\n", $this->logged)
        );
        $this->assertStringNotContainsString('object 99', implode("\n", $this->logged), 'no row of the file wrote it');
    }

    public function testALargeMergeIsFollowedRowByRowAndItsObjectsLeaveMemoryAsItGoes(): void
    {
        $rows = 450;
        $run = $this->branchRun(['state' => RunRecord::MERGING, 'total' => $rows, 'updated' => $rows, 'created' => 0]);
        $this->runs->forgetRecorded($run);
        for ($row = 2; $row < $rows + 2; ++$row) {
            $sku = 'SKU-' . $row;
            $recorded = new RecordedRow(
                $row,
                1000 + $row,
                null,
                $sku,
                'update',
                $sku,
                self::FOLDER,
                [$sku, 'Chair'],
                ['sku' => $sku]
            );
            $this->runs->addRecorded($run, $recorded);
        }
        $this->branches->statusAnswers = [MergeStatus::merged(
            self::branch(),
            array_map(static fn (int $row): ObjectRef => ObjectRef::of(1000 + $row), range(2, $rows + 1))
        )];
        $this->cachedAtEvent = [];

        $this->followInAWorker();

        $run = $this->stored();
        $this->assertSame([RunRecord::DONE, $rows, 0], [$run->state, $run->updated, $run->failed]);
        $this->assertCount($rows, $this->saved, 'every row told as saved');
        $this->assertSame([1002, ['sku' => 'SKU-2']], $this->saved[0]);
        $this->assertSame([1451, ['sku' => 'SKU-451']], $this->saved[$rows - 1]);
        $this->assertLessThanOrEqual(200, max($this->cachedAtEvent), 'objects loaded 200 rows ago are let go');
    }

    public function testAMergeExtendsItsFollowLockOnlyOnceItRunsShort(): void
    {
        $store = $this->lockStore(null);
        $this->recordRows(450);

        $this->followInAWorker();

        $this->assertSame(RunRecord::DONE, $this->stored()->state);
        $this->assertSame(1, $store->extended, 'taken, and not extended row by row while it has time left');
    }

    public function testAMergeWhoseRowsTakeLongKeepsItsFollowLock(): void
    {
        // a lock with less than half its time left at every row: as after rows that took long
        $store = $this->lockStore(100.0);
        $this->recordRows(450);

        $this->followInAWorker();

        $this->assertSame(RunRecord::DONE, $this->stored()->state);
        $this->assertSame(1 + 450, $store->extended);
    }

    public function testARefusedMergeKeepsItsFollowLockWhileItGoesThroughTheRows(): void
    {
        $store = $this->lockStore(100.0);
        $this->branchRun(['state' => RunRecord::MERGING]);
        $this->branches->statusAnswers = [MergeStatus::refused(self::branch(), 3, [
            new MergeProblem(ObjectRef::of(42), null, 'no', code: MergeProblemCode::NotAllowed),
        ])];

        $this->merge()->follow(AdHocRunFixtures::USER_ID, $this->fileId);

        $this->assertSame(RunRecord::DECISION, $this->stored()->state);
        $this->assertSame(1 + 3, $store->extended);
    }

    public function testAMergeWhoseStatusIsGoneKeepsItsFollowLockWhileItFailsTheRows(): void
    {
        $store = $this->lockStore(100.0);
        $this->branchRun(['state' => RunRecord::MERGING]);
        $this->branches->statusAnswers = [null];

        $this->merge()->follow(AdHocRunFixtures::USER_ID, $this->fileId);

        $this->assertSame(RunRecord::DONE, $this->stored()->state);
        $this->assertSame(1 + 3, $store->extended);
    }

    public function testAMergeNoWorkerCanBeAskedToFollowStaysMergingForTheMaintenance(): void
    {
        $this->busFailure = new \RuntimeException('transport down');
        $this->branches->mergeAnswers = [MergeStatus::running(self::branch(), 3, 0)];

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $this->assertSame(RunRecord::MERGING, $this->stored()->state);
        $this->assertStringContainsString('transport down', implode("\n", $this->logged));
    }

    public function testABranchThatCannotBeClosedAfterAFailedMergeIsLogged(): void
    {
        $this->branches->mergeAnswers = [new BranchNotWritableException(self::BEING_MERGED)];
        $this->branches->discardRefusal = new BranchNotWritableException('still merging');

        $this->merge()->rowsWritten($this->branchRun(), null, AdHocRunFixtures::user(), []);

        $this->assertSame([RunRecord::DONE, 3], [$this->stored()->state, $this->stored()->failed]);
        $this->assertStringContainsString('still merging', implode("\n", $this->logged));
    }
}

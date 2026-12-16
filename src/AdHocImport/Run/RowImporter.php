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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Run;

use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunMessages;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\RowRights;
use Pimcore\Bundle\DataImporterBundle\Event\DataObject\PreSaveEvent;
use Pimcore\Bundle\DataImporterBundle\Event\DataObject\ProcessElementExceptionEvent;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScope;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatchOutcome;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Model\User;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Imports one row of a file: finds its object, checks the user's rights on it, applies the mapping and hands it to the
 * writer. A row that cannot be saved is reported, and does not stop the run.
 *
 * @internal
 */
final readonly class RowImporter
{
    // the events of an import name its configuration; an ad hoc import has none
    public const string CONFIG_NAME = '';

    public function __construct(
        private RowWriterInterface $writer,
        private MappingApplicationScope $scope,
        private DryRunMessages $dryRunMessages,
        private RunMessages $messages,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
        private RowRights $rights,
    ) {
    }

    /**
     * @param int $index the row's position among the file's rows
     * @param list<int> $leftOut the positions of the writers whose value the row goes without
     * @param RunRecord|null $run the run the row belongs to, which the writer may write into
     */
    public function import(ImportPlan $plan, User $user, int $index, array $leftOut, ?RunRecord $run = null): RowOutcome
    {
        $dryRun = $plan->dryRun;
        $row = $plan->rows[$index] ?? [];
        $rowNumber = $plan->firstRowNumber + $index;
        $match = $dryRun->matcher->match($row, $rowNumber);
        $object = $match->element;
        if (!$object instanceof Concrete) {
            // a taken key stops an object the row would have created
            $action = $match->outcome === RowMatchOutcome::KeyTaken ? 'create' : null;

            return RowOutcome::failed(
                $match->matchValue,
                $action,
                $this->dryRunMessages->rowError(
                    $match,
                    $dryRun->matchField,
                    $dryRun->targetFolder,
                    $dryRun->newObjectFolder,
                    $user,
                    $dryRun->matchLanguage
                )
            );
        }

        $isNew = $match->outcome === RowMatchOutcome::New;
        $action = $isNew ? 'create' : 'update';

        try {
            $refusal = $this->rights->refusal($object, $isNew, $dryRun, $user, $leftOut, $match->matchValue);
            if ($refusal !== null) {
                return RowOutcome::failed($match->matchValue, $action, $refusal);
            }

            $refusal = $this->applyMapping($object, $dryRun, $user, $index, $row, $leftOut);
            if ($refusal !== null) {
                return RowOutcome::failed($match->matchValue, $action, $refusal);
            }

            $event = new PreSaveEvent(self::CONFIG_NAME, $row, $object);
            $this->eventDispatcher->dispatch($event);
            if ($event->shouldSkipSave()) {
                return RowOutcome::failed($match->matchValue, $action, $this->messages->leftOutByListener($user));
            }

            $this->writer->write(new RowWrite(
                $object,
                $row,
                $isNew,
                $user,
                $rowNumber,
                $match->matchValue,
                RowRights::folderOf($object, $isNew),
                $plan->cells($index),
                $run
            ));

            return RowOutcome::saved($isNew, $match->matchValue, $object->getId());
        } catch (\Throwable $throwable) { // NOSONAR php:S2221 one row must not end the run, whatever stops it
            $this->logger->error(sprintf(
                'Ad hoc import, row %d of %s: %s',
                $rowNumber,
                $dryRun->targetFolder,
                $throwable->getMessage()
            ));
            $message = $this->messages->writeFailure(
                $throwable,
                (string) $object->getKey(),
                RowRights::folderOf($object, $isNew),
                $user
            );
            $this->eventDispatcher->dispatch(new ProcessElementExceptionEvent(
                self::CONFIG_NAME,
                $row,
                $object,
                $message,
                $throwable,
                null
            ));

            return RowOutcome::failed($match->matchValue, $action, $message);
        } finally {
            // what a row changed stays in memory: another row or a retry reads the object as it is saved
            if ($object->getId() !== null) {
                RuntimeCache::set(ElementService::getElementCacheTag('object', $object->getId()), null);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $row
     * @param list<int> $leftOut
     *
     * @return string|null why a value cannot go into its field
     */
    private function applyMapping(
        Concrete $object,
        DryRunPlan $plan,
        User $user,
        int $index,
        array $row,
        array $leftOut
    ): ?string {
        return $this->scope->run(null, function () use ($object, $plan, $user, $index, $row, $leftOut): ?string {
            foreach ($plan->writers as $position => $writer) {
                if (in_array($position, $leftOut, true)) {
                    continue;
                }

                $error = $writer->forUser($user)->write($object, $index, $row);
                if ($error !== null) {
                    return $this->dryRunMessages->valueError(
                        $error,
                        $writer->field()->label,
                        $writer->fileValue($row) ?? '',
                        $user
                    );
                }
            }

            return null;
        });
    }
}

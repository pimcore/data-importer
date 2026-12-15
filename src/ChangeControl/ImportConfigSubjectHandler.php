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

namespace Pimcore\Bundle\DataImporterBundle\ChangeControl;

use Pimcore\Bundle\ChangeControlBundle\Merge\MergeSaveMode;
use Pimcore\Bundle\ChangeControlBundle\Merge\StateShapeInterface;
use Pimcore\Bundle\ChangeControlBundle\Sdk\Exception\InvalidChangeException;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectHandlerInterface;
use Pimcore\Bundle\ChangeControlBundle\Subject\SubjectRef;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Model\UserInterface;
use function sprintf;

/**
 * Import configurations as a Change Control subject: the Data Hub's handler, with the refusals an
 * approver can act on worded for them.
 *
 * @internal
 */
final readonly class ImportConfigSubjectHandler implements SubjectHandlerInterface
{
    public function __construct(
        private SubjectHandlerInterface $handler,
        private StoredConfigurationsInterface $stored,
    ) {
    }

    public function outOfDraftScope(): array
    {
        return $this->handler->outOfDraftScope();
    }

    public function shape(SubjectRef $subject): StateShapeInterface
    {
        return $this->handler->shape($subject);
    }

    public function readState(SubjectRef $subject): array
    {
        return $this->handler->readState($subject);
    }

    public function authorize(SubjectRef $subject, UserInterface $user, MergeSaveMode $mode): void
    {
        $this->handler->authorize($subject, $user, $mode);
    }

    public function authorizeRead(SubjectRef $subject, UserInterface $user): void
    {
        $this->handler->authorizeRead($subject, $user);
    }

    /**
     * @throws InvalidChangeException a create of a name saved since it was proposed; nothing was written
     */
    public function applyMerged(
        SubjectRef $subject,
        array $finalData,
        UserInterface $mergedBy,
        MergeSaveMode $mode,
    ): array {
        $name = $subject->ref;
        // the Data Hub refuses this too, worded for the log; the approver has to know to propose it again
        if (($finalData[ConfigDocument::CREATE_MARKER] ?? false) === true
            && $this->stored->find($name)?->getType() === ImportConfigPolicy::CONFIG_TYPE) {
            throw InvalidChangeException::because(sprintf(
                'The import configuration "%s" was saved after this proposal to create it was made, '
                . 'so it was not changed. '
                . 'Reject this proposal and propose it again as a change of the saved configuration.',
                $name,
            ));
        }

        return $this->handler->applyMerged($subject, $finalData, $mergedBy, $mode);
    }
}

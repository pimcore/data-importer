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

use function array_intersect_key;
use function count;
use Pimcore\Bundle\ChangeControlBundle\ChangeSet\MappedParameter\ListChangeSetsParameters;
use Pimcore\Bundle\ChangeControlBundle\ChangeSet\Service\ChangeSetServiceInterface;
use Pimcore\Bundle\ChangeControlBundle\Service\ChangeControlAuthoringInterface;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewScope;
use Pimcore\Bundle\DataImporterBundle\Preview\PreviewScopeResolverInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A scope counts only as a change set the review lists for this configuration: the listing
 * already asks the change set's visibility in the context and the subject's own read check.
 *
 * @internal
 */
final readonly class ChangeSetPreviewScopeResolver implements PreviewScopeResolverInterface
{
    public function __construct(
        private ChangeSetServiceInterface $changeSets,
        private ChangeControlAuthoringInterface $authoring,
        private ImportConfigPolicy $policy,
        private StoredConfigurationsInterface $stored,
    ) {
    }

    public function proposal(string $configName, PreviewScope $scope): ?array
    {
        if (!Uuid::isValid($scope->changeSetId)) {
            return null;
        }

        $changeSet = Uuid::fromString($scope->changeSetId);
        if (!$this->isListed($configName, $changeSet, $scope->contextRef)) {
            return null;
        }

        foreach ($this->authoring->subjectsOf($changeSet, $scope->contextRef) as $subject) {
            if ($subject->subjectType !== ImportConfigPolicy::SUBJECT_TYPE || $subject->ref !== $configName) {
                continue;
            }
            $states = $this->authoring->subjectStatesOf($changeSet, [$subject], $scope->contextRef);
            $proposed = $states[$subject->key()]['proposed'] ?? null;

            return $proposed === null ? null : $this->runnable($configName, $proposed);
        }

        return null;
    }

    public function isOpen(PreviewScope $scope): bool
    {
        if (!Uuid::isValid($scope->changeSetId)) {
            return false;
        }

        // a change set that is gone, or invisible in the context it was made in, is no longer reviewed
        $changeSet = Uuid::fromString($scope->changeSetId);
        $summary = $this->authoring->summaries([$changeSet], $scope->contextRef)[$changeSet->toRfc4122()] ?? null;

        return $summary?->isOpen() ?? false;
    }

    /**
     * The proposal as the approval would save it: the loader runs with the stored credentials
     * no proposal carries, as long as it keeps the loader type they were entered for.
     *
     * @param array<string, mixed> $proposed
     *
     * @return array<string, mixed>
     */
    private function runnable(string $configName, array $proposed): array
    {
        unset($proposed[ConfigDocument::CREATE_MARKER]);
        $stored = $this->stored->find($configName);
        if ($stored?->getType() !== ImportConfigPolicy::CONFIG_TYPE) {
            return $proposed;
        }

        // a section the proposal leaves out is the stored one, whole, in the preview
        return array_intersect_key(
            ImportConfigPolicy::withoutForeignCredentials(
                ConfigDocument::withStored($proposed, $stored->getConfiguration(), $this->policy),
                $stored->getConfiguration(),
            ),
            $proposed,
        );
    }

    private function isListed(string $configName, Uuid $changeSet, ?string $contextRef): bool
    {
        $page = 1;
        do {
            $items = $this->changeSets->list(new ListChangeSetsParameters(
                ImportConfigPolicy::SUBJECT_TYPE,
                $configName,
                $contextRef,
                $page++,
                ListChangeSetsParameters::MAX_PAGE_SIZE,
            ));
            foreach ($items as $item) {
                if (Uuid::isValid($item->getId()) && Uuid::fromString($item->getId())->equals($changeSet)) {
                    return true;
                }
            }
        } while (count($items) === ListChangeSetsParameters::MAX_PAGE_SIZE);

        return false;
    }
}

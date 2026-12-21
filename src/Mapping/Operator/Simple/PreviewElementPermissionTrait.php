<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple;

use Pimcore\Model\Element\ElementInterface;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Tool\Admin;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @internal
 */
trait PreviewElementPermissionTrait
{
    private ?TokenStorageUserResolver $previewUserResolver = null;

    #[Required]
    public function setPreviewUserResolver(TokenStorageUserResolver $userResolver): void
    {
        $this->previewUserResolver = $userResolver;
    }

    /**
     * In preview mode (dry run) elements are only returned if the current user may view them.
     * Imports (no dry run) are not affected.
     */
    private function isElementAllowedInPreview(ElementInterface $element, bool $dryRun): bool
    {
        if (!$dryRun) {
            return true;
        }

        $user = $this->previewUserResolver !== null
            ? $this->previewUserResolver->getUser()
            : Admin::getCurrentUser();

        if ($user === null) {
            return true;
        }

        return $element->isAllowed('view', $user);
    }

    /**
     * An element from a reference lookup may be unsaved: it was built by the same import and holds only import data.
     * A saved element is an existing one and needs the same view check as an element the operator loads itself.
     *
     * @template T of ElementInterface
     *
     * @param T $element
     *
     * @return list<T> the element, or nothing if the preview must not show it
     */
    private function referenceInPreview(ElementInterface $element, bool $dryRun): array
    {
        if ($element->getId() !== null && !$this->isElementAllowedInPreview($element, $dryRun)) {
            return [];
        }

        return [$element];
    }
}

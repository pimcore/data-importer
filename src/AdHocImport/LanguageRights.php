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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport;

use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\Service;
use Pimcore\Model\User;

/**
 * The languages a user may view or edit of one object or folder, as the workspaces grant them. Read once, on the
 * first language asked about: a field without a language needs no rights of its own.
 *
 * @internal
 */
final class LanguageRights
{
    private const string VIEW = 'lView';

    private const string EDIT = 'lEdit';

    private bool $resolved = false;

    /** @var array<string, int>|null null: every language */
    private ?array $languages = null;

    private function __construct(
        private readonly AbstractObject $object,
        private readonly User $user,
        private readonly string $right,
    ) {
    }

    public static function toView(AbstractObject $object, User $user): self
    {
        return new self($object, $user, self::VIEW);
    }

    public static function toEdit(AbstractObject $object, User $user): self
    {
        return new self($object, $user, self::EDIT);
    }

    public function allows(?string $language): bool
    {
        if ($language === null || $this->user->isAdmin()) {
            return true;
        }

        if (!$this->resolved) {
            $this->languages = Service::getLanguagePermissions($this->object, $this->user, $this->right);
            $this->resolved = true;
        }

        return $this->languages === null || isset($this->languages[$language]);
    }
}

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

use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunMessages;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunPlan;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\FieldWriter;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunMessages;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\User;

/**
 * Whether a user may write a row's object, as the run decides and the preview foretells: create in the folder of a
 * new object, view and save (publish, if it is live) an existing one, edit every language the row writes.
 *
 * @internal
 */
final readonly class RowRights
{
    public function __construct(
        private DryRunMessages $dryRunMessages,
        private RunMessages $messages,
    ) {
    }

    /**
     * @param list<int> $leftOut the positions of the writers whose value the row goes without
     *
     * @return string|null why the user may not write the row
     */
    public function refusal(
        Concrete $object,
        bool $isNew,
        DryRunPlan $plan,
        User $user,
        array $leftOut,
        string $matchValue
    ): ?string {
        return $this->objectRefusal($object, $isNew, $plan, $user, $matchValue)
            ?? $this->languageRefusal($object, $isNew, $plan->writers, $leftOut, $user);
    }

    /**
     * @return string|null why the user may not write the object, whatever the row writes into it
     */
    public function objectRefusal(
        Concrete $object,
        bool $isNew,
        DryRunPlan $plan,
        User $user,
        string $matchValue
    ): ?string {
        $folder = self::folderOf($object, $isNew);
        if ($isNew) {
            $parent = $object->getParent();
            if (!$parent?->isAllowed('create', $user)) {
                return $this->messages->mayNotCreate($folder, $user);
            }

            // a new object that goes live needs publish there too, as publishing it in Studio does
            return !$object->isPublished() || $parent->isAllowed('publish', $user)
                ? null
                : $this->messages->mayNotPublish($folder, $user);
        }

        if (!$object->isAllowed('view', $user)) {
            return $this->dryRunMessages->notViewable($plan->matchField, $matchValue, $user);
        }
        // whether a key in a language the user may not view matched would tell its value
        if ($plan->matchLanguage !== null && !LanguageRights::toView($object, $user)->allows($plan->matchLanguage)) {
            return $this->dryRunMessages->notViewable($plan->matchField, $matchValue, $user);
        }

        // changing what is live needs publish, as saving it in Studio does
        $right = $object->isPublished() ? 'publish' : 'save';

        return $object->isAllowed($right, $user) ? null : $this->messages->mayNotSave($folder, $user);
    }

    /**
     * @param list<FieldWriter> $writers
     * @param list<int> $leftOut the positions of the writers whose value the row goes without
     *
     * @return string|null why the user may not write a language of the row
     */
    public function languageRefusal(
        Concrete $object,
        bool $isNew,
        array $writers,
        array $leftOut,
        User $user
    ): ?string {
        $editable = LanguageRights::toEdit($object, $user);
        foreach ($writers as $position => $writer) {
            $language = $writer->field()->language;
            if ($language !== null && !in_array($position, $leftOut, true) && !$editable->allows($language)) {
                return $this->messages->mayNotEditLanguage($language, self::folderOf($object, $isNew), $user);
            }
        }

        return null;
    }

    public static function folderOf(Concrete $object, bool $isNew): string
    {
        // an object not saved yet has no path, only the folder it goes to
        $path = $isNew ? $object->getParent()?->getRealFullPath() : $object->getRealPath();

        return rtrim((string) $path, '/') ?: '/';
    }
}

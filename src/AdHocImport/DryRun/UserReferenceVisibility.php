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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun;

use Pimcore\Bundle\DataImporterBundle\AdHocImport\LanguageRights;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\LanguageVisibilityInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceQuery;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\ReferenceVisibilityInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\Hotspotimage;
use Pimcore\Model\DataObject\Data\ImageGallery;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\DataObject\Objectbrick\Data\AbstractData;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Tool;

/**
 * Keeps a configuration's load operators to the elements the user may view, and its reads of a localized field to
 * the languages the user may view; the operators load them as they do.
 *
 * @internal
 */
final readonly class UserReferenceVisibility implements ReferenceVisibilityInterface, LanguageVisibilityInterface
{
    /**
     * @param (\Closure(string): list<string>)|null $fallbackLanguages the languages Pimcore reads an empty value of the
     *                                                                 given one from; null: Pimcore's settings
     */
    public function __construct(
        private User $user,
        private ?\Closure $fallbackLanguages = null,
    ) {
    }

    public function find(ReferenceQuery $query): ?ElementInterface
    {
        return null;
    }

    public function isVisible(ElementInterface $element): bool
    {
        return $element->isAllowed('view', $this->user);
    }

    public function mayRead(ElementInterface $element, string $field, ?string $language): bool
    {
        if (!$element instanceof Concrete) {
            return true;
        }
        [$values, $definition] = $this->localizedField($element, $field);
        if ($values === null || $definition === null) {
            return true;
        }

        return $this->readsOnlyViewable(
            LanguageRights::toView($element, $this->user),
            $values,
            $definition,
            $values->getLanguage($language),
            []
        );
    }

    /**
     * The localized values that hold the field and its definition; nulls for a field that is not localized.
     * `<container>.<brick>.<field>` is a field of an object brick, as an attribute match names it.
     *
     * @return array{0: Localizedfield|null, 1: Data|null}
     */
    private function localizedField(Concrete $object, string $field): array
    {
        $holder = $object;
        $parts = explode('.', $field);
        if (count($parts) === 3) {
            [$container, $brick, $field] = $parts;
            $holder = self::call(self::call($object, $container), $brick);
        }
        // only the generated class of a class or brick with localized fields has the getter
        $values = self::call($holder, 'localizedfields');
        if (!$values instanceof Localizedfield) {
            return [null, null];
        }

        $localized = $holder instanceof AbstractData
            ? $holder->getDefinition()->getFieldDefinition('localizedfields')
            : $object->getClass()->getFieldDefinition('localizedfields');
        $definition = $localized instanceof Localizedfields ? $localized->getFieldDefinition($field) : null;

        return $definition instanceof Data ? [$values, $definition] : [null, null];
    }

    private static function call(mixed $holder, string $field): mixed
    {
        $getter = 'get' . ucfirst($field);

        return is_object($holder) && method_exists($holder, $getter) ? $holder->$getter() : null;
    }

    /**
     * Pimcore reads an empty value from the language's fallback languages in turn, up to the first that has one: each
     * language it reads must be viewable.
     *
     * @param array<string, true> $seen
     */
    private function readsOnlyViewable(
        LanguageRights $rights,
        Localizedfield $values,
        Data $definition,
        string $language,
        array $seen
    ): bool {
        if (isset($seen[$language])) {
            return true;
        }
        if (!$rights->allows($language)) {
            return false;
        }
        if (!$definition->isEmpty($values->getLocalizedValue($definition->getName(), $language, true))
            || !Localizedfield::doGetFallbackValues()) {
            return true;
        }
        $seen[$language] = true;
        $fallbacks = $this->fallbackLanguages?->__invoke($language) ?? Tool::getFallbackLanguagesFor($language);
        foreach ($fallbacks as $fallback) {
            if (!$this->readsOnlyViewable($rights, $values, $definition, $fallback, $seen)) {
                return false;
            }
            if (!$definition->isEmpty($values->getLocalizedValue($definition->getName(), $fallback))) {
                return true;
            }
        }

        return true;
    }

    /**
     * Whether the value holds an element the user may not view.
     */
    public function hidesAnElementIn(mixed $value): bool
    {
        if ($value instanceof ElementInterface) {
            return !$this->isVisible($value);
        }
        if ($value instanceof ImageGallery) {
            $value = array_map(static fn (?Hotspotimage $item) => $item?->getImage(), $value->getItems());
        }

        return is_array($value) && array_filter($value, $this->hidesAnElementIn(...)) !== [];
    }

    /**
     * The value without the elements the user may not view: such an element counts as not found.
     */
    public function visibleIn(mixed $value): mixed
    {
        if ($value instanceof ElementInterface) {
            return $this->isVisible($value) ? $value : null;
        }
        if ($value instanceof ImageGallery) {
            return new ImageGallery(array_values(array_filter(
                $value->getItems(),
                fn (?Hotspotimage $item): bool => $item?->getImage() !== null && $this->isVisible($item->getImage())
            )));
        }
        if (is_array($value)) {
            $visible = [];
            foreach ($value as $key => $item) {
                $item = $this->visibleIn($item);
                if ($item !== null) {
                    $visible[$key] = $item;
                }
            }

            return array_is_list($value) ? array_values($visible) : $visible;
        }

        return $value;
    }
}

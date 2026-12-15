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

namespace Pimcore\Bundle\DataImporterBundle\Mapping\Apply;

use Pimcore\Model\Element\ElementInterface;

/**
 * A reference lookup that also limits the languages a mapping may read of a localized field.
 *
 * @internal
 */
interface LanguageVisibilityInterface extends ReferenceLookupInterface
{
    // the warning of an operator refused a field's language; the caller tells it from other warnings by it
    public const string REFUSED = 'The field cannot be read in that language.';

    /**
     * Whether the field's value may be read in the language, including the languages it falls back to.
     *
     * @param string|null $language null: the language Pimcore reads the field in
     */
    public function mayRead(ElementInterface $element, string $field, ?string $language): bool;
}

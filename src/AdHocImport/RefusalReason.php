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

/**
 * @internal
 */
enum RefusalReason: string
{
    /** @deprecated no longer given: a file has no row limit since its check runs in the background */
    case TooManyRows = 'too-many-rows';

    case TooManyCells = 'too-many-cells';
    case Unreadable = 'unreadable';
    case WrongFormat = 'wrong-format';
}

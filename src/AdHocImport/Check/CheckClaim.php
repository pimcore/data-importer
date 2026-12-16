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

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Check;

/**
 * What a worker finds when it takes a check.
 *
 * @internal
 */
enum CheckClaim
{
    case Claimed;

    // a delivery before took it and died without a result, out of memory for one
    case ClaimedBefore;

    // a later check replaced it, or the upload is gone
    case Replaced;
}

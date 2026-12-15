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

use Pimcore\Maintenance\TaskInterface;

/**
 * Removes the ad hoc import files nobody uses any more, also of users who never upload again: a closed dialog leaves
 * its upload behind.
 *
 * @internal
 */
final readonly class AbandonedFilesTask implements TaskInterface
{
    public function __construct(
        private FileStore $files,
    ) {
    }

    public function execute(): void
    {
        $this->files->removeAllAbandoned();
    }
}

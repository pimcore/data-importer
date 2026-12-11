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

use Iterator;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\ImportPlan;

/**
 * A file cut into blocks of rows, for its check or its run: each block is planned on its own, all of them find their
 * objects through one matcher, so a value or key an earlier block claimed is still known to a later one.
 *
 * @internal
 */
final readonly class CheckBlocks
{
    /**
     * @param ImportPlan $basis the plan without rows: what every block goes by
     * @param int $total the rows of the file, as its inspection counted them
     * @param Iterator<int, ImportPlan> $blocks in the order of the file, keyed by the position of their first row
     */
    public function __construct(
        public ImportPlan $basis,
        public int $total,
        public string $fingerprint,
        public Iterator $blocks,
    ) {
    }
}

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

use Pimcore\Helper\LongRunningHelper;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Lets go of what a worker kept of one part of a long message, a check's block or a merge's rows: the objects Pimcore
 * cached and, in a debug kernel, every query and timing its profiler collected, which it keeps until the message ends.
 *
 * @internal
 */
final readonly class WorkerMemory
{
    /**
     * @param DebugDataHolder|null $queries the profiler's queries, collected in a debug kernel only
     * @param ResetInterface|null $stopwatch the profiler's timings, there in a debug kernel only
     */
    public function __construct(
        private LongRunningHelper $longRunningHelper,
        private ?DebugDataHolder $queries = null,
        private ?ResetInterface $stopwatch = null,
    ) {
    }

    /**
     * Between the parts of a message only, never inside a query or a transaction.
     */
    public function release(): void
    {
        $this->queries?->reset();
        $this->stopwatch?->reset();
        $this->longRunningHelper->cleanUp();
    }
}

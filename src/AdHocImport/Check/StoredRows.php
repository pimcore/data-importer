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

use Generator;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunRow;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\FileStore;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\User;

/**
 * The rows of a finished check, read from its stored lines only as they are iterated.
 *
 * @internal
 */
final readonly class StoredRows
{
    public function __construct(
        private FileStore $files,
    ) {
    }

    /**
     * @return Generator<int, DryRunRow> in the order of the file
     *
     * @throws InvalidArgumentException if the rows are gone: a later check replaced this one meanwhile
     */
    public function of(User $user, string $fileId, CheckRecord $check): Generator
    {
        try {
            $rows = $this->files->checkRows($user->getId(), $fileId, $check->checkId);
        } catch (UnreadableCheckException $exception) {
            throw self::checkAgain($fileId, $exception);
        }

        return self::decoded($rows);
    }

    /**
     * What a run of the check imports with the error mode, as the check counted it.
     *
     * @throws InvalidArgumentException if the rows are gone
     */
    public function forRun(
        User $user,
        string $fileId,
        CheckRecord $check,
        CheckSummary $summary,
        string $errorMode
    ): StoredCheck {
        $total = $summary->imported($errorMode);
        $imported = StoredCheck::importedRows($this->of($user, $fileId, $check), $errorMode, $summary->firstRowNumber);

        return new StoredCheck($summary, $total, self::counted($imported, $total));
    }

    public static function checkAgain(
        string $fileId,
        ?UnreadableCheckException $previous = null
    ): InvalidArgumentException {
        return new InvalidArgumentException(
            sprintf('File %s has no finished check with these settings; check it again.', $fileId),
            $previous
        );
    }

    /**
     * @param Generator<int, array<mixed>> $rows
     *
     * @return Generator<int, DryRunRow>
     */
    private static function decoded(Generator $rows): Generator
    {
        foreach ($rows as $data) {
            yield DryRunRow::fromArray($data);
        }
    }

    /**
     * @param Generator<int, list<int>> $imported
     *
     * @return Generator<int, list<int>>
     *
     * @throws UnreadableCheckException after the last row, if there were not as many as the check counted
     */
    private static function counted(Generator $imported, int $total): Generator
    {
        $count = 0;
        foreach ($imported as $position => $leftOut) {
            ++$count;

            yield $position => $leftOut;
        }
        // a run that waits for rows it never gets does not end
        if ($count !== $total) {
            throw new UnreadableCheckException(sprintf('The check counted %d rows to import, not %d.', $total, $count));
        }
    }
}

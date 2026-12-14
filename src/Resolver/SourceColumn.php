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

namespace Pimcore\Bundle\DataImporterBundle\Resolver;

use function is_array;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use function sprintf;

/**
 * A resolver strategy looks one column up by its dataSourceIndex; a list fails every row it reads.
 *
 * @internal
 */
final class SourceColumn
{
    /**
     * @param string $component e.g. 'loading strategy'
     *
     * @throws InvalidConfigurationException
     */
    public static function assertSingle(mixed $dataSourceIndex, string $component): void
    {
        if (is_array($dataSourceIndex)) {
            throw new InvalidConfigurationException(sprintf(
                'The dataSourceIndex of the %s must name one source column, not a list: send the column itself. '
                . 'Only the dataSourceIndex of a mapping entry is a list.',
                $component,
            ));
        }
    }
}

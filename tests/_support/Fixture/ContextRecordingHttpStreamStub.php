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

namespace Pimcore\Bundle\DataImporterBundle\Tests\Fixture;

/**
 * HttpStreamStub that also records the context options each stream was opened with.
 */
class ContextRecordingHttpStreamStub extends HttpStreamStub
{
    /**
     * @var list<array<string, array<string, mixed>>>
     */
    public static array $options = [];

    public function stream_open(string $path): bool // NOSONAR - name set by PHP's streamWrapper
    {
        static::$options[] = is_resource($this->context) ? stream_context_get_options($this->context) : [];

        return parent::stream_open($path);
    }
}

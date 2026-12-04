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

namespace Pimcore\Bundle\DataImporterBundle\Settings;

use function is_array;

/**
 * @internal
 */
final class LoaderCredentials
{
    /**
     * loader settings that hold a credential or name the server it unlocks; the http loader's
     * address may carry either in its user info or query
     */
    public const array KEYS = ['host', 'username', 'password', 'apiKey', 'url'];

    public const string MASK = '********';

    /**
     * @param array<string, mixed> $configuration
     *
     * @return array<string, mixed> every credential that is set reads as the mask, for a view that cannot save
     */
    public static function masked(array $configuration): array
    {
        if (!is_array($configuration['loaderConfig']['settings'] ?? null)) {
            return $configuration;
        }

        foreach (self::KEYS as $key) {
            if (($configuration['loaderConfig']['settings'][$key] ?? '') !== '') {
                $configuration['loaderConfig']['settings'][$key] = self::MASK;
            }
        }

        return $configuration;
    }
}

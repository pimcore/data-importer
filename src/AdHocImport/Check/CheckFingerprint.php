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
 * What a check of a file went by: its user, the file and every setting that changes a row's result, the configuration
 * mapped with and the class as they stood. A run takes a check only with the same fingerprint.
 *
 * @internal
 */
final class CheckFingerprint
{
    private function __construct()
    {
    }

    /**
     * @param array<mixed> $parameters the check's parameters as AdHocImportDryRunParameters::toArray() gives them
     * @param array<mixed>|null $configuration the Data Importer configuration as it was loaded for the check
     * @param int $classModified when the class of the objects was last changed
     */
    public static function of(
        int $userId,
        string $fileId,
        array $parameters,
        ?array $configuration,
        int $classModified
    ): string {
        $settings = self::sorted([$userId, $fileId, $parameters, $configuration, $classModified]);

        return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    }

    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        // a list keeps its order, which means something; a map's keys do not
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}

<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\DataSource\Loader;

use Exception;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
final class HttpLoader implements DataLoaderInterface
{
    private const int FIRST_REDIRECT = 300;

    private const int LAST_REDIRECT = 399;

    private string $url;

    private string $schema;

    private string $importFilePath;

    private bool $followsRedirects = true;

    public function __construct(
        private readonly Filesystem $filesystem,
    ) {
    }

    public function loadData(): string
    {
        $folder = PIMCORE_PRIVATE_VAR . '/tmp/datahub/dataimporter/http-loader/';

        $this->importFilePath = $folder . uniqid('http-import-');
        $fullUrl = $this->schema . $this->url;

        try {
            if ($this->followsRedirects) {
                $this->filesystem->copy($fullUrl, $this->importFilePath, true);
            } else {
                $this->copyWithoutRedirects($fullUrl, $folder);
            }

            return $this->importFilePath;
        } catch (Exception $ex) {
            throw new InvalidConfigurationException(
                sprintf(
                    'Could not copy from remote location `%s` to local tmp file `%s`',
                    $fullUrl,
                    $this->importFilePath
                ),
                0,
                $ex
            );
        }
    }

    /**
     * A copy that answers a redirect with a failure instead of following it: the address it was
     * judged by is the only one it reaches.
     */
    public function withoutRedirects(): self
    {
        $loader = clone $this;
        $loader->followsRedirects = false;

        return $loader;
    }

    private function copyWithoutRedirects(string $url, string $folder): void
    {
        $context = stream_context_create(['http' => ['follow_location' => 0]]);
        $source = fopen($url, 'rb', false, $context);
        if ($source === false) {
            throw new InvalidConfigurationException('The address could not be opened.');
        }

        try {
            $headers = stream_get_meta_data($source)['wrapper_data'] ?? null;
            $status = is_array($headers) && is_string($headers[0] ?? null)
                && preg_match('/^HTTP\/\S+\s+(\d{3})/u', $headers[0], $match) === 1 ? (int) $match[1] : null;
            if ($status !== null && $status >= self::FIRST_REDIRECT && $status <= self::LAST_REDIRECT) {
                throw new InvalidConfigurationException('The address redirects.');
            }

            $this->filesystem->mkdir($folder);
            $this->filesystem->dumpFile($this->importFilePath, $source);
        } finally {
            fclose($source);
        }
    }

    public function cleanup(): void
    {
        unlink($this->importFilePath);
    }

    public function setSettings(array $settings): void
    {
        if (empty($settings['url'])) {
            throw new InvalidConfigurationException('Empty URL.');
        }
        $this->url = $settings['url'];

        if (empty($settings['schema'])) {
            throw new InvalidConfigurationException('Empty Schema.');
        }
        $this->schema = $settings['schema'];
    }
}

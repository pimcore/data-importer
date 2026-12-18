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

use Closure;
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

    /** set for a fetch nobody approved yet: host => its addresses */
    private ?Closure $resolve = null;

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
            if ($this->resolve === null) {
                $this->filesystem->copy($fullUrl, $this->importFilePath, true);
            } else {
                $this->copyFromPublicAddress($folder, $this->resolve);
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
     * A copy for a fetch nobody approved yet: it resolves the host once, connects only to that
     * public address (the host still named in the request and the certificate check) and answers
     * a redirect with a failure, so the address it was judged by is the only one it reaches.
     *
     * @param (Closure(string): list<string>)|null $resolve host => its addresses
     */
    public function forUnapprovedTarget(?Closure $resolve = null): self
    {
        $loader = clone $this;
        $loader->resolve = $resolve ?? UnapprovedLoaderTarget::resolve(...);

        return $loader;
    }

    /**
     * @param Closure(string): list<string> $resolve
     */
    private function copyFromPublicAddress(string $folder, Closure $resolve): void
    {
        $host = (string) UnapprovedLoaderTarget::host($this->url);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) === false ? $resolve($host) : [$host];
        $problem = UnapprovedLoaderTarget::httpFetchProblem(
            ['schema' => $this->schema, 'url' => $this->url],
            static fn (): array => $addresses,
        );
        if ($problem !== null) {
            throw new InvalidConfigurationException($problem);
        }

        $parts = (array) parse_url($this->schema . $this->url);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $context = stream_context_create([
            'http' => ['follow_location' => 0, 'header' => 'Host: ' . $host . $port],
            'ssl' => ['peer_name' => $host, 'SNI_server_name' => $host],
        ]);
        $source = fopen($this->schema . self::withAddress($parts, $addresses[0]), 'rb', false, $context);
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

    /**
     * @param array<string, int|string> $parts of parse_url()
     */
    private static function withAddress(array $parts, string $address): string
    {
        $userInfo = '';
        if (isset($parts['user'])) {
            $password = isset($parts['pass']) ? ':' . $parts['pass'] : '';
            $userInfo = $parts['user'] . $password . '@';
        }
        $host = str_contains($address, ':') ? '[' . $address . ']' : $address;

        return $userInfo . $host . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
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
        // as written, like the proposal and preview checks: a schema those refuse is not one to store
        if (!in_array($settings['schema'], UnapprovedLoaderTarget::HTTP_SCHEMES, true)) {
            throw new InvalidConfigurationException('Invalid schema, only http:// and https:// are allowed.');
        }
        $this->schema = $settings['schema'];
    }
}

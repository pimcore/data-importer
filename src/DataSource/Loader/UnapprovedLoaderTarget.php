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

namespace Pimcore\Bundle\DataImporterBundle\DataSource\Loader;

use function array_map;
use const DNS_AAAA;
use function dns_get_record;
use const FILTER_FLAG_NO_PRIV_RANGE;
use const FILTER_FLAG_NO_RES_RANGE;
use const FILTER_VALIDATE_IP;
use function filter_var;
use function gethostbynamel;
use function implode;
use function in_array;
use function ip2long;
use function is_array;
use function is_string;
use function parse_url;
use const PHP_URL_HOST;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function strtolower;
use function trim;

/**
 * Where a loader configuration nobody has approved yet may fetch from: the http loader only
 * over http or https and only from a public host. A person sets any other target in the editor.
 *
 * @internal
 */
final class UnapprovedLoaderTarget
{
    public const array HTTP_SCHEMES = ['https://', 'http://'];

    /** names that only resolve inside a network */
    private const array LOCAL_NAMES = ['localhost'];

    private const array LOCAL_SUFFIXES = ['.localhost', '.local', '.localdomain', '.internal', '.home.arpa', '.lan'];

    /** shared address space (100.64.0.0/10) */
    private const int SHARED_NETWORK = 0x64400000;

    private const int SHARED_MASK = 0xFFC00000;

    /**
     * The http loader's scheme and address as written, without asking DNS: what a proposal is
     * refused for. Missing settings are the loader's own to name.
     *
     * @param array<mixed> $settings
     */
    public static function httpProblem(array $settings): ?string
    {
        $schema = $settings['schema'] ?? null;
        if (!is_string($schema) || $schema === '') {
            return null;
        }
        if (!in_array($schema, self::HTTP_SCHEMES, true)) {
            return sprintf(
                'loaderConfig: settings.schema must be one of %s.',
                implode(', ', array_map(static fn (string $s): string => sprintf('"%s"', $s), self::HTTP_SCHEMES))
            );
        }

        $url = $settings['url'] ?? null;
        if (!is_string($url) || $url === '') {
            return null;
        }

        if (str_contains($url, '://')) {
            return 'loaderConfig: settings.url is the address without its scheme, e.g. "example.com/feed.json".';
        }

        $host = self::host($url);

        return $host === null || !self::isPublicName($host) ? self::notPublic() : null;
    }

    /**
     * As httpProblem(), and every address the host resolves to is public: what a fetch for a
     * preview of an unapproved proposal is refused for.
     *
     * @param array<mixed> $settings
     * @param callable(string): list<string> $resolve host => its addresses
     */
    public static function httpFetchProblem(array $settings, callable $resolve): ?string
    {
        $problem = self::httpProblem($settings);
        $url = $settings['url'] ?? null;
        if ($problem !== null || !is_string($url) || $url === '') {
            return $problem;
        }

        $host = (string) self::host($url);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) === false ? $resolve($host) : [$host];
        if ($addresses === []) {
            return self::notPublic();
        }
        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                return self::notPublic();
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }

    /** the host the loader would connect to, of an address without its scheme; null for one read otherwise */
    public static function host(string $url): ?string
    {
        // a backslash, space, control character or invalid UTF-8 parses differently in the stream wrapper
        if (preg_match('/[\\\\\x00-\x20\x7f]/u', $url) !== 0) {
            return null;
        }

        $host = parse_url('https://' . $url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower(trim($host, '[].')) : null;
    }

    private static function isPublicName(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicAddress($host);
        }

        // a single label resolves through the server's search domains; a numeric last label is an
        // address in a form the resolver still reads (127.1, 0x7f.1)
        if (!str_contains($host, '.') || in_array($host, self::LOCAL_NAMES, true)
            || preg_match('/(^|\\.)(0x[\da-f]*|\d+)$/', $host) === 1) {
            return false;
        }
        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return true;
    }

    private static function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $ipv4 = ip2long($address);

        // shared address space (100.64.0.0/10), which the filter does not count as private
        return $ipv4 === false || ($ipv4 & self::SHARED_MASK) !== self::SHARED_NETWORK;
    }

    private static function notPublic(): string
    {
        return 'loaderConfig: settings.url must name a public host; a person sets an internal or local '
            . 'address in the Data Importer editor.';
    }
}

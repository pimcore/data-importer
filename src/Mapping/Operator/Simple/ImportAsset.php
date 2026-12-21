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

namespace Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple;

use Pimcore\Bundle\DataImporterBundle\Mapping\WritesElementsInterface;
use Pimcore\Bundle\DataImporterBundle\PimcoreDataImporterBundle;
use Pimcore\Model\Asset;
use Pimcore\Model\Element\DuplicateFullPathException;
use Pimcore\Model\Element\Service;

/**
 * @internal
 */
class ImportAsset extends AbstractAssetOperator implements WritesElementsInterface
{
    use PreviewElementPermissionTrait;

    /**
     * @var string
     */
    protected $parentFolderPath;

    /**
     * @var bool
     */
    protected $useExisting;

    /**
     * @var bool
     */
    protected $overwriteExisting;

    /**
     * @var string
     */
    protected $pregMatch;

    public function setSettings(array $settings): void
    {
        $this->parentFolderPath = $settings['parentFolder'] ?? '/';
        $this->useExisting = $settings['useExisting'] ?? false;
        $this->overwriteExisting = $settings['overwriteExisting'] ?? false;
        $this->pregMatch = $settings['pregMatch'] ?? '';
    }

    /**
     * @param mixed $inputData
     * @param bool $dryRun
     *
     * @return array|false|mixed|null
     *
     * @throws DuplicateFullPathException
     */
    public function process($inputData, bool $dryRun = false)
    {
        $returnScalar = false;
        if (!is_array($inputData)) {
            $returnScalar = true;
            $inputData = [$inputData];
        }

        $assets = [];

        foreach ($inputData as $data) {
            $fileUrl = trim($data);

            if (empty($fileUrl)) {
                continue;
            }

            $filename = Service::getValidKey(basename($fileUrl), 'asset');

            if (!empty($this->pregMatch)) {
                $matches = [];
                preg_match($this->pregMatch, $filename, $matches);

                if ($matches !== []) {
                    // Remove the first element since it is the whole matched string
                    // and not the matched sub pattern
                    array_shift($matches);
                    $filename = implode('-', $matches);
                }
            }

            $asset = $this->findExistingAsset($filename);
            if ($asset !== null && !$this->isElementAllowedInPreview($asset, $dryRun)) {
                continue;
            }
            if ($this->overwriteExisting || $asset === null) {
                $options = [
                    'http' => [
                        'method' => 'GET',
                        'header' => 'User-Agent: pimcore-data-importer'
                    ]
                ];
                $context = stream_context_create($options);

                if (!$this->isHttpUrl($fileUrl)) {
                    $this->applicationLogger->error(
                        "Could not import asset data from `$fileUrl`: only http and https URLs are supported",
                        ['component' => PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . $this->configName]
                    );
                } elseif ($assetData = @file_get_contents($fileUrl, false, $context)) {
                    if ($asset === null) {
                        $parent = Asset\Service::createFolderByPath($this->parentFolderPath);
                        $filename = $this->getSafeFilename($this->parentFolderPath, $filename);

                        $data = [
                            'data' => $assetData,
                            'key' => $filename,
                            'filename' => $filename
                        ];
                        $asset = Asset::create($parent->getId(), $data, false);

                        if ($dryRun) {
                            $asset->correctPath();
                        } else {
                            $asset->save();
                        }
                    } elseif ($this->overwriteExisting && $asset->getData() !== $assetData) {
                        $asset->setData($assetData);

                        if ($dryRun) {
                            $asset->correctPath();
                        } else {
                            $asset->save();
                        }
                    }
                } else {
                    $this->applicationLogger->error("Could not import asset data from `$fileUrl` ", [
                        'component' => PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . $this->configName,
                    ]);
                }
            }

            if ($asset !== null) {
                $assets[] = $asset;
            }
        }

        if ($returnScalar) {
            if (!empty($assets)) {
                return reset($assets);
            }

            return null;
        } else {
            return $assets;
        }
    }

    /**
     * The value comes from the import data, so it must not reach PHP's other stream
     * wrappers: a local path, file://, php:// or phar:// would copy a file of this
     * server into an asset. PHP picks the wrapper by the part before "://", so the
     * same prefix check decides which wrapper file_get_contents() uses.
     */
    private function findExistingAsset(string $filename): ?Asset
    {
        if (!$this->useExisting) {
            return null;
        }

        $asset = Asset::getByPath($this->parentFolderPath . '/' . $filename);

        return $asset instanceof Asset ? $asset : null;
    }

    private function isHttpUrl(string $url): bool
    {
        return preg_match('~^https?://~i', $url) === 1;
    }

    /**
     * @param string $targetPath
     * @param string $filename
     *
     * @return string
     */
    protected function getSafeFilename($targetPath, $filename)
    {
        $pathinfo = pathinfo($filename);
        $originalFilename = $pathinfo['filename'];
        $originalFileextension = empty($pathinfo['extension']) ? '' : '.' . $pathinfo['extension'];
        $count = 1;

        if ($targetPath === '/') {
            $targetPath = '';
        }

        while (true) {
            if (Asset\Service::pathExists($targetPath . '/' . $filename)) {
                $filename = $originalFilename . '_' . $count . $originalFileextension;
                $count++;
            } else {
                return $filename;
            }
        }
    }
}

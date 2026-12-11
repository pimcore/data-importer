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

namespace Pimcore\Bundle\DataImporterBundle\Service\Studio;

use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\StoredCheck;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckRowsResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckStartResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckStatusResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckSummaryResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The check of an uploaded file in the background, and its result, for the user who uploaded the file only.
 *
 * @internal
 */
interface AdHocImportCheckServiceInterface
{
    /**
     * Starts checking the file as an execution engine job run, as the current user; a check of the file still going
     * is cancelled, and what it finds is dropped.
     *
     * @throws NotFoundHttpException if the user has no such file, or the folder or configuration is not found
     * @throws ForbiddenException if the user may not import into the folders or create objects of the class
     * @throws InvalidArgumentException if the match or the configuration cannot be used
     */
    public function start(string $fileId, AdHocImportDryRunParameters $parameters): AdHocImportCheckStartResponse;

    /**
     * @throws NotFoundHttpException if the user has no check of such a file
     */
    public function status(string $fileId): AdHocImportCheckStatusResponse;

    /**
     * A page of the rows of the file's finished check.
     *
     * @throws NotFoundHttpException if the user has no finished check of such a file
     */
    public function rows(string $fileId, bool $errorsOnly, int $page, int $pageSize): AdHocImportCheckRowsResponse;

    /**
     * @throws NotFoundHttpException if the user has no finished check of such a file
     */
    public function summary(string $fileId): AdHocImportCheckSummaryResponse;

    /**
     * The file's finished check a run starts from: only one made with the same settings, configuration and file. The
     * user's rights are checked again.
     *
     * @throws NotFoundHttpException if the user has no such file, or the folder or configuration is not found
     * @throws ForbiddenException if the user may not import into the folders or create objects of the class
     * @throws InvalidArgumentException for an unknown error mode, or if no such check is finished
     */
    public function forRun(
        User $user,
        string $fileId,
        AdHocImportDryRunParameters $settings,
        string $errorMode
    ): StoredCheck;
}

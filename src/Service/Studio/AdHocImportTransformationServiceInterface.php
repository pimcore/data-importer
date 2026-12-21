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

use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportLoadByFieldResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportStoredValuesParameters;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportStoredValuesResponse;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportTransformationParameters;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportTransformationResponse;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @internal
 */
interface AdHocImportTransformationServiceInterface
{
    /**
     * The transformations of one column run on its values in the first rows, converted to the field's type.
     *
     * @throws ForbiddenException if the user may not create objects of that class
     * @throws NotFoundHttpException if the user has no such file, or the file no such column or the class no such field
     * @throws InvalidArgumentException for a transformation the ad hoc import does not offer
     */
    public function previewTransformations(
        string $fileId,
        AdHocImportTransformationParameters $parameters
    ): AdHocImportTransformationResponse;

    /**
     * What each mapped column's first values are stored as: its transformations and the conversion, in one answer.
     *
     * @throws ForbiddenException if the user may not create objects of that class
     * @throws NotFoundHttpException if the user has no such file, or the file a column or the class a field asked for
     * @throws InvalidArgumentException for a transformation the ad hoc import does not offer
     */
    public function previewStoredValues(
        string $fileId,
        AdHocImportStoredValuesParameters $parameters
    ): AdHocImportStoredValuesResponse;

    /**
     * What a column going into the field can find a data object by: the classes the field takes, with the fields of
     * each an object can be found by, and the languages of a localized one.
     *
     * @throws ForbiddenException if the user may not create objects of that class
     * @throws NotFoundHttpException if the mapping offers no such field
     */
    public function loadByFieldOptions(string $classId, string $field): AdHocImportLoadByFieldResponse;
}

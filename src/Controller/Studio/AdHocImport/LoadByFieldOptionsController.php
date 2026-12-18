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

namespace Pimcore\Bundle\DataImporterBundle\Controller\Studio\AdHocImport;

use OpenApi\Attributes\Get;
use OpenApi\Attributes\JsonContent;
use Pimcore\Bundle\DataImporterBundle\OpenApi\Config\Prefix;
use Pimcore\Bundle\DataImporterBundle\OpenApi\Config\Tags;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportLoadByFieldResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportTransformationServiceInterface;
use Pimcore\Bundle\DataImporterBundle\Utils\Constants\PermissionConstants;
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Query\TextFieldParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\DefaultResponses;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\SuccessResponse;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * What a column going into a relation field can find a data object by, for users of the ad hoc import without any
 * Data Hub right.
 *
 * @internal
 */
final class LoadByFieldOptionsController extends AbstractApiController
{
    private const string ROUTE = '/ad-hoc-import/load-by-field';

    public function __construct(
        SerializerInterface $serializer,
        private readonly AdHocImportTransformationServiceInterface $transformationService
    ) {
        parent::__construct($serializer);
    }

    #[Route(
        path: self::ROUTE,
        name: 'pimcore_studio_api_data_importer_ad_hoc_import_load_by_field_options',
        methods: ['GET']
    )]
    #[Get(
        path: Prefix::BUNDLE . self::ROUTE,
        operationId: 'bundle_data_importer_ad_hoc_import_load_by_field_options',
        description: 'bundle_data_importer_ad_hoc_import_load_by_field_options_description',
        summary: 'bundle_data_importer_ad_hoc_import_load_by_field_options_summary',
        tags: [Tags::DataImporter->value]
    )]
    #[TextFieldParameter(
        name: 'classId',
        description: 'The ID of the data object class imported into',
        required: true,
        example: 'Car'
    )]
    #[TextFieldParameter(
        name: 'field',
        description: 'The relation field the column goes into',
        required: true,
        example: 'manufacturer'
    )]
    #[SuccessResponse(
        description: 'bundle_data_importer_ad_hoc_import_load_by_field_options_success_response',
        content: new JsonContent(ref: AdHocImportLoadByFieldResponse::class)
    )]
    #[IsGranted(PermissionConstants::PLUGIN_DATA_IMPORTER_AD_HOC_IMPORT)]
    #[DefaultResponses([
        HttpResponseCodes::UNAUTHORIZED,
        HttpResponseCodes::FORBIDDEN,
        HttpResponseCodes::NOT_FOUND,
    ])]
    public function loadByFieldOptions(
        #[MapQueryParameter] string $classId,
        #[MapQueryParameter] string $field,
    ): JsonResponse {
        return $this->jsonResponse($this->transformationService->loadByFieldOptions($classId, $field));
    }
}

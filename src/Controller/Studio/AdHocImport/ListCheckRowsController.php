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
use OpenApi\Attributes\Schema;
use Pimcore\Bundle\DataImporterBundle\OpenApi\Config\Prefix;
use Pimcore\Bundle\DataImporterBundle\OpenApi\Config\Tags;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportCheckRowsResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportCheckServiceInterface;
use Pimcore\Bundle\DataImporterBundle\Utils\Constants\PermissionConstants;
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Path\IdParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Query\BoolParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Parameter\Query\IntParameter;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\DefaultResponses;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Attribute\Response\SuccessResponse;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * The rows of the finished check of a file, a page at a time.
 *
 * @internal
 */
final class ListCheckRowsController extends AbstractApiController
{
    private const string ROUTE = '/ad-hoc-import/file/{fileId}/check/rows';

    public function __construct(
        SerializerInterface $serializer,
        private readonly AdHocImportCheckServiceInterface $checkService
    ) {
        parent::__construct($serializer);
    }

    #[Route(
        path: self::ROUTE,
        name: 'pimcore_studio_api_data_importer_ad_hoc_import_list_check_rows',
        methods: ['GET']
    )]
    #[Get(
        path: Prefix::BUNDLE . self::ROUTE,
        operationId: 'bundle_data_importer_ad_hoc_import_list_check_rows',
        description: 'bundle_data_importer_ad_hoc_import_list_check_rows_description',
        summary: 'bundle_data_importer_ad_hoc_import_list_check_rows_summary',
        tags: [Tags::DataImporter->value]
    )]
    #[IdParameter(
        type: 'file',
        schema: new Schema(type: 'string'),
        name: 'fileId',
    )]
    #[BoolParameter(
        name: 'errorsOnly',
        description: 'Only the rows with an error or a value that cannot be imported',
        required: false,
        example: false
    )]
    #[IntParameter(name: 'page', description: 'Page, from 1', required: false, example: 1)]
    #[IntParameter(name: 'pageSize', description: 'Rows per page, at most 500', required: false, example: 100)]
    #[SuccessResponse(
        description: 'bundle_data_importer_ad_hoc_import_list_check_rows_success_response',
        content: new JsonContent(ref: AdHocImportCheckRowsResponse::class)
    )]
    #[IsGranted(PermissionConstants::PLUGIN_DATA_IMPORTER_AD_HOC_IMPORT)]
    #[DefaultResponses([
        HttpResponseCodes::UNAUTHORIZED,
        HttpResponseCodes::NOT_FOUND,
        HttpResponseCodes::FORBIDDEN,
    ])]
    public function listCheckRows(
        string $fileId,
        #[MapQueryParameter] bool $errorsOnly = false,
        #[MapQueryParameter] int $page = 1,
        #[MapQueryParameter] int $pageSize = 100,
    ): JsonResponse {
        return $this->jsonResponse($this->checkService->rows($fileId, $errorsOnly, $page, $pageSize));
    }
}

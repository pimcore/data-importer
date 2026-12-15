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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\Controller\Studio\AdHocImport\DownloadSkippedRowsController;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportDryRunServiceInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Serializer\SerializerInterface;

class AdHocImportDryRunControllersTest extends Unit
{
    public function testTheSkippedRowsAreStreamedAsACsvAttachment(): void
    {
        $service = $this->createMock(AdHocImportDryRunServiceInterface::class);
        $service->expects($this->once())->method('skippedRows')
            ->with('file-1', AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES)
            ->willReturn([['row', 'sku', 'error'], [4, 'SKU-1', 'no "match"']]);

        $response = (new DownloadSkippedRowsController($this->createStub(SerializerInterface::class), $service))
            ->downloadSkippedRows('file-1', AdHocImportDryRunServiceInterface::WITHOUT_INVALID_VALUES);
        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            "\xEF\xBB\xBFrow,sku,error\n4,SKU-1,\"no \"\"match\"\"\"\n",
            $content,
            'marked as UTF-8 once'
        );
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=skipped-rows.csv', $response->headers->get('Content-Disposition'));
    }

    public function testAFileWithoutAFinishedCheckIsNotFoundBeforeTheAnswerStarts(): void
    {
        $service = $this->createStub(AdHocImportDryRunServiceInterface::class);
        $service->method('skippedRows')->willThrowException(new NotFoundHttpException('none'));

        $this->expectException(NotFoundHttpException::class);
        (new DownloadSkippedRowsController($this->createStub(SerializerInterface::class), $service))
            ->downloadSkippedRows('file-1', AdHocImportDryRunServiceInterface::SKIP_ROWS);
    }
}

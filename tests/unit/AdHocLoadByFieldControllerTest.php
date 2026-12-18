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
use Pimcore\Bundle\DataImporterBundle\Controller\Studio\AdHocImport\LoadByFieldOptionsController;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportLoadByFieldResponse;
use Pimcore\Bundle\DataImporterBundle\Service\Studio\AdHocImportTransformationServiceInterface;
use Symfony\Component\Serializer\SerializerInterface;

class AdHocLoadByFieldControllerTest extends Unit
{
    private const ANSWER = '{"answer":true}';

    public function testWhatAnObjectCanBeFoundByIsAskedForTheClassAndTheField(): void
    {
        $answer = new AdHocImportLoadByFieldResponse([], ['en']);

        $service = $this->createMock(AdHocImportTransformationServiceInterface::class);
        $service->expects($this->once())->method('loadByFieldOptions')->with('CAR', 'manufacturer')
            ->willReturn($answer);
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->method('serialize')->with($answer, 'json')->willReturn(self::ANSWER);

        $response = (new LoadByFieldOptionsController($serializer, $service))
            ->loadByFieldOptions('CAR', 'manufacturer');

        $this->assertSame(self::ANSWER, $response->getContent());
    }
}

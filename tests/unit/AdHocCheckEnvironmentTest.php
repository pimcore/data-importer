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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\ActingUser;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckFingerprint;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Check\CheckHandler;
use Pimcore\Bundle\DataImporterBundle\Exception\InvalidInputException;
use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/**
 * What a worker takes over from the request that started the check: what the check goes by, and its user.
 */
final class AdHocCheckEnvironmentTest extends Unit
{
    private const string FILE_ID = '123e4567-e89b-12d3-a456-426614174000';

    public function testTheFingerprintTellsSettingsApartButNotTheOrderOfTheirKeys(): void
    {
        $parameters = ['folderId' => 3, 'columns' => [['a' => 1, 'b' => 2]]];
        $one = CheckFingerprint::of(7, 'file', $parameters, null, 100);

        $this->assertSame(
            $one,
            CheckFingerprint::of(7, 'file', ['columns' => [['b' => 2, 'a' => 1]], 'folderId' => 3], null, 100)
        );
        $this->assertNotSame($one, CheckFingerprint::of(8, 'file', $parameters, null, 100));
        $this->assertNotSame(
            $one,
            CheckFingerprint::of(7, 'file', ['folderId' => 3, 'columns' => [['b' => 2], ['a' => 1]]], null, 100),
            'the columns are a list'
        );
        $this->assertNotSame($one, CheckFingerprint::of(7, 'file', $parameters, ['mapping' => []], 100));
        $this->assertNotSame($one, CheckFingerprint::of(7, 'file', $parameters, null, 101), 'the class changed');
    }

    public function testTheWorkersFingerprintFromTheJobEnvironmentIsTheRequests(): void
    {
        $parameters = new AdHocImportDryRunParameters(
            folderId: 3,
            classId: 'PROD',
            matchBy: AdHocImportDryRunParameters::MATCH_BY_FIELD,
            matchColumn: 'sku',
            matchField: 'name',
            matchLanguage: 'en',
            newObjectsFolder: '/Products/New',
            columns: [['column' => 'name', 'field' => 'name', 'transformationPipeline' => [['type' => 'trim']]]],
            configurationColumns: ['0' => 'sku', 'b' => 'name'],
            delimiter: ';',
            hasHeaderRow: false
        );
        // the engine keeps the environment as JSON
        $environment = json_decode(
            json_encode([CheckHandler::ENV_PARAMETERS => $parameters->toArray()], JSON_THROW_ON_ERROR),
            true
        );
        $inWorker = AdHocImportDryRunParameters::fromArray($environment[CheckHandler::ENV_PARAMETERS]);

        $this->assertSame(
            CheckFingerprint::of(7, self::FILE_ID, $parameters->toArray(), null, 100),
            CheckFingerprint::of(7, self::FILE_ID, $inWorker->toArray(), null, 100)
        );
    }

    public function testTheTokenBeforeIsBackAlsoWhenTheWorkFails(): void
    {
        $tokens = new TokenStorage();
        $before = new NullToken();
        $tokens->setToken($before);
        $seen = null;

        try {
            (new ActingUser($tokens))->run(AdHocRunFixtures::user(), static function () use ($tokens, &$seen): never {
                $seen = $tokens->getToken()?->getUserIdentifier();

                throw new InvalidInputException('the file went away');
            });
        } catch (InvalidInputException $exception) {
            $this->assertSame('the file went away', $exception->getMessage());
        }

        $this->assertSame('run-user', $seen);
        $this->assertSame($before, $tokens->getToken());
    }
}

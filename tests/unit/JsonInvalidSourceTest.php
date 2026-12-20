<?php declare(strict_types=1);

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
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\DeltaChecker\DeltaChecker;
use Pimcore\Bundle\DataImporterBundle\DataSource\Interpreter\JsonFileInterpreter;
use Pimcore\Bundle\DataImporterBundle\Queue\QueueService;
use Psr\Log\NullLogger;

/**
 * A JSON source the import cannot read records from (malformed JSON, a JSON scalar, a path that selects no array)
 * is refused by fileValid() like a malformed XML or CSV file, on the full-load path that JMESPath expressions such
 * as `[*]` or filters take. Before, json_decode() and the JMESPath result were returned unchecked from methods
 * declared `array`, so a TypeError was thrown before the source file was cleaned up and the preview failed.
 */
class JsonInvalidSourceTest extends Unit
{
    use StubbedImportKernelTrait;

    private const LOG_SYNTAX_ERROR = 'Reading file ERROR: Syntax error';

    private const LOG_NOT_AN_ARRAY = 'Reading file ERROR: The JSON document is not an array or object.';

    private array $tempFiles = [];

    protected function _after(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        (new \ReflectionProperty(\Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
    }

    private function createInterpreter(string $jmesPath): JsonFileInterpreter
    {
        $interpreter = new JsonFileInterpreter(
            (new \ReflectionClass(DeltaChecker::class))->newInstanceWithoutConstructor(), // NOSONAR
            new QueueService(),
            $this->createApplicationLogger()
        );
        $interpreter->setLogger(new NullLogger());
        $interpreter->setConfigName(self::CONFIG_NAME);
        $interpreter->setSettings(['path' => $jmesPath]);

        return $interpreter;
    }

    private function writeJson(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'di_json_');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @return array<string, array{string, string, string}> path, file content, expected log message
     */
    private static function invalidSourceProvider(): array
    {
        return [
            'malformed JSON' => ['[*]', '[{"sku":"A1",', self::LOG_SYNTAX_ERROR],
            'empty file' => ['[*]', '', self::LOG_SYNTAX_ERROR],
            'JSON string' => ['[*]', '"not a list"', self::LOG_NOT_AN_ARRAY],
            'JSON null' => ['[*]', 'null', self::LOG_NOT_AN_ARRAY],
            'JSON number' => ['[*]', '5', self::LOG_NOT_AN_ARRAY],
            'path selects a missing key' => [
                'items[*]',
                '{"error":"rate limited"}',
                'Reading file ERROR: The JMESPath expression `items[*]` does not select an array.',
            ],
            'path selects a scalar' => [
                "[?sku=='A1'] | [0].sku",
                '[{"sku":"A1"}]',
                "Reading file ERROR: The JMESPath expression `[?sku=='A1'] | [0].sku` does not select an array.",
            ],
        ];
    }

    public function testInvalidSourceIsRefusedByFileValid(): void
    {
        foreach (self::invalidSourceProvider() as $case => [$jmesPath, $content, $expectedLog]) {
            $this->loggedErrors = [];
            $interpreter = $this->createInterpreter($jmesPath);

            $this->assertFalse($interpreter->fileValid($this->writeJson($content)), $case);
            $this->assertCount(1, $this->loggedErrors, $case);
            $this->assertSame($expectedLog, $this->loggedErrors[0][0], $case);
            $this->assertSame(self::COMPONENT, $this->loggedErrors[0][1]['component'], $case);
        }
    }

    public function testInvalidSourceGivesEmptyPreview(): void
    {
        foreach (self::invalidSourceProvider() as $case => [$jmesPath, $content]) {
            $preview = $this->createInterpreter($jmesPath)->previewData($this->writeJson($content));

            $this->assertSame([], $preview->getDataPreview(), $case);
        }
    }

    /**
     * @return array<string, array{string, string, array}> path, file content, rows read
     */
    private static function validSourceProvider(): array
    {
        return [
            'list, path [*]' => ['[*]', '[{"sku":"A1"},{"sku":"B2"}]', [['sku' => 'A1'], ['sku' => 'B2']]],
            'empty list, path [*]' => ['[*]', '[]', []],
            'nested list, filter' => ["items[?sku=='B2']", '{"items":[{"sku":"A1"},{"sku":"B2"}]}', [['sku' => 'B2']]],
            'object projection' => ['*', '{"a":{"sku":"A1"},"b":{"sku":"B2"}}', [['sku' => 'A1'], ['sku' => 'B2']]],
            'with byte order mark' => ['[*]', "\xEF\xBB\xBF" . '[{"sku":"A1"}]', [['sku' => 'A1']]],
        ];
    }

    public function testValidSourceIsStillRead(): void
    {
        foreach (self::validSourceProvider() as $case => [$jmesPath, $content, $expectedRows]) {
            $interpreter = $this->createInterpreter($jmesPath);
            $path = $this->writeJson($content);

            $this->assertTrue($interpreter->fileValid($path), $case);
            $this->assertSame([], $this->loggedErrors, $case);
            $rows = (new \ReflectionMethod($interpreter, 'loadData'))->invoke($interpreter, $path);
            $this->assertSame($expectedRows, $rows, $case);
        }
    }
}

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

namespace Pimcore\Bundle\DataImporterBundle\Tests\unit\ClassificationStore;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfiguration;
use Pimcore\Bundle\DataImporterBundle\Mapping\MappingConfigurationFactory;
use Pimcore\Bundle\DataImporterBundle\Mapping\Type\TransformationDataTypeService;
use Pimcore\Bundle\DataImporterBundle\Tests\Fixture\ClassificationStoreFixture;
use Pimcore\Element\MarshallerService;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Classificationstore as ClassificationstoreModel;
use Pimcore\Model\DataObject\Classificationstore\KeyTypeSupport;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Normalizer\NormalizerInterface;
use Pimcore\Tests\Support\Util\TestHelper;
use Pimcore\Tool;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * The importer-side round trip of one classification store key value, over every key type a key can
 * currently hold, both classification store data targets and a localized as well as a
 * non-localized classification store field.
 *
 * The verdict table is written to `tests/_output` and summarised in the audit document committed
 * next to this test, which also states what this is not evidence of.
 */
class ClassificationStoreRoundTripAuditTest extends Unit
{
    private const STORE = 'diAuditStore';

    private const GROUP = 'diAuditGroup';

    private const CLASS_NAME = 'DiCsAuditClass';

    private const KEY_PREFIX = 'diAudit_';

    private const ENGINE_DOCUMENT = 'document';

    private const ENGINE_EAV = 'eav';

    private const TARGET_SINGLE_KEY = 'classificationstore';

    private const TARGET_BATCH = 'classificationstoreBatch';

    private const VERDICT_SURVIVED = 'survived';

    private const VERDICT_DIFFERED = 'differed';

    private const VERDICT_UNREACHABLE = 'not reachable';

    private const MARSHALLER_FORMAT = 'classificationstore';

    private const FIELD_VARIANTS = [
        ClassificationStoreFixture::FIELD_NON_LOCALIZED,
        ClassificationStoreFixture::FIELD_LOCALIZED,
    ];

    private const TARGETS = [self::TARGET_SINGLE_KEY, self::TARGET_BATCH];

    /**
     * The value reached the target as the source carries it.
     */
    private const PASS_EMPTY_PIPELINE = 'empty-pipeline';

    /**
     * The value reached the target out of a factory operator, which is the other half of what a real
     * mapping entry does.
     */
    private const PASS_OPERATOR = 'operator-produced';

    /**
     * The factory operator this bundle ships for a transformation result type. A key type is covered by
     * the operator pass when it is one of the pimcore types that result type names, which is asked of
     * `TransformationDataTypeService` at runtime rather than listed here - so a key type core adds is
     * covered by the mapping it lands in and not by an edit here. Where a key type is named by more than
     * one result type, the first of these wins, so that one triple carries one operator pass.
     *
     * The two quantity value operators carry the `static` unit source, which is the only one a source of
     * ONE column can carry at all: `QuantityValue::evaluateReturnType()` refuses every input type but
     * `array` unless the unit source is static, and a single source column is `default`
     * (`ImportProcessingService::evaluateTransformationResultDataType()`). It is also the only one that
     * reads a one-column probe: `id` and `abbr` take the pair out of an array, and
     * `QuantityValueUnitSourceTrait::extractValueAndUnitId()` answers `[null, null]` for a scalar -
     * out of which `Operator\Factory\InputQuantityValue::process()` still builds an `InputQuantityValue`
     * that holds nothing, where its sibling returns null (`Operator\Factory\QuantityValue.php:35-38`).
     * A key holding that object holds no value by `AbstractQuantityValue::isEmpty()`, the rule `Direct`
     * and both targets ask, so the overwrite assertions below would hold an object against the empty key
     * the import leaves. See item 7 of the audit document.
     *
     * @var array<string, array{type: string, settings: array<string, mixed>}>
     */
    private const OPERATORS_BY_RESULT_TYPE = [
        TransformationDataTypeService::NUMERIC => ['type' => 'numeric', 'settings' => []],
        TransformationDataTypeService::DATE => ['type' => 'date', 'settings' => ['format' => 'Y-m-d']],
        TransformationDataTypeService::QUANTITY_VALUE => [
            'type' => 'quantityValue',
            'settings' => ['unitSourceSelect' => 'static'],
        ],
        TransformationDataTypeService::INPUT_QUANTITY_VALUE => [
            'type' => 'inputQuantityValue',
            'settings' => ['unitSourceSelect' => 'static'],
        ],
        TransformationDataTypeService::RGBA_COLOR => ['type' => 'asColor', 'settings' => []],
        TransformationDataTypeService::COUNTRY_ARRAY => ['type' => 'asCountries', 'settings' => []],
        TransformationDataTypeService::DEFAULT_ARRAY => ['type' => 'asArray', 'settings' => []],
        TransformationDataTypeService::BOOLEAN => ['type' => 'boolean', 'settings' => []],
    ];

    /**
     * The source value of the second import the overwrite assertions make: empty, so that a performed
     * write is told from a skipped one by the stored value alone, whatever type the key holds. It is
     * also the empty cell the operator pass of the source option is asked to produce a value out of.
     */
    private const OVERWRITE_PROBE = '';

    /**
     * The four write settings the overwrite assertions set. Each option decides only for an entry that
     * carries its own marker, so a pair that sets a value without one would assert nothing.
     */
    private const SOURCE_MARKER = 'writeIfSourceIsEmptyConfigured';

    private const SOURCE_SETTING = 'writeIfSourceIsEmpty';

    private const TARGET_MARKER = 'writeIfTargetIsNotEmptyConfigured';

    private const TARGET_SETTING = 'writeIfTargetIsNotEmpty';

    /**
     * The headings the audit document has to carry. Content quality is a review matter; that these
     * sections exist at all is not.
     */
    private const REQUIRED_SECTIONS = [
        '## What this is evidence of, and what it is not',
        '## Key types under audit',
        '## Verdict table',
        '## What counts as empty',
        '## Divergence from Direct',
        '## Two entries that look alike',
        '## Documentation check',
        '## Items for the follow-up ticket',
    ];

    private const FOLLOW_UP_MARKER = '**For the follow-up ticket:**';

    private const PROBE_NUMBER = '12';

    /**
     * One plausible source value per key type, as a source file would carry it. Anything not named
     * here is probed with a plain string.
     *
     * @var array<string, mixed>
     */
    private const PROBES = [
        'booleanSelect' => 1,
        'checkbox' => true,
        'country' => 'AT',
        'countrymultiselect' => ['AT', 'DE'],
        'date' => '2021-07-22',
        'datetime' => '2021-07-22 10:00:00',
        'email' => 'audit@example.com',
        'gender' => 'male',
        'inputQuantityValue' => self::PROBE_NUMBER,
        'language' => 'en',
        'languagemultiselect' => ['en', 'de'],
        'multiselect' => ['one', 'two'],
        'numeric' => 42,
        'quantityValue' => self::PROBE_NUMBER,
        'quantityValueRange' => self::PROBE_NUMBER,
        'rgbaColor' => '#ff0000',
        'slider' => 7,
        'table' => [['a', 'b']],
        'textarea' => "line1\nline2",
        'time' => '10:00',
        'wysiwyg' => '<p>audit</p>',
    ];

    private const PROBE_DEFAULT = 'audit';

    /**
     * @var \Pimcore\Bundle\DataImporterBundle\Tests\UnitTester
     */
    protected $tester;

    private int $groupId;

    /**
     * @var array<string, int> fieldtype => key id
     */
    private array $keyIds = [];

    /**
     * @var array<string, class-string<Data>>|null
     */
    private ?array $acceptedKeyTypes = null;

    /**
     * The operator pass of each key type asked about, held for the run.
     *
     * @var array<string, array<int, array{type: string, settings: array<string, mixed>}>|null>
     */
    private array $operatorPipelines = [];

    private string $language;

    protected function _before(): void
    {
        $languages = Tool::getValidLanguages();
        $this->language = (string)(reset($languages) ?: 'en');

        $fixture = new ClassificationStoreFixture();
        // every audited type is declared on an engine that offers all of them, the store moved after
        $store = $fixture->store(self::STORE, self::ENGINE_DOCUMENT);
        $fixture->flipEngine($store, self::ENGINE_DOCUMENT);
        $group = $fixture->group($store->getId(), self::GROUP);
        $this->groupId = $group->getId();

        $sorter = 1;
        foreach ($this->acceptedKeyTypes() as $type => $className) {
            $key = $fixture->key(
                $store->getId(),
                self::KEY_PREFIX . $type,
                $type,
                $this->fieldDefinition($type, $className)
            );
            $fixture->relate($group->getId(), $key->getId(), $sorter++);
            $this->keyIds[$type] = $key->getId();
        }

        $fixture->flipEngine($store, self::ENGINE_EAV);
        $fixture->classDefinition(self::CLASS_NAME, $store->getId());
    }

    protected function _after(): void
    {
        TestHelper::cleanUp();
    }

    public function testTheDerivedKeyTypeSetMatchesTheAuditDocument(): void
    {
        $derived = array_keys($this->acceptedKeyTypes());
        sort($derived);

        static::assertSame(
            $this->documentedKeyTypes(),
            $derived,
            'The key types core accepts have changed. Update the list in the audit document, '
            . 'and re-run the audit so its verdict table covers them.'
        );
    }

    public function testTheAuditDocumentCarriesEverySectionItHasTo(): void
    {
        $document = $this->auditDocument();

        foreach (self::REQUIRED_SECTIONS as $section) {
            static::assertStringContainsString($section, $document, 'missing audit section');
        }
    }

    /**
     * Every numbered item of the follow-up list either names the change that fixed it or states why
     * it is not fixed, so that the document cannot drift away from what shipped.
     */
    public function testEveryFollowUpItemCarriesItsResolution(): void
    {
        $document = $this->auditDocument();
        $list = substr($document, (int)strpos($document, self::FOLLOW_UP_MARKER) + strlen(self::FOLLOW_UP_MARKER));
        $items = preg_split('/^(?=\d+\. )/m', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $items = array_values(array_filter(
            $items,
            static fn (string $item): bool => preg_match('/^\d+\. /', $item) === 1
        ));

        static::assertCount(5, $items, 'the follow-up list is items 3 to 7');
        foreach ($items as $item) {
            static::assertMatchesRegularExpression(
                '/\*\*(Resolved here|Not fixed here):\*\*/',
                $item,
                'unclassified: ' . substr($item, 0, 60)
            );
        }
    }

    /**
     * The key types the importer acts on are the ones core derives, whatever core ships: the audit's
     * own acceptance rule and `KeyTypeSupport` agree over every field type core carries.
     */
    public function testTheTypeSetTheBundleActsOnIsTheOneCoreDerives(): void
    {
        /** @var KeyTypeSupport $support */
        $support = $this->tester->grabService(KeyTypeSupport::class);
        $directory = dirname((string)(new ReflectionClass(Data::class))->getFileName()) . '/Data';

        $held = [];
        foreach ((array)glob($directory . '/*.php') as $file) {
            $type = $this->keyTypeOf(Data::class . '\\' . basename((string)$file, '.php'));
            if ($type !== null && $support->isHeldInValueColumns($type)) {
                $held[] = $type;
            }
        }

        sort($held);
        static::assertSame(array_keys($this->acceptedKeyTypes()), $held);
    }

    public function testNoSourceFileEnumeratesKeyTypeNamesForThisPurpose(): void
    {
        $files = [
            ...(array)glob(dirname(__DIR__, 3) . '/src/Mapping/DataTarget/Classificationstore*.php'),
            dirname(__DIR__, 3) . '/src/Mapping/Type/ClassificationStoreDataTypeService.php',
            dirname(__DIR__, 3) . '/src/Mapping/Type/ClassificationStoreEngineSupport.php',
        ];

        foreach ($files as $file) {
            static::assertDoesNotMatchRegularExpression(
                '/[\'"](geopoint|geobounds|geopolygon|geopolyline|hotspotimage'
                . '|imageGallery|date|datetime|image)[\'"]/i',
                (string)file_get_contents((string)$file),
                basename((string)$file) . ' lists key types'
            );
        }
    }

    /**
     * Asserted against the table the run actually emitted, and over the key types the acceptance
     * rule derives rather than the ones this test managed to create: a key type that never got a
     * key config, or a row the writer dropped, fails here instead of leaving the table short of
     * what it claims to cover.
     */
    public function testEveryKeyTypeHasAVerdictForEveryFieldVariantAndTarget(): void
    {
        $table = $this->writeVerdictTable($this->runRoundTrips());

        $expected = [];
        foreach (array_keys($this->acceptedKeyTypes()) as $type) {
            foreach (self::FIELD_VARIANTS as $field) {
                foreach (self::TARGETS as $target) {
                    foreach ($this->passesOf($type) as $pass) {
                        $expected[] = $type . ' / ' . $this->variantLabel($field) . ' / ' . $target . ' / ' . $pass;
                    }
                }
            }
        }

        sort($expected);

        static::assertSame($expected, $this->rowsOf($table));
    }

    /**
     * AC9. With an operator-produced value held by the key, the two positions of
     * `writeIfTargetIsNotEmpty` have to decide differently and keep deciding that way: off leaves the
     * value the operator produced, on writes over it. Asserted over every covered (key type, target)
     * pair whose operator-produced value reaches the key at all; a pair the audit cannot tell apart is
     * named in the skipped list rather than counted as agreement.
     */
    public function testEachOverwriteOptionDecidesTheSameWayForAnOperatorProducedValue(): void
    {
        $field = ClassificationStoreFixture::FIELD_NON_LOCALIZED;
        $asserted = [];

        foreach (array_keys($this->keyIds) as $type) {
            if ($this->operatorPipeline($type) === null) {
                continue;
            }

            foreach (self::TARGETS as $target) {
                $outcome = $this->overwriteOutcome($type, $field, $target);
                if ($outcome === null) {
                    continue;
                }

                $where = $type . ' / ' . $target;
                static::assertEquals($outcome['held'], $outcome['kept'], 'disabled must skip the write: ' . $where);
                static::assertNotEquals($outcome['held'], $outcome['written'], 'enabled must write: ' . $where);
                $asserted[] = $where;
            }
        }

        static::assertNotEmpty(
            $asserted,
            'no operator-produced value reached a key, so this test asserted nothing about either option'
        );
    }

    /**
     * AC9. The same assertion for the other overwrite option, over a value the OPERATOR produced empty:
     * with the key holding what the operator produces for a filled cell, `writeIfSourceIsEmpty` off
     * drops that empty value and leaves the key as it was, on writes it over the key. A pair whose
     * operator produces nothing empty out of an empty cell - the case the option exists for cannot be
     * driven there - and a pair whose two imports cannot be told apart are named rather than asserted.
     */
    public function testEachOverwriteOptionDecidesTheSameWayForAnOperatorProducedEmptyValue(): void
    {
        $field = ClassificationStoreFixture::FIELD_NON_LOCALIZED;
        $asserted = [];
        $undrivable = [];

        foreach (array_keys($this->keyIds) as $type) {
            if ($this->operatorPipeline($type) === null) {
                continue;
            }

            foreach (self::TARGETS as $target) {
                $where = $type . ' / ' . $target;
                $outcome = $this->sourceEmptyOutcome($type, $field, $target);
                if ($outcome === null) {
                    $undrivable[] = $where;

                    continue;
                }

                static::assertEquals($outcome['held'], $outcome['kept'], 'disabled must drop the write: ' . $where);
                static::assertNotEquals($outcome['held'], $outcome['written'], 'enabled must write: ' . $where);
                $asserted[] = $where;
            }
        }

        static::assertNotEmpty(
            $asserted,
            'no operator produced an empty value for any key type, so this test asserted nothing about '
            . 'the source option. Not driven: ' . implode(', ', $undrivable)
        );
    }

    /**
     * What each position of `writeIfTargetIsNotEmpty` leaves in the key, over an operator-produced value
     * the key already holds, and null where this triple carries nothing to compare: the operator-produced
     * value did not reach the key, or the second import writes that same value back, which tells a
     * skipped write from a performed one not at all.
     *
     * @return array{held: mixed, kept: mixed, written: mixed}|null
     */
    private function overwriteOutcome(string $type, string $field, string $target): ?array
    {
        $held = $this->operatorProducedValue($type, $field, $target);
        if ($held === null || $held === '' || $held === []) {
            return null;
        }

        $decided = [
            self::SOURCE_MARKER => true,
            self::SOURCE_SETTING => true,
            self::TARGET_MARKER => true,
        ];

        $written = $this->importOverHeld(
            $type,
            $field,
            $target,
            $held,
            self::OVERWRITE_PROBE,
            $decided + [self::TARGET_SETTING => true]
        );
        if ($written == $held) {
            return null;
        }

        return [
            'held' => $held,
            'kept' => $this->importOverHeld(
                $type,
                $field,
                $target,
                $held,
                self::OVERWRITE_PROBE,
                $decided + [self::TARGET_SETTING => false]
            ),
            'written' => $written,
        ];
    }

    /**
     * The same for `writeIfSourceIsEmpty`, over a source value the operator produced empty rather than
     * over an empty cell handed straight to the target: the second option is the one that decides, so
     * `writeIfTargetIsNotEmpty` is in force and on in both imports. Null where the pair cannot be driven,
     * for either of the two reasons {@see self::overwriteOutcome()} names, or because this key type's
     * operator produces nothing the targets count as empty.
     *
     * @return array{held: mixed, kept: mixed, written: mixed}|null
     */
    private function sourceEmptyOutcome(string $type, string $field, string $target): ?array
    {
        $held = $this->operatorProducedValue($type, $field, $target);
        if ($held === null || $held === '' || $held === []) {
            return null;
        }

        $produced = $this->operatorProducedEmptyValue($type, $field, $target);
        if ($produced === null) {
            return null;
        }

        $decided = [
            self::SOURCE_MARKER => true,
            self::TARGET_MARKER => true,
            self::TARGET_SETTING => true,
        ];

        $written = $this->importOverHeld(
            $type,
            $field,
            $target,
            $held,
            $produced['value'],
            $decided + [self::SOURCE_SETTING => true]
        );
        if ($written == $held) {
            return null;
        }

        return [
            'held' => $held,
            'kept' => $this->importOverHeld(
                $type,
                $field,
                $target,
                $held,
                $produced['value'],
                $decided + [self::SOURCE_SETTING => false]
            ),
            'written' => $written,
        ];
    }

    /**
     * What this key type's own operator produces out of an empty source cell, wrapped so that a produced
     * `null` is told from "nothing empty was produced at all". Null where the operator refuses the empty
     * cell, or answers with a value the targets do not count as empty - there the option has nothing to
     * decide for this key type, and the pair is named instead of asserted.
     *
     * @return array{value: mixed}|null
     */
    private function operatorProducedEmptyValue(string $type, string $field, string $target): ?array
    {
        try {
            $value = self::OVERWRITE_PROBE;
            $pipeline = $this->mappingConfiguration($type, $field, $target, self::PASS_OPERATOR)
                ->getTransformationPipeline();

            foreach ($pipeline as $operator) {
                $value = $operator->process($value);
            }
        } catch (Throwable) {
            // an operator that refuses an empty cell produces no empty value for this option to drop
            return null;
        }

        return $this->countsAsEmptyToTheTargets($value) ? ['value' => $value] : null;
    }

    /**
     * The emptiness test both targets share, which is private to them
     * ({@see \Pimcore\Bundle\DataImporterBundle\Mapping\DataTarget\WriteIfSourceIsEmptyTrait}): a value
     * outside this set is written whatever the option says, so a pair built on one would assert nothing
     * about the option.
     *
     * @param mixed $value
     */
    private function countsAsEmptyToTheTargets($value): bool
    {
        return in_array($value, [null, false, 0, 0.0, '', '0', []], true);
    }

    /**
     * The value the key holds after an operator-produced value was imported into it, read off the store
     * the import wrote to rather than after a save: the question here is the target's decision, and the
     * save path is what the verdict table above covers.
     *
     * @return mixed
     */
    private function operatorProducedValue(string $type, string $field, string $target)
    {
        try {
            $element = (new ClassificationStoreFixture())->newObject(self::CLASS_NAME, uniqid('cs-audit-', false));
            $configuration = $this->mappingConfiguration($type, $field, $target, self::PASS_OPERATOR);
            $configuration->getDataTarget()->assignData($element, $this->sourceValue($type, $target, $configuration));

            return $this->heldKeyValue($element, $field, $type);
        } catch (Throwable) {
            // the pass is not reachable for this key type, which the verdict table records as its verdict
            return null;
        }
    }

    /**
     * One import of `$source` over a key that already holds `$held`, with both overwrite options in the
     * positions `$writeSettings` names - both of them in force, since each option only decides for an
     * entry carrying its own marker.
     *
     * @param mixed $held
     * @param mixed $source
     * @param array<string, mixed> $writeSettings
     *
     * @return mixed the value the key holds afterwards
     */
    private function importOverHeld(
        string $type,
        string $field,
        string $target,
        $held,
        $source,
        array $writeSettings
    ) {
        $element = (new ClassificationStoreFixture())->newObject(self::CLASS_NAME, uniqid('cs-audit-', false));
        $this->storeOf($element, $field)->setLocalizedKeyValue(
            $this->groupId,
            $this->keyIds[$type],
            $held,
            $field === ClassificationStoreFixture::FIELD_LOCALIZED ? $this->language : null
        );

        $configuration = $this->mappingConfiguration($type, $field, $target, self::PASS_EMPTY_PIPELINE, $writeSettings);
        $configuration->getDataTarget()->assignData(
            $element,
            $target === self::TARGET_BATCH ? [$this->token($type) => $source] : $source
        );

        return $this->heldKeyValue($element, $field, $type);
    }

    /**
     * The passes the audit runs for a key type: the empty pipeline always, and the operator pass where
     * this bundle ships a factory operator for a transformation result type the key type is named by.
     *
     * @return string[]
     */
    private function passesOf(string $type): array
    {
        return $this->operatorPipeline($type) === null
            ? [self::PASS_EMPTY_PIPELINE]
            : [self::PASS_EMPTY_PIPELINE, self::PASS_OPERATOR];
    }

    /**
     * The transformation pipeline configuration of the operator pass for a key type, null for a key type
     * no shipped factory operator produces a value for.
     *
     * @return array<int, array{type: string, settings: array<string, mixed>}>|null
     */
    private function operatorPipeline(string $type): ?array
    {
        if (array_key_exists($type, $this->operatorPipelines)) {
            return $this->operatorPipelines[$type];
        }

        /** @var TransformationDataTypeService $types */
        $types = $this->tester->grabService(TransformationDataTypeService::class);

        $this->operatorPipelines[$type] = null;
        foreach (self::OPERATORS_BY_RESULT_TYPE as $resultType => $operator) {
            if (in_array($type, $types->getPimcoreTypesByTransformationTargetType($resultType), true)) {
                $this->operatorPipelines[$type] = [$operator];

                break;
            }
        }

        return $this->operatorPipelines[$type];
    }

    /**
     * The (key type, field variant, target, pass) rows the emitted table actually holds.
     *
     * @return string[]
     */
    private function rowsOf(string $table): array
    {
        $rows = [];
        foreach (explode("\n", $table) as $line) {
            if (preg_match('/^\| (\S+) \| (\S+) \| (\S+) \| (\S+) \| /u', $line, $matches) !== 1) {
                continue;
            }

            if ($matches[1] === '---') {
                continue;
            }

            $rows[] = $matches[1] . ' / ' . $matches[2] . ' / ' . $matches[3] . ' / ' . $matches[4];
        }

        sort($rows);

        return $rows;
    }

    /**
     * The finding the audit records about a plain date string inside a mixed `array` batch entry:
     * the batch target carries no format handling of its own, and `Date::normalize()` keeps only a
     * Carbon, so the value is lost on save rather than written as text.
     */
    public function testAPlainDateStringDoesNotSurviveAMixedBatchEntry(): void
    {
        $result = $this->roundTrip(
            'date',
            ClassificationStoreFixture::FIELD_NON_LOCALIZED,
            self::TARGET_BATCH
        );

        static::assertSame(
            self::VERDICT_DIFFERED,
            $result['verdict'],
            'A plain date string no longer reads back as this finding describes. Restate the finding '
            . 'in the audit document and in the follow-up item that currently carries it. The run '
            . 'noted: ' . $result['note']
        );
    }

    /**
     * Core's own acceptance rule for a classification store key, read off the installed core: the
     * field definition normalises to something a single value column can hold, or a
     * `classificationstore_<type>` marshaller takes it apart into the two value columns.
     *
     * @return array<string, class-string<Data>> fieldtype => field definition class
     */
    private function acceptedKeyTypes(): array
    {
        if ($this->acceptedKeyTypes !== null) {
            return $this->acceptedKeyTypes;
        }

        /** @var MarshallerService $marshallerService */
        $marshallerService = $this->tester->grabService(MarshallerService::class);
        $directory = dirname((string)(new ReflectionClass(Data::class))->getFileName()) . '/Data';

        $types = [];
        foreach ((array)glob($directory . '/*.php') as $file) {
            $className = Data::class . '\\' . basename((string)$file, '.php');
            $type = $this->keyTypeOf($className);
            if ($type === null) {
                continue;
            }

            if ($this->normalisesToASingleValue($className)
                || $marshallerService->supportsFielddefinition(self::MARSHALLER_FORMAT, $type)) {
                $types[$type] = $className;
            }
        }

        ksort($types);
        $this->acceptedKeyTypes = $types;

        return $types;
    }

    /**
     * The field type the given class definition data class carries, or null when it is not a class a
     * key config could hold at all: not loadable, abstract, not constructible without arguments, not
     * a normaliser, or nameless.
     */
    private function keyTypeOf(string $className): ?string
    {
        if (!class_exists($className)) {
            return null;
        }

        $reflection = new ReflectionClass($className);
        if ($reflection->isAbstract()) {
            return null;
        }

        // a field definition the scanner cannot build is not one a key config can carry either
        try {
            $fieldDefinition = $reflection->newInstance();
        } catch (Throwable) {
            return null;
        }

        if (!$fieldDefinition instanceof NormalizerInterface || !$fieldDefinition instanceof Data) {
            return null;
        }

        $type = $fieldDefinition->getFieldType();

        return $type === '' ? null : $type;
    }

    /**
     * @param class-string<Data> $className
     */
    private function normalisesToASingleValue(string $className): bool
    {
        $returnType = (new ReflectionMethod($className, 'normalize'))->getReturnType();

        return !$returnType instanceof ReflectionNamedType || $returnType->getName() !== 'array';
    }

    /**
     * @param class-string<Data> $className
     */
    private function fieldDefinition(string $type, string $className): Data
    {
        /** @var Data $fieldDefinition */
        $fieldDefinition = new $className();
        $fieldDefinition->setName(self::KEY_PREFIX . $type);

        if ($fieldDefinition instanceof EncryptedField) {
            $delegate = new Input();
            $delegate->setName(self::KEY_PREFIX . $type);
            $fieldDefinition->setDelegateDatatype('input');
            $fieldDefinition->setDelegate($delegate);
        }

        return $fieldDefinition;
    }

    /**
     * @return array<string, array<string, array<string, array<string, array{verdict: string, note: string}>>>>
     */
    private function runRoundTrips(): array
    {
        $verdicts = [];

        foreach (array_keys($this->keyIds) as $type) {
            foreach (self::FIELD_VARIANTS as $field) {
                foreach (self::TARGETS as $target) {
                    foreach ($this->passesOf($type) as $pass) {
                        $verdicts[$type][$field][$target][$pass] = $this->roundTrip($type, $field, $target, $pass);
                    }
                }
            }
        }

        return $verdicts;
    }

    /**
     * Source value to factory-built pipeline to data target to save to reload to comparison.
     *
     * @return array{verdict: string, note: string}
     */
    private function roundTrip(
        string $type,
        string $field,
        string $target,
        string $pass = self::PASS_EMPTY_PIPELINE
    ): array {
        $probe = self::PROBES[$type] ?? self::PROBE_DEFAULT;

        // an audit records a crash as a verdict rather than failing on it, which is why this
        // catches Throwable: a TypeError out of a target is exactly one of the findings
        try {
            // unsaved, so that the save below is this object's only one: see
            // ClassificationStoreFixture::newObject() for why a second save cannot reach a verdict
            $element = (new ClassificationStoreFixture())->newObject(self::CLASS_NAME, uniqid('cs-audit-', false));
            $mappingConfiguration = $this->mappingConfiguration($type, $field, $target, $pass);

            $mappingConfiguration->getDataTarget()->assignData(
                $element,
                $this->sourceValue($type, $target, $mappingConfiguration)
            );
            $element->save();

            $reloaded = $this->reloadKeyValue($element, $field, $type);
        } catch (Throwable $throwable) {
            return [
                'verdict' => self::VERDICT_UNREACHABLE,
                'note' => get_class($throwable) . ': ' . $throwable->getMessage(),
            ];
        }

        if ($reloaded == $probe) {
            return ['verdict' => self::VERDICT_SURVIVED, 'note' => ''];
        }

        return ['verdict' => self::VERDICT_DIFFERED, 'note' => 'read back as ' . $this->render($reloaded)];
    }

    /**
     * The value the target is handed: the probe through whatever pipeline the pass carries, and - for the
     * batch target - under the key's own token, because what an operator produces in a batch entry is the
     * VALUE of one key and not the entry's own array.
     *
     * @return mixed
     */
    private function sourceValue(string $type, string $target, MappingConfiguration $mappingConfiguration)
    {
        $value = self::PROBES[$type] ?? self::PROBE_DEFAULT;

        foreach ($mappingConfiguration->getTransformationPipeline() as $operator) {
            $value = $operator->process($value);
        }

        return $target === self::TARGET_BATCH ? [$this->token($type) => $value] : $value;
    }

    /**
     * @param array<string, mixed> $extraSettings write settings the pass puts on the mapping entry
     */
    private function mappingConfiguration(
        string $type,
        string $field,
        string $target,
        string $pass = self::PASS_EMPTY_PIPELINE,
        array $extraSettings = []
    ): MappingConfiguration {
        /** @var MappingConfigurationFactory $factory */
        $factory = $this->tester->grabService(MappingConfigurationFactory::class);

        $settings = $extraSettings + ['fieldName' => $field];
        if ($field === ClassificationStoreFixture::FIELD_LOCALIZED) {
            $settings['language'] = $this->language;
        }
        if ($target === self::TARGET_SINGLE_KEY) {
            $settings['keyId'] = $this->token($type);
        }

        return $factory->loadMappingConfigurationItem('audit', [
            'label' => $type,
            'transformationPipeline' => $pass === self::PASS_OPERATOR ? ($this->operatorPipeline($type) ?? []) : [],
            'dataTarget' => ['type' => $target, 'settings' => $settings],
        ]);
    }

    private function token(string $type): string
    {
        return $this->groupId . '-' . $this->keyIds[$type];
    }

    private function storeOf(Concrete $element, string $field): ClassificationstoreModel
    {
        $getter = 'get' . ucfirst($field);

        return $element->$getter();
    }

    /**
     * The value the key holds in the store the import wrote to, read off the item map rather than through
     * the resolving getter, which runs the key's own `isEmpty()` over the value.
     *
     * @return mixed
     */
    private function heldKeyValue(Concrete $element, string $field, string $type)
    {
        $items = $this->storeOf($element, $field)->getItems();
        $language = $field === ClassificationStoreFixture::FIELD_LOCALIZED ? $this->language : 'default';

        return $items[$this->groupId][$this->keyIds[$type]][$language] ?? null;
    }

    /**
     * @return mixed
     */
    private function reloadKeyValue(Concrete $element, string $field, string $type)
    {
        $reloaded = Concrete::getById((int)$element->getId(), ['force' => true]);
        static::assertInstanceOf(Concrete::class, $reloaded);

        $getter = 'get' . ucfirst($field);
        /** @var ClassificationstoreModel $classificationStore */
        $classificationStore = $reloaded->$getter();

        return $classificationStore->getLocalizedKeyValue(
            $this->groupId,
            $this->keyIds[$type],
            $field === ClassificationStoreFixture::FIELD_LOCALIZED ? $this->language : 'default'
        );
    }

    /**
     * @param array<string, array<string, array<string, array<string, array{verdict: string, note: string}>>>> $verdicts
     *
     * @return string the table as written
     */
    private function writeVerdictTable(array $verdicts): string
    {
        $lines = [
            '# Classification store round trip verdicts',
            '',
            'One row per (key type, field variant, target, pass). Written by '
            . self::class . '; the audit document next to that test states what it is not evidence of.',
            '',
            '| key type | field variant | target | pass | verdict | note |',
            '| --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($verdicts as $type => $fields) {
            foreach ($fields as $field => $targets) {
                foreach ($targets as $target => $passes) {
                    foreach ($passes as $pass => $result) {
                        $lines[] = sprintf(
                            '| %s | %s | %s | %s | %s | %s |',
                            $type,
                            $this->variantLabel($field),
                            $target,
                            $pass,
                            $result['verdict'],
                            str_replace(["\r", "\n", '|'], [' ', ' ', '\\|'], $result['note'])
                        );
                    }
                }
            }
        }

        $table = implode("\n", $lines) . "\n";
        file_put_contents(codecept_output_dir('classification-store-round-trip-audit.md'), $table);

        return $table;
    }

    private function variantLabel(string $field): string
    {
        return $field === ClassificationStoreFixture::FIELD_LOCALIZED ? 'localized' : 'non-localized';
    }

    /**
     * @return string[]
     */
    private function documentedKeyTypes(): array
    {
        if (preg_match('/## Key types under audit.*?```\n(.*?)```/su', $this->auditDocument(), $matches) !== 1) {
            static::fail('The audit document states no key type list under "## Key types under audit".');
        }

        $types = (array)preg_split('/\s+/u', trim($matches[1]), -1, PREG_SPLIT_NO_EMPTY);
        sort($types);

        return $types;
    }

    private function auditDocument(): string
    {
        $path = __DIR__ . '/CLASSIFICATION_STORE_ROUND_TRIP_AUDIT.md';
        static::assertFileExists($path, 'The audit document is not committed next to this test.');

        return (string)file_get_contents($path);
    }

    /**
     * @param mixed $value
     */
    private function render($value): string
    {
        if (is_object($value)) {
            return get_class($value);
        }

        if (is_array($value)) {
            return 'array(' . count($value) . ')';
        }

        if ($value === null) {
            return 'null';
        }

        return is_scalar($value) ? var_export($value, true) : gettype($value);
    }
}

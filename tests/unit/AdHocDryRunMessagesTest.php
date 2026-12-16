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
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\DryRunMessages;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\DryRun\ValueError;
use Pimcore\Bundle\DataImporterBundle\AdHocImport\Run\RunMessages;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatch;
use Pimcore\Bundle\DataImporterBundle\Resolver\Matching\RowMatchOutcome;
use Pimcore\Model\User;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * The dry run's row errors with the bundle's English texts.
 */
class AdHocDryRunMessagesTest extends Unit
{
    /**
     * @dataProvider otherRowErrors
     */
    public function testEveryOtherRowErrorIsSaid(
        RowMatchOutcome $outcome,
        string $expected,
        ?int $firstRow = null
    ): void {
        $message = static::englishMessages()->rowError(
            new RowMatch($outcome, 'A/1', firstRow: $firstRow),
            'Data object ID',
            '/target',
            '/new',
            new User()
        );

        $this->assertSame($expected, $message);
    }

    public static function otherRowErrors(): array
    {
        return [
            'invalid match value' => [
                RowMatchOutcome::InvalidValue,
                'Data object ID “A/1” is not a value that data objects can be matched by',
            ],
            'unknown object id' => [RowMatchOutcome::UnknownObjectId, 'No data object has the ID A/1'],
            'other class' => [
                RowMatchOutcome::OtherClass,
                'The ID A/1 belongs to a folder or a data object of another class',
            ],
            'key taken in the file' => [
                RowMatchOutcome::KeyTaken,
                'Row 3 already creates a data object named A-1',
                3,
            ],
        ];
    }

    /**
     * @dataProvider valueErrors
     */
    public function testEveryValueErrorIsSaid(ValueError $error, string $expected): void
    {
        $this->assertSame($expected, static::englishMessages()->valueError($error, 'Weight', 'heavy', new User()));
    }

    public static function valueErrors(): array
    {
        return [
            'not a number' => [ValueError::NotANumber, 'Weight “heavy” is no number'],
            'not a date' => [ValueError::NotADate, 'Weight “heavy” is no date'],
            'not yes or no' => [ValueError::NotYesOrNo, 'Weight “heavy” is neither yes nor no'],
            'not an option' => [ValueError::NotAnOption, 'Weight “heavy” is no option of Weight'],
            'required' => [ValueError::Required, 'Weight is required'],
            'too many groups' => [ValueError::TooManyGroups, 'Weight holds more groups than it allows'],
            'invalid' => [ValueError::Invalid, 'Weight “heavy” does not fit the field'],
            'language not viewable' => [ValueError::LanguageNotViewable, 'Weight reads a language you may not view'],
        ];
    }

    public function testEveryValueErrorHasItsText(): void
    {
        $this->assertSame(
            array_map(static fn (ValueError $error): string => $error->name, ValueError::cases()),
            array_map(static fn (array $case): string => $case[0]->name, array_values(static::valueErrors()))
        );
    }

    public function testAnObjectTheUserMayNotViewIsSaidWithoutWhereItLies(): void
    {
        $this->assertSame(
            'You may not view the data object with sku A/1',
            static::englishMessages()->notViewable('sku', 'A/1', new User())
        );
    }

    public function testTheObjectIdAndColumnLabelsAreSaid(): void
    {
        $messages = static::englishMessages();

        $this->assertSame('Data object ID', $messages->objectIdLabel(new User()));
        $this->assertSame('Row', $messages->columnName('row', new User()));
        $this->assertSame('Error', $messages->columnName('error', new User()));
    }

    public function testTheKeyLabelNamesTheErrorsOfRowsThatOnlyCreate(): void
    {
        $messages = static::englishMessages();
        $label = $messages->keyLabel(new User());

        $this->assertSame('Key', $label);
        $this->assertSame(
            'Key is empty',
            $messages->rowError(new RowMatch(RowMatchOutcome::EmptyValue, ''), $label, '/target', '/new', new User())
        );
    }

    public static function englishMessages(): DryRunMessages
    {
        return new DryRunMessages(self::englishTranslator());
    }

    public static function englishRunMessages(): RunMessages
    {
        return new RunMessages(self::englishTranslator());
    }

    private static function englishTranslator(): Translator
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource(
            'yaml',
            __DIR__ . '/../../src/Resources/translations/studio.en.yaml',
            'en',
            'studio'
        );

        return $translator;
    }
}

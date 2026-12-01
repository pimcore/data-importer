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

namespace Pimcore\Bundle\DataImporterBundle\Mcp\Tool;

use function array_key_exists;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function json_decode;
use const JSON_ERROR_NONE;
use function json_last_error;
use function json_last_error_msg;
use function mb_strlen;
use function mb_substr;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigCheck;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\ImportConfigPolicy;
use Pimcore\Bundle\DataImporterBundle\ChangeControl\MappingRowIds;
use function rtrim;
use function sprintf;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use function trim;

/**
 * The state propose_import_config records for an agent's document, or a refusal saying what to
 * send instead. Writes nothing: the state only rides a change set.
 *
 * @internal
 */
final readonly class ImportConfigProposalBuilder
{
    private const string NOT_AN_OBJECT = 'The configuration must be an object, or a JSON or YAML object string.';

    // parser messages quote the input near the error; a long document must not flood the refusal
    private const int MAX_REASON_LENGTH = 200;

    public function __construct(
        private ImportConfigVocabulary $vocabulary,
        private ImportConfigCheck $check,
        private ImportConfigPolicy $policy,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ProposalRefusedException
     */
    public function build(string $name, array|string $configuration, ?Configuration $existing): array
    {
        if ($existing === null && !ProposedImportConfiguration::isValidName($name)) {
            throw new ProposalRefusedException(sprintf(
                '"%s" cannot name a configuration: use letters, digits, "-" and "_", '
                . 'starting with a letter or digit.',
                $name,
            ));
        }

        // a name nothing is stored under creates: the document is the whole configuration; a
        // withheld credential is kept from storage at approval, never carried by the state
        $stored = ConfigDocument::readable($existing?->getConfiguration() ?? [], $this->policy);
        $state = ProposedImportConfiguration::fold($stored, $this->readSections($configuration, $stored));

        $this->assertRecordable($state, $stored, $existing);
        $state = $this->withSubjectIdentity($state, $name, $existing);

        // a configuration the importer could not load fails the next import; a stored section the
        // proposal leaves alone is not the proposal's to refuse
        $problems = $this->check->problems($state, $existing === null ? null : $stored);
        if ($problems !== []) {
            throw new ProposalRefusedException(implode("\n", $problems));
        }

        // the subject reads its state without the editor's row ids; a changed mapping list keeps the
        // stored ids it names, so the approval saves each row under its own
        $state = MappingRowIds::recorded($state, $stored);
        if ($existing === null) {
            // the approval refuses a create once the name was saved since, instead of merging onto it
            $state[ConfigDocument::CREATE_MARKER] = true;
        }

        return $state;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(array|string $configuration): ?array
    {
        if (is_array($configuration)) {
            return $configuration;
        }

        $decoded = json_decode($configuration, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        try {
            $parsed = Yaml::parse($configuration);
        } catch (Throwable) {
            return null;
        }

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * Why decode() found no object in the string, so an agent can repair it instead of retrying blindly.
     */
    private function whyUndecodable(string $configuration): ?string
    {
        $reasons = [];
        $trimmed = trim($configuration);
        $looksLikeJson = $trimmed !== '' && in_array($trimmed[0], ['{', '['], true);
        if ($looksLikeJson) {
            json_decode($configuration, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $reasons[] = 'JSON: ' . self::shortened(json_last_error_msg());
            }
        }

        try {
            $parsed = Yaml::parse($configuration);
            if (!is_array($parsed)) {
                $reasons[] = $parsed === null
                    ? 'It parsed to an empty document, not to an object'
                    : sprintf('It parsed to a scalar (%s), not to an object', get_debug_type($parsed));
            }
        } catch (ParseException $e) {
            $reasons[] = 'YAML: ' . self::shortened($e->getMessage());
        }

        return $reasons === [] ? null : implode('; ', $reasons) . '.';
    }

    private static function shortened(string $message): string
    {
        $message = rtrim(trim($message), '.');
        if (mb_strlen($message) <= self::MAX_REASON_LENGTH) {
            return $message;
        }

        return mb_substr($message, 0, self::MAX_REASON_LENGTH) . '…';
    }

    /**
     * The document as it would be recorded, or a refusal saying what to send instead.
     *
     * @throws ProposalRefusedException
     */
    private function readSections(array|string $configuration, array $stored): array
    {
        $proposed = $this->decode($configuration);
        if ($proposed === null) {
            $undecodable = is_array($configuration) ? null : $this->whyUndecodable($configuration);

            throw new ProposalRefusedException(
                self::NOT_AN_OBJECT . ($undecodable === null ? '' : ' ' . $undecodable)
            );
        }

        $unknown = ProposedImportConfiguration::unknownSections($proposed, $stored);
        if ($unknown !== []) {
            throw new ProposalRefusedException(sprintf(
                '%s is not part of an import configuration. Read the current document with '
                . 'get_import_config and send that back with your changes applied, rather than '
                . 'writing one from memory.',
                implode(', ', $unknown),
            ));
        }

        $notObjects = ProposedImportConfiguration::nonObjectSections($proposed, $stored);
        if ($notObjects !== []) {
            throw new ProposalRefusedException(sprintf(
                '%s must be an object of its settings, as get_import_config returns it. Send the '
                . 'section as read with your changes applied, or leave it out to keep it as it is.',
                implode(', ', $notObjects),
            ));
        }

        $proposed = ProposedImportConfiguration::withoutEmptySections($proposed);

        $withheld = ConfigDocument::refusedPaths($proposed, $this->policy);
        if ($withheld !== []) {
            throw new ProposalRefusedException(sprintf(
                '%s cannot be proposed. %s Send the document back without them.',
                implode(', ', $withheld),
                $this->policy->withheldReason(),
            ));
        }

        // a field the editor binds nothing to reviews as a change and applies as nothing
        $invented = ProposedImportConfiguration::unknownPaths($proposed, $stored);
        if ($invented !== []) {
            throw new ProposalRefusedException(sprintf(
                '%s is not a field of an import configuration. Read the current document with '
                . 'get_import_config and change the keys it already has, rather than spelling '
                . 'one from memory.',
                implode(', ', $invented),
            ));
        }

        if (array_key_exists('mappingConfig', $proposed)) {
            $mappings = ProposedImportConfiguration::mappingList($proposed['mappingConfig']);
            if ($mappings === null) {
                throw new ProposalRefusedException(
                    'mappingConfig must be a list of mapping entries, one per column.'
                );
            }
            $proposed['mappingConfig'] = $mappings;
        }

        return $proposed;
    }

    /**
     * @throws ProposalRefusedException
     */
    private function assertRecordable(array $state, array $stored, ?Configuration $existing): void
    {
        // a select can only hold one of its options; a proposal must not hold more
        $unknownValues = ProposedImportConfiguration::unknownValues($state, $this->vocabulary->all());
        if ($unknownValues !== []) {
            throw new ProposalRefusedException(implode("\n", $unknownValues));
        }

        // a change the import would ignore is not worth a reviewer's turn; a create is
        // reviewed whole, and a copy legitimately carries the inert values its source has,
        // but not a switch that stops every import
        if ($existing === null) {
            $unusable = ProposedImportConfiguration::switchesWithoutTheirSetting($state);
            if ($unusable !== []) {
                throw new ProposalRefusedException(implode("\n", $unusable));
            }

            return;
        }

        $ineffective = ProposedImportConfiguration::ineffectiveChanges($stored, $state);
        if ($ineffective !== []) {
            throw new ProposalRefusedException(implode("\n", $ineffective));
        }
    }

    /**
     * @throws ProposalRefusedException
     */
    private function withSubjectIdentity(array $state, string $name, ?Configuration $existing): array
    {
        // identity and adapter type belong to the subject, never to a proposal
        $state['general']['name'] = $name;
        $state['general']['type'] = ImportConfigPolicy::CONFIG_TYPE;

        if ($existing === null) {
            $missing = ProposedImportConfiguration::missingForCreate($state);
            if ($missing !== []) {
                throw new ProposalRefusedException(sprintf(
                    'A new configuration needs %s. Read a similar one with get_import_config and send '
                    . 'the complete document under the new name.',
                    implode(', ', $missing),
                ));
            }
            // a pipeline nobody switched on must not start running because it was reviewed
            $state['general']['active'] ??= false;
            $state['general']['path'] ??= '';
        }

        // the subject strips these from its own state; proposing them back adds leaves
        // to the review that name a change nobody made
        foreach (ConfigDocument::VOLATILE_GENERAL as $volatile) {
            unset($state['general'][$volatile]);
        }

        return $state;
    }
}

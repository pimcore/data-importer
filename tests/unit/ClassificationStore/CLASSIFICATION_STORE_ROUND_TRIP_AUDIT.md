# Classification store round trip audit

Internal audit of what the importer can actually write into a classification store key, and what it
loses on the way. Not user documentation — it lives next to
`ClassificationStoreRoundTripAuditTest`, which produces its verdict table and asserts that this
document has not drifted away from the code.

## What this is evidence of, and what it is not

The round trip under audit is: **source value → factory-built transformation pipeline → data target →
object save → reload → compare**. It drives the real `MappingConfigurationFactory`, the real
`Classificationstore` and `ClassificationstoreBatch` data targets and a real object save against a
database.

It is **not** evidence about anything else that reads or writes a classification store key:

- it does not drive the **object editor**, so it says nothing about what the editor shows for a key
  the importer wrote, or about what the editor would have written for the same input;
- it does not drive the **Studio grid export**, so it says nothing about the CSV shape that export
  produces for a classification store column;
- a verdict of *survived* therefore means "the importer wrote it and the importer read it back", not
  "the value is correct everywhere in Pimcore".

Each triple is run twice, and the pass is a column of the verdict table:

- **`empty-pipeline`** — the probe value is handed to the data target as the source carries it. The
  question is what the **target** does with it, with nothing in front of it.
- **`operator-produced`** — the probe value is handed to the data target by a factory operator this
  bundle ships for a transformation result type the key's own type is named by
  (`TransformationDataTypeService`, asked at runtime). A key type no shipped operator produces a value
  for has no row for this pass. In a batch entry the operator produces the VALUE of the key, which the
  entry then carries under the key's token — an operator does not produce the entry's own array. Each
  operator is configured the way a source of **one column** can configure it: the two quantity value
  operators therefore carry the `static` unit source, because `evaluateReturnType()` of both refuses
  every input type but `array` otherwise, and one source column is `default`. See item 7.

Both overwrite options are asserted on the operator-produced value, one test each:

- `testEachOverwriteOptionDecidesTheSameWayForAnOperatorProducedValue()` — with the key holding what
  the operator produced, `Write If Target Is Not Empty` off leaves that value and on writes over it.
- `testEachOverwriteOptionDecidesTheSameWayForAnOperatorProducedEmptyValue()` — with the key holding
  the same value and the source cell empty, `Write If Source Is Empty` off drops what the operator
  produced out of that cell and on writes it over the key. A key type whose operator produces nothing
  the targets count as empty cannot drive this option at all, and is named by the test rather than
  counted.

Both are run with each option's own marker set, since neither is in force on an entry that does not
carry it. A pair whose second import would store the same value back is left out rather than counted as
agreement, because it cannot tell a skipped write from a performed one.

## Key types under audit

The set is derived at runtime from core's own acceptance rule for a classification store key rather
than hardcoded: a type is under audit when its field definition **normalises to something a single
value column can hold** (the declared return type of `normalize()` is not `array`), **or** a
`classificationstore_<type>` marshaller is registered for it, which takes the normalised value apart
into the two value columns. That is exactly the fork
`Classificationstore\Engine\EavEngine::save()` takes.

Against the core this bundle requires — `pimcore/pimcore: ^2026.4` (`composer.json:26`), which CI
installs as `dev-cs-store-improvements` until 2026.4 is tagged
(`.github/workflows/codeception.yml:85-95`) — that rule yields:

```
booleanSelect
calculatedValue
checkbox
country
countrymultiselect
date
datetime
email
encryptedField
firstname
gender
image
input
inputQuantityValue
language
languagemultiselect
lastname
multiValue
multiselect
numeric
password
quantityValue
quantityValueRange
rgbaColor
select
slider
table
textarea
time
user
wysiwyg
```

> `multiValue` entered this set when #1716 merged into the epic branch: a key
> may now hold several values, as an ordered list or as named variants. It is
> listed here because core accepts it, and the verdict table below predates it
> — the round trip of a qualified value is #1721's subject, not this one's.

`ClassificationStoreRoundTripAuditTest::testTheDerivedKeyTypeSetMatchesTheAuditDocument()` compares
the derived set against this list, so a core release that adds or drops an accepted type fails the
test rather than quietly leaving this document wrong. Types the rule rejects — the relation types,
the geo types, `block`, `localizedfields`, `structuredTable`, `externalImage`, `hotspotimage`,
`imageGallery`, `link`, `video`, `urlSlug`, `consent`, `dateRange`, `numericRange` — cannot reach a
single value column at all and are out of scope here, even where the mapping editor currently offers
a key of that type.

**`image` is in that list because of a marshaller, not because it normalises to a scalar.**
`Image::normalize()` returns `['type' => 'asset', 'id' => N]`
(`models/DataObject/ClassDefinition/Data/Image.php:265-275`), which no single value column can hold;
core's `classificationstore_image` marshaller reduces it to the asset id
(`bundles/CoreBundle/config/marshaller.yaml:70`). That marshaller is part of this epic, so it is
present both in the core this bundle now declares — `^2026.4`, where the classification store core
API lands — and in the `cs-store-improvements` branch CI installs meanwhile. It is absent from
2026.3 and earlier, which `composer.json:26` no longer permits. An `image` key is not otherwise
special: it reaches a single value column through its marshaller exactly as `table` and `rgbaColor`
do.

## Verdict table

The table is written to `tests/_output/classification-store-round-trip-audit.md` on every run, with
one row per (key type, field variant, target, pass):

| column | meaning |
| --- | --- |
| key type | the classification store key's own type, from the list above |
| field variant | `non-localized` (`csField`, no `language` setting) or `localized` (`csLocalizedField`, with one) |
| target | `classificationstore` (one key per mapping entry) or `classificationstoreBatch` (many keys per entry) |
| pass | `empty-pipeline` or `operator-produced`, as described above |
| verdict | `survived` — read back equal to the source value; `differed` — written and read back as something else; `not reachable` — the write or the save raised |
| note | for `differed`, what it read back as; for `not reachable`, the exception |

Read the table from the run, not from here: pasting it in would be a second copy to keep in step
with the code, which is the failure mode this audit exists to catch. The verdicts worth knowing in
advance:

- **A plain date string in a mixed `array` batch entry does not survive.** It is skipped with a
  warning that names the key and points at the `Date` operator. The audit probes a date *string*; a
  `date` or `datetime` key given the unix timestamp that is its normalized form does survive. See
  *Items for the follow-up ticket*.
- **A `quantityValue` or `inputQuantityValue` key in a mixed `array` batch entry reads back as a
  quantity value model object, not as the source scalar** — it is `differed` by the table's
  definition and is the intended behaviour of this change.
- **`password` reads back hashed and `calculatedValue` is computed rather than stored**, so both are
  `differed` by construction and not defects.
- **An `image` key does not round-trip a plain source value.** `Image::normalize()` yields an asset
  descriptor only for an `Asset\Image` instance and `null` for anything else
  (`models/DataObject/ClassDefinition/Data/Image.php:265-275`), and the audited pipeline is empty,
  so the probe value is normalised away before the marshaller ever sees it. That is core's own write
  rule for the type, not something either target does.

## What counts as empty

This section is about the **source** value — what `Write If Source Is Empty` decides on. Whether the
**target** already holds a value is a different question and is answered differently: the key's own
field definition `isEmpty()`, as `Direct` asks it, with the falsiness test below as the fallback for a
key no definition resolves for. See *Divergence from Direct*.

For the source value both classification store targets use **one** empty test, and it is PHP
falsiness — the set the batch target's own `array_filter()` has always dropped:

| value | empty |
| --- | --- |
| `null` | yes |
| `false` | yes |
| `0` | yes |
| `0.0` | yes |
| `"0"` | yes |
| `""` | yes |
| `[]` | yes |
| anything else | no |

**`0` counting as empty is a known wart.** It is accepted deliberately as the migration-safe choice:
it is what `ClassificationstoreBatch` has always done, and narrowing the test would change what
existing unmarked entries import. A numeric key whose source legitimately carries `0` is written
only on an entry whose `Write If Source Is Empty` is in force and on — see *Two entries that look
alike*.

## Divergence from Direct

`Direct::checkAssignData()` (`src/Mapping/DataTarget/Direct.php:167-168`) does **not** use PHP
falsiness. It asks the field definition instead:

```php
$currentDataIsEmpty = $fieldDefinition->isEmpty($currentData);
$newDataIsEmpty = $fieldDefinition->isEmpty($newData);
```

So the same source value can be empty for one target and not for the other. `0` is the clearest
case: `Data\Numeric::isEmpty(0)` answers per the field definition's own rule, while the
classification store targets drop `0` unconditionally. A `Direct` entry and a classification store
entry fed from the same column therefore disagree about whether that column was empty.

This is recorded as a **found difference**, not fixed here: aligning the two means changing what
either `Direct` or the classification store targets write for existing configurations, which is a
behaviour change of its own. See *Items for the follow-up ticket*.

The second, smaller divergence this document used to record — that `Direct` offers `Write If Target Is
Not Empty` and the classification store targets do not — **no longer holds.** Both targets now offer
it, with `Direct`'s polarity and `Direct`'s label and tooltip: the write is skipped only where the
setting is off and the key already holds a value, and an entry carrying no value for it writes as it
always did. The per-key read-back it needed is the slot the write itself addresses — the key's own
language, the named variant where the entry names one — and it asks the key's own field definition
`isEmpty()`, which is `Direct`'s question and not the falsiness test above. Pinned by
`ClassificationStoreTargetNotEmptyTest`.

## Two entries that look alike

`writeIfSourceIsEmpty` is only in force on a mapping entry that carries the marker
`writeIfSourceIsEmptyConfigured`, which the editor writes when the control is changed or either
classification store target is selected. **Two mapping entries whose settings look identical
therefore import differently:**

| entry | marker | stored `writeIfSourceIsEmpty` | `Classificationstore` writes an empty value | `ClassificationstoreBatch` writes an empty value |
| --- | --- | --- | --- | --- |
| authored before this version | absent | `true` | yes | **no** |
| authored before this version | absent | `false` | **yes** | no |
| authored before this version | absent | not stored | yes | no |
| control saved, on | present | `true` | yes | yes |
| control saved, off | present | `false` | no | no |
| target type just selected | present | not stored | yes | yes |

The two rows in the middle are the point: with the marker absent the stored value is ignored
entirely, so an entry that says `writeIfSourceIsEmpty: false` still writes empty values through the
single-key target, and one that says `true` still drops them through the batch target. That is
today's behaviour, kept on purpose so that no stored configuration changes meaning on upgrade — and
it is why nothing in this change writes to a stored configuration: there is no migration, no
normalisation command and no code path that rewrites a Data Hub import configuration. A file-backed
configuration and a settings-store configuration behave identically, because the marker is read from
the configuration either way.

The editor shows the **effective** value while the marker is absent — off for the batch target, on
for the single-key target — rather than the stored one, which would state the opposite of what the
import does.

## Documentation check

Reported separately from the round-trip verdicts, because no gate in this repository reads a
markdown list, a TypeScript array and a PHP `switch` together. Checked by hand, against the code as
of this change:

| documented list | code it claims to describe | result |
| --- | --- | --- |
| `doc/03_Configuration/05_Mapping_Configuration/02_Data_Target/README.md:38-40` — supported field types of `Many-to-Many Relation`: `manyToManyRelation`, `manyToManyObjectRelation`, `advancedManyToManyRelation`, `advancedManyToManyObjectRelation` | `src/Mapping/DataTarget/ManyToManyRelation.php:56-60`, the four `case` labels of the `switch` | **matches** — same four, same spelling; every other type falls through to the configuration error the page describes |
| `README.md:42-43` — accepted result types of `Many-to-Many Relation`: `advancedDataObjectArray`, `dataObjectArray`, `assetArray`, `advancedAssetArray` | `assets/studio/js/src/modules/data-importer/dynamic-types/data-target/many-to-many-relation/dynamic-type-data-target-many-to-many-relation.tsx:24`, the `supportsType()` array | **matches** — same four |
| `README.md:75` and `01_Classification_Store_Batch_Details.md:114` — accepted result types of `Classification Store Batch`: `array`, `quantityValueArray`, `inputQuantityValueArray`, `dateArray` | `assets/studio/js/src/modules/data-importer/dynamic-types/data-target/classificationstore/dynamic-type-data-target-classificationstore-batch.tsx:26`, the `supportsType()` array | **matches** — same four, and the two pages agree with each other |

No correction was needed in any of the three. The option lists on the same page **were** wrong and
are corrected by this change: neither classification store section listed `Write If Source Is Empty`,
and the batch section listed no configuration options at all.

## Items for the follow-up ticket

Everything the audit found is either fixed here or listed below. Nothing is left unclassified.

**Found, and recorded rather than deferred:** `image` is an accepted key type, and it is one only
because core registers a `classificationstore_image` marshaller. That marshaller is part of this
epic, so the audited set is the 30 types in *Key types under audit* — not an optional future
variation. It is 30 both against the core the bundle declares (`composer.json:26`,
`pimcore/pimcore: ^2026.4`) and against the core CI actually installs
(`dev-cs-store-improvements`, pinned by `.github/workflows/codeception.yml:85-95` and
`.github/workflows/static-analysis.yaml:74-81` until 2026.4 is tagged). Against 2026.3, which this
bundle no longer permits, it would be 29 and
`testTheDerivedKeyTypeSetMatchesTheAuditDocument()` would name `image` as the type to drop. Nothing
is deferred and nothing is left to do.

**Found and fixed here, unnumbered because it is the same divergence as item 2 one level deeper:** a
`quantityValue` key *wrapped in `multiValue`* took no unit at all in a batch entry. The per-value
dispatch read `KeyGroupRelation::getType()`, which for a wrapper is `multiValue` whatever it wraps
(`MultiValue::getFieldType()`), so the wrapped key fell past the dispatch, normalised to null and was
warned about and skipped — where the same key unwrapped is built. It is now dispatched on the
definition of the value the key holds, through the one boundary core resolves an inner type at,
`Classificationstore\Service::getValueDefinition()`; the default unit is read there too, because it
lives on the delegate and not on the wrapper. Asserted by
`ClassificationstoreBatchQuantityValueTest::testAWrappedQuantityValueKeyIsDispatchedOnItsDelegate()`.

**Superseded here: what the batch target refuses about a `multiValue` key.** This document used to
record that a key declaring variants cannot be written by the batch target at all — a token for it,
with or without a `#<VARIANT>` segment, was refused with the single-key route named — and that a
wrapper declaring a *list* is left out of the quantity value dispatch for the same reason. The first
half no longer holds: a batch token takes the `#<VARIANT>` segment exactly as a single-key entry
does, a bare token on such a key writes the default variant, and only a variant the key does not
declare is refused, by the write the two targets share. The second half has no case left to cover:
core refuses any position above 0 on every write path
(`Classificationstore::setKeyValues()`, `Classificationstore::setQualifiedKeyValue()` — "no write can
put one there any more"), so a key holds one value per (language, variant) slot and an ordered list
of several values has no spelling on either target rather than a refused one on the batch target.
What a cell carries is still one value: a JSON array in a source field is that one value, as it is
for any other key. Pinned by
`ClassificationstoreQualifiedValueTest::testABatchEntryWritesEachNamedVariantOfOneKey()`,
`::testABareBatchTokenOnAVariantDeclaringKeyWritesTheDefaultVariant()` and
`::testTheBatchTargetRefusesAVariantTheKeyDoesNotDeclare()`.

**Fixed here, because it was trivial:**

1. *A non-localized classification store field could not be imported at all.* Both targets assigned
   `$settings['language'] ?? null` to a non-nullable `private string $language`, and the editor
   stores no `language` for a non-localized field, so `setSettings()` raised a `TypeError` —
   which `ImportProcessingService::processQueueItem()` does not catch, because it catches
   `\Exception` and not `\Error` (`src/Processing/ImportProcessingService.php:137`). The property is
   now nullable, which is what
   `Direct.php:34` has always been in effect. Without this the non-localized half of this audit could
   not produce a single verdict.
2. *An `inputQuantityValue` key in a batch entry read unit **ids**, while the `Input Quantity Value`
   operator reads unit **abbreviations**.* **Found and fixed here, not deferred.** As first built, the
   dispatch took the shared `QuantityValueUnitSourceTrait` default `id` for both key types, while
   `Operator\Factory\QuantityValue` inherits `id` and
   `Operator\Factory\InputQuantityValue::getDefaultUnitSource()` overrides it to `abbr`
   (`src/Mapping/Operator/Factory/InputQuantityValue.php:23-26`). A source column of abbreviations
   therefore resolved fine through the operator and resolved to no unit inside a batch entry. This
   divergence was introduced by the dispatch rather than inherited from it, so it is not a
   pre-existing defect and does not ship: `ClassificationstoreBatch::UNIT_SOURCE_BY_TYPE` now
   mirrors each key type's own operator default — `id` for a `quantityValue` key, `abbr` for an
   `inputQuantityValue` key. No unit-source setting was added to the target; the key's type decides.
   All four cells of (key type × unit spelling) are asserted by
   `ClassificationstoreBatchQuantityValueTest::testTheUnitSourceFollowsEachKeyTypesOwnOperatorDefault()`.

**Also fixed here, and the reason the verdict table moved for twenty key types:** a mixed `array`
batch entry built a model object for `quantityValue` and `inputQuantityValue` only, and handed every
other type its raw array. Measured against the real key set of one store, that produced three
distinct faults — fifteen types normalised the raw array to null and were warned about and skipped,
five stored the raw array with no warning at all (`geopolygon`, `geopolyline`, the two advanced
relation types, and `geobounds`, whose `normalize()` has an `is_array` legacy branch that answers
non-null for one), and three relation types raised a `TypeError` out of
`Element\Service::getElementType()`, which is an `\Error` and therefore passes the
`catch (\Exception)` of `ImportProcessingService` — one unreadable cell ended the whole run. A key's
value is now built by the key's own type, out of the shape that type's `normalize()` emits, through
`NormalizerInterface::denormalize()`; the built value is taken only where it differs from the array
and is not null, so a type whose normalized form IS the array keeps it. Two guards go with it: a
shape the type cannot read leaves the value as it arrived — the relation operators hand the target
elements rather than descriptors, and denormalizing those raises — and a `normalize()` that raises
now counts as "cannot build its value", so the warn-and-skip treatment covers it instead of a fatal.
Asserted by `ClassificationstoreBatchTypedValueTest`, whose `multiselect` and `table` rows are the
control.

**Also added here:** the batch target asks core, per key, whether the engine behind the store can
hold a value of that key's type before it writes one, and warns and skips the key when it cannot
rather than relying on core to raise. The question is the one the key listing asks of every key
shape of a store at once (`Mapping/Type/ClassificationStoreEngineSupport`), and it is deliberately
only `KeyTypeSupport::isHeldInValueColumns()` behind the `StructuredValues` gate: the features a
*declaration* needs are answered where a qualified value is written, which degrades to the default
variant with a warning, and asking them here would drop that value instead. Asserted by
`ClassificationstoreBatchEngineSupportTest`.

**For the follow-up ticket:**

3. *A plain date string in a mixed `array` batch entry is lost.* `ClassificationstoreBatch` has no
   format handling of its own — `setSettings()` takes `fieldName` and `language` and nothing else —
   and `Data\Date::normalize()` keeps a value only when it is already a `Carbon`, returning `null`
   otherwise. A `date` key written as `['1-4' => '2021-07-22']` therefore stores nothing. This is
   the outcome the audit found, asserted by `testAPlainDateStringDoesNotSurviveAMixedBatchEntry()`.
   **Not fixed here:** a date string cannot be interpreted without knowing its format, and the format
   would be a new configuration surface on the batch target; guessing it would misread `02/03/2026` on
   half the world's data silently. **What changed here is that the loss is no longer silent:** a key
   whose field definition normalises its value to nothing is skipped with an `ApplicationLogger`
   warning naming the key token and the key's type and pointing at the documented route — a separate
   mapping entry ending in the `Date` operator, which does have a format setting. The rest of the
   row is written and the element still saves. The rule is asked of the key's own field definition,
   so it holds for every type with the same property, `image` and the relation types included.
   **Narrowed since, to the string alone:** a `date` or `datetime` key now reads the unix timestamp
   that *is* its normalized form, as an integer or as a numeric string, so `['1-4' => 1767225600]`
   imports. `is_numeric()` is the whole test and a formatted string is still refused, because
   `Date::denormalize()` hands what it is given to `Carbon::setTimestamp()`, which reads `2026-01-01`
   as the integer 2026 and would store 1970 with no error at all. The item stands for a date
   *string*, which still needs the operator and still cannot be read without its format; what no
   longer holds is the claim that a `date` key in a batch entry cannot be built at all. Asserted by
   `ClassificationstoreBatchDateValueTest`, whose formatted-string rows are the guard against
   widening the test to every scalar.
4. *The empty test diverges from `Direct`.* See *Divergence from Direct*.
   **Not fixed here:** the classification store empty test is PHP falsiness by decision, and aligning
   it with `Direct::checkAssignData()` would change what existing configurations import.
5. *A per-group unit override is stored but does not reach the importer.* The override **does**
   exist on the classification store branch this epic develops against: `KeyGroupRelation` carries
   `$definitionOverride` (`models/DataObject/Classificationstore/KeyGroupRelation.php:93`, column
   added by migration `Version20261029100000`), `defaultUnit` is one of the three properties an
   assignment may override, and `KeyGroupRelation::getEffectiveDefinition()` (`:294`) merges it over
   the key's own definition. Only the released lines have no per-group definition at all —
   `git grep definitionOverride` finds nothing on `2026.x` or `2026.3`. What drops it on this branch
   is the accessor in between. The unit for a plain scalar is taken from
   `Classificationstore\Service::getFieldDefinitionFromKeyConfig()`, which reads
   `$keyConfig->getDefinition()` — not `getEffectiveDefinition()` — and memoises the result under the
   key id alone (`Service.php:52`, `:59`, `:63`), so the same definition is returned for every group
   the key is assigned to. Core's own docblock on `getEffectiveDefinition()` says as much: nothing in
   core reads it yet.
   The importer is the consumer here, not the defect, and it is left as the consumer deliberately:
   it begins honouring the override when pimcore/product-management#1729 lands, which resolves
   definitions through the per-group override — on top of #1728 — and keys the definition cache on
   (key id, group id). Calling `getEffectiveDefinition()` from this bundle would duplicate the
   resolution that change centralises, and is not done here.
   The unit a plain scalar resolves to is therefore the key's own, whichever group it was written
   through; no test here pins that, because it is core's resolution and not this bundle's.
   **Not fixed here:** core's `getFieldDefinitionFromKeyConfig()` drops the override, and the importer
   begins honouring it when core resolves definitions per group, not by this bundle calling
   `getEffectiveDefinition()` itself.
6. *The mapping editor offers classification store keys of types that cannot be stored.*
   `TransformationDataTypeService` maps `geoPoint`, `geoBounds`, `geoPolygon`, `geoPolyline`,
   `hotspotimage` and `imageGallery` to pimcore types, and
   `ClassificationStoreDataTypeService::listClassificationStoreKeyList()` offered classification store
   keys filtered by exactly that map — but none of those types is in the derived set above, because
   none normalises to a single value and none has a classification store marshaller.
   **Resolved here:** the key list no longer offers a key whose type the engine behind the store
   cannot hold. The set is asked of core at runtime (`KeyTypeSupport::isHeldInValueColumns()` for a
   store whose engine does not offer structured values) and no type name is listed in this bundle, so
   a type core adds or drops changes the list without an edit here. On a store whose engine holds
   structured values every key is still offered.
   Core is asked about the key's shape rather than its type name: a `multiValue` key's type column
   reads `multiValue` whatever it wraps, and what it can be held in is what its delegate can be held
   in, so the question carries the `delegateDatatype` of the row. The same reading makes the key
   offered for what its delegate produces — without it a `multiValue` key is offered for no
   transformation result type at all, because `multiValue` is no transformation target type's field
   type. Both are pinned by `ClassificationStoreKeyListTest`.
7. *`Operator\Factory\InputQuantityValue` builds a quantity value out of an input it read as nothing,
   where `Operator\Factory\QuantityValue` returns null.* With a non-static unit source both operators
   read the `[value, unit]` pair out of an array, and
   `QuantityValueUnitSourceTrait::extractValueAndUnitId()` answers `[null, null]` for anything that is
   not one (`src/Mapping/Operator/Factory/QuantityValueUnitSourceTrait.php:64-66`).
   `QuantityValue::process()` then returns null for a pair carrying neither a quantity nor a unit
   (`src/Mapping/Operator/Factory/QuantityValue.php:35-38`) — the rule
   `ClassificationstoreBatch::buildKeyValue()` applies to the same pair shape inside an entry — while
   `InputQuantityValue::process()` has no such test and answers `new InputQuantityValue(null, null)`.
   That object is a value to every caller that tests for null and no value at all to
   `AbstractQuantityValue::isEmpty()` — `empty($data->getValue()) && empty($data->getUnitId())`
   (`models/DataObject/ClassDefinition/Data/AbstractQuantityValue.php:305-312`) — which is the rule
   `Direct` and both classification store targets ask of a key before skipping a write. A key holding
   one is therefore judged to hold nothing and is written over with `Write If Target Is Not Empty`
   off, which is the correct answer to the question as asked. It is what this audit's operator pass
   held for an `inputQuantityValue` key until the pass was configured with the `static` unit source a
   one-column probe can carry.
   **Not fixed here:** returning null there changes what every import through that operator writes,
   `Direct` entries included, and no stored mapping can reach the case — a single source column is
   `default` and `InputQuantityValue::evaluateReturnType()` refuses that input type unless the unit
   source is static, where the scalar IS read. The asymmetry is recorded, not shipped.

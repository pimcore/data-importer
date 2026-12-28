---
name: data-importer-configuration
description: >-
  Read and propose Pimcore Data Importer configurations — the document shape, the order the
  sections depend on each other in, and the mistakes that only show up when an import runs.
---

# Import configurations

An import configuration is one stored document describing a pipeline: where the file comes
from, how it is parsed, which object each row resolves to, how columns map onto fields, and
when it runs. It is configuration, not content — nothing you change here moves data until the
next import executes.

## The workflow

1. `list_import_configs` — find the exact name. Never guess one.
2. `get_import_config` — read the whole document. **Always.** You cannot propose a change to a
   document you have not read.
3. `propose_import_config` — send the **complete** document back with your changes applied.

Never ask the user to paste a configuration. If you need it, read it.

### Creating one

A name nothing is stored under creates a new configuration. Do not build it from memory:
read the closest existing one with `get_import_config`, change what the user asked for, and
propose it under the new name. It needs a loader, a file format, a target class and the four
resolver strategies — the tool says what is missing. A new configuration starts **inactive**
unless the user asked for it to run; say so.

## The document

| Section | What it holds |
|---|---|
| `general` | `name`, `type`, `active`, `description`, `group`. `active: false` means the import never runs. |
| `loaderConfig` | where the file comes from — `{type, settings}`; type is `asset`, `sftp`, `http`, `upload`, `push` or `sql`. Switching the type replaces the settings. `http`: `{"schema": "https://"}`, schema `https://` or `http://`; the address (`url`) is entered by a person in the editor, like the other loader credentials. |
| `interpreterConfig` | how it is parsed — `{type, settings}`; type is `csv`, `json`, `xlsx`, `xml` or `sql`. |
| `resolverConfig` | which object a row becomes — `loadingStrategy`, `createLocationStrategy`, `locationUpdateStrategy`, `publishingStrategy`, each `{type, settings}`. |
| `processingConfig` | `executionType`, `stopOnError`, `idDataIndex`, `doDeltaCheck`, `cleanup: {doCleanup, strategy}`. Delta check and cleanup only work with an `idDataIndex`; `cleanup.strategy` only while `cleanup.doCleanup` is true — change the switch together with the setting. |
| `mappingConfig` | a **list**, one entry per column mapping (below). |
| `executionConfig` | `scheduleType` and `cronDefinition`. |
| `permissions` | who may use the configuration — `{user: [...], role: [...]}` (below). |

## Settings per type

`loaderConfig`, `interpreterConfig` and each resolver strategy are `{type, settings}`. Use exactly the keys
listed for the type: the import ignores any other key. Credentials are entered by a person in the editor.

| `loaderConfig.type` | `settings` |
|---|---|
| `asset` | `assetPath` |
| `upload` | `uploadFilePath` (set when a person uploads the file in the editor) |
| `http` | `schema`; a person enters `url` |
| `sftp` | `port`, `remotePath`; a person enters `host`, `username`, `password` |
| `push` | `ignoreNotEmptyQueue`; a person enters `apiKey` |
| `sql` | `connection`, `select`, `from`, `where`, `groupBy` |

| `interpreterConfig.type` | `settings` |
|---|---|
| `csv` | `skipFirstRow` (true when the first line is a header), `saveHeaderName`, `delimiter`, `enclosure`, `escape` |
| `json` | `path` (JMESPath to the list of records, empty when the document is the list) |
| `xlsx` | `skipFirstRow`, `sheetName` |
| `xml` | `xpath` (selects the records), `schema` |
| `sql` | `path` (leave it out) |

| `resolverConfig.loadingStrategy.type` | `settings` |
|---|---|
| `id`, `path` | `dataSourceIndex` |
| `attribute` | `dataSourceIndex`, `attributeName`, `language`, `includeUnpublished`, `path` |
| `notLoad` | none |

| `createLocationStrategy.type` and `locationUpdateStrategy.type` | `settings` |
|---|---|
| `staticPath` | `path` |
| `findParent` | `dataSourceIndex`, `findStrategy` (`id`, `path` or `attribute`), `fallbackPath`, `asVariant` (`true`, or `"on"` in older configurations); for `attribute` also `attributeDataObjectClassId`, `attributeName`, `attributeLanguage` |
| `findOrCreateFolder` | `dataSourceIndex`, `fallbackPath` |
| `noChange`, `doNotCreate` | none |

| `resolverConfig.publishingStrategy.type` | `settings` |
|---|---|
| `attributeBased` | `dataSourceIndex` |
| `alwaysPublish`, `noChangePublishNew`, `noChangeUnpublishNew` | none |

## Naming source columns

A resolver's `dataSourceIndex` is **one column, not a list**. A mapping entry's `dataSourceIndex` is a list.
How a column is named depends on the interpreter:

- `csv`: the header name only when `skipFirstRow` **and** `saveHeaderName` are both `true`. Otherwise the
  column number, starting at `0`.
- `xlsx`: the column number, starting at `0`.
- `json`, `xml`, `sql`: the name of the field in the record.

A header row in a CSV file, loading objects by name:

```yaml
interpreterConfig:
  type: csv
  settings: { skipFirstRow: true, saveHeaderName: true, delimiter: ';' }
resolverConfig:
  loadingStrategy:
    type: attribute
    settings: { dataSourceIndex: name, attributeName: name }
```

## Permissions

`permissions` holds two lists, one of users and one of roles. Each entry names a principal and
what it may do:

```yaml
permissions:
  role:
    - name: editor                   # matched by name, not by id
      read: true
      update: true
      delete: false
  user: []
```

Two rules, and neither bends:

- **Take names from `list_config_principals`.** An entry is matched by name against the
  logged-in user's own, so a name this installation does not have grants nothing and reads to a
  steward as though it does. Never invent one, and never guess an id.
- **Empty means open.** With both lists empty, everyone holding the Data Importer permission may
  use the configuration. Adding a single entry restricts it to what the lists name, so read the
  current document first — dropping an entry takes access away from somebody.

## Mappings

Each entry maps one source column onto one target field:

```yaml
label: mileage                       # what a person calls it
dataSourceIndex: [mileage]           # the column(s) in the source file
dataTarget:
  type: direct                       # direct | quantityValue | classificationstore | manyToManyRelation
  settings: { fieldName: saleInformation.SaleInformation.milage, language: '' }
transformationPipeline: []           # ordered transformers, applied before writing
mappingId: <uuid>                    # identity — see below
```

- **Keep `mappingId`.** It is the row's identity. Preserve it on every row you are not
  changing; a row that loses its id reads as "removed, then a different one added", and the
  reviewer sees a change nobody made. Only a genuinely new row gets a new id.
- **`dataSourceIndex` is a list** in a mapping entry, even for one column.
- **Send `mappingConfig` as a plain list** — not wrapped in a key of its own, not keyed by index.
- A target field must exist on the class the resolver writes to. Use the data-object tools to
  check a field name you are not certain of rather than inventing one.

## What to be careful about

- **Dropping a mapping does not clear data.** The attribute keeps whatever it holds; it simply
  stops being imported. Say so when you propose a removal.
- **Changing a `dataTarget.type`** — for example `direct` to `quantityValue` — changes how every
  future row is written. Mention the unit, and that existing values are not migrated.
- **`general.active`** is the on/off switch for the whole pipeline. Never flip it as a side
  effect of another change.
- **Never propose a run.** Starting an import is a separate, explicit action.
- **A copy has no preview data of its own.** The reviewer can load some inside the review (copy
  from the data source, or upload a file); you cannot, and a missing preview is not an error.

## Proposing

`propose_import_config` writes nothing. It opens a change set the user reviews field by field,
and only what they tick is applied. So:

- Send the complete document. Anything you omit keeps its current value, but a section you
  rewrite wholesale loses the parts you left out of it.
- A key that is not part of an import configuration is rejected, not stored. That is the tool
  telling you the document came from memory rather than from `get_import_config`.
- Every `type` (loader, interpreter, the resolver strategies, cleanup, data targets, transformation
  operators) must be one this installation has. A rejected value comes back with the allowed
  list — pick from it, never invent a name that sounds right.
- Give a one-sentence `summary` naming what actually changes — "Maps co2_emission and fuel_type,
  drops the additional-images mapping, moves the run to 03:00."
- End your turn after a successful proposal. The review widget appears on its own; do not
  describe the diff in chat, and do not ask whether to apply it.

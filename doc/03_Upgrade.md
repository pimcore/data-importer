# Update Notes

## Update to Version 2.4.10
### Security
- All actions of the Admin UI Classic data importer controllers (`/admin/pimcoredataimporter/...`) now require the
  `plugin_datahub_config` permission. Preview actions and actions for a specific configuration additionally require
  the `read` permission (`load-preview-data`, `load-column-headers`, `load-transformation-result`,
  `calculate-transformation-result-type`, `check-import-progress`, `has-import-file-uploaded`) or the `update`
  permission (`upload-preview`, `copy-preview`, `upload-import-file`, `start-import`, `cancel-execution`) on that
  configuration.
- The HTTP data source only accepts the schemas `http://` and `https://`.
- The SQL data source rejects `select`, `from`, `where` and `group by` fragments containing `;`. Remove trailing
  semicolons from existing SQL data source configurations.

## Update to Version 1.11
### General
- Added support of `doctrine/dbal` `v4`, dropped support of `doctrine/dbal` `v2`

## Update to Version 1.10
### General
- Dropped support of Pimcore 10, bumped minimum requirement of `pimcore/pimcore` to `^11.2`.

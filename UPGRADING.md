# Upgrading

Notes for administrators and developers. Changes for users are in the [changelog](CHANGELOG.md).

## 1.0.1

No changes to the database or the settings. The worker of 1.0.0 can stay.

## 1.0.0

First release. Nothing to upgrade.

### For developers

- Classes in `classes/local` are internal and can change in any release.
- The names of the exported files, their columns and the codes of the questions (`Q_<number>`) stay the same within 1.x.
- The exchange with the statistics worker has a version number (`format`). Update the worker together with the plugin.

# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

There is nothing to migrate, but performance data can move to the files on updating: see
[Upgrading to 1.3](README.md#upgrading-to-13).

### Added

- Performance data can be stored in log files: transactions and spans in `metrics/`, PHP profiles in `profiles/`, under
  `audit_file.path`, one JSON Lines file per UTC day, with the modes and pruning of the log directories. It suits small
  applications and development, up to about 100,000 records a day: the README has
  [figures](README.md#how-much-files-can-take). Schedule `elastic-audit:metrics:prune` and
  `elastic-audit:profiles:prune`.
- `php artisan elastic-audit:install` creates `metrics/` when performance monitoring is set up on the files, and
  `profiles/` when PHP profiles are too. `php artisan elastic-audit:health` checks the directories in use.

### Changed

- 1.3 requires `tsitsishvili/audit-core` ^1.5.
- With the Elasticsearch driver installed for performance data and `ACTIVITY_LOGS_DRIVER=file`, performance data moves
  to the files on updating, unless `ELASTIC_AUDIT_METRICS_DRIVER` is set or the published
  `config/elastic_audit_metrics.php` has `elasticsearch` as the default of its `driver` key (a copy without that key,
  or without a default, does not count). What decides is the first of the activity logs' storage and the HTTP logs'
  storage that can hold performance data, so with only the HTTP logs in files it moves too when the activity logs are in
  a database whose driver is older than 1.4, and moves again when that driver is updated. To keep it in Elasticsearch,
  set `ELASTIC_AUDIT_METRICS_DRIVER=elasticsearch` before updating either driver.
- An application that already had `ELASTIC_AUDIT_METRICS_ENABLED=true` but no store for its driver, so performance
  monitoring was off, starts capturing to the files on updating when they are its default; to prevent it, set the
  variable to `false` or name another driver in `ELASTIC_AUDIT_METRICS_DRIVER`.

## [1.2.0] - 2026-12-24

There is no storage step for this driver: it stores each record whole. Move queue workers to the new code with or before
the web processes, because no Elastic Audit job queued by the new code (HTTP log, activity, metrics or profile) can be
read by a worker on the old code. This covers the workers of every queue these settings name: `HTTP_LOGS_QUEUE`
(`http_logs.queue`), `ACTIVITY_LOGS_QUEUE` (`activity_logs.queue`), `ELASTIC_AUDIT_METRICS_QUEUE`
(`elastic_audit_metrics.queue`) and `ELASTIC_AUDIT_PROFILES_QUEUE` (`elastic_audit_metrics.profiles.queue`). Then set
`ELASTIC_AUDIT_SOURCE_APP` and publish the dashboard views again if you published them: audit-core's
[changelog](https://github.com/tsitsishvili/audit-core/blob/main/CHANGELOG.md) has the whole upgrade order.

### Added

- HTTP and activity logs can be filtered by source (`source`, `source_app` and `source_runtime`), the filter values list
  the source names, apps and runtimes, and both overviews count the records of each source. Records written before the
  upgrade have no source: they are listed as before, but no source filter or count includes them.

### Changed

- Requires `tsitsishvili/audit-core` ^1.4.

## [1.1.1] - 2026-12-24

No change to the package's PHP code or config.

### Added

- PHP 8.6 is supported and tested in CI. It needs Laravel 13: on PHP 8.6, Laravel 12 (through 12.78.0) fails as soon
  as a session starts, so CI leaves out the lowest-dependencies run there. The `^8.2` constraint already allowed
  PHP 8.6, and no code needed to change.

### Changed

- The README lists the Elastic Audit packages, links to the guides in audit-core that cover this driver, and says how
  to run the tests.

## [1.1.0] - 2026-12-22

### Changed

- Requires `tsitsishvili/audit-core` ^1.2, whose installer can fetch this driver.

## [1.0.0] - 2026-12-22

Requires `tsitsishvili/audit-core` ^1.1.

### Added

- The `file` storage driver for HTTP logs and activity logs: daily JSON Lines files under `storage/logs/audit`, with
  search, overview, filter values and pruning, so the dashboard and the MCP tools work without a database or
  Elasticsearch.
- `elastic-audit:install` offers **Log files** as a storage and creates the log directories.
- `elastic-audit:health` checks that the log directories can be written and are no more open than configured.
- Log directories and files are created readable only by the user that writes them (`0700` and `0600`), whatever the
  umask. `audit_file.permissions` sets other modes.

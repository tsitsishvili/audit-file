# Elastic Audit for log files

[![Tests](https://github.com/tsitsishvili/audit-file/actions/workflows/tests.yml/badge.svg)](https://github.com/tsitsishvili/audit-file/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/tsitsishvili/audit-file)](https://packagist.org/packages/tsitsishvili/audit-file)
[![License](https://img.shields.io/packagist/l/tsitsishvili/audit-file)](LICENSE)

`tsitsishvili/audit-file` is the file storage driver for
[Elastic Audit](https://github.com/tsitsishvili/audit-core#readme). It stores HTTP and activity audit logs and
performance data (metrics, profiles and the spans on the trace page) in daily JSON Lines files, with no database tables
and no Elasticsearch. It requires
[`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) `^1.5`, which Composer installs with it.

Use it for a small application on one server, or when another tool collects the files. The dashboard and the MCP tools
work, but every read scans the files of the days it covers, so it slows down as they grow. For more than a few thousand
records a day, or more than one server, use the
[database](https://github.com/tsitsishvili/audit-database#readme) or
[Elasticsearch](https://github.com/tsitsishvili/elastic-audit#readme) driver. For performance monitoring, files suit
small applications and development; see [Performance data](#performance-data).

## Packages

Elastic Audit is one core and three storage drivers, each in its own repository:

| Package | Role |
|---|---|
| [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) | The core: capture, redaction, queued writes, dashboards, the MCP server, the installer and the health command |
| [`tsitsishvili/elastic-audit`](https://github.com/tsitsishvili/elastic-audit#readme) | The Elasticsearch driver, for logs and performance data |
| [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database#readme) | The database driver: MySQL, MariaDB, PostgreSQL or SQLite |
| [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file#readme) | The file driver: daily JSON Lines files on one server. This repository |

## Install

```bash
composer require tsitsishvili/audit-file
php artisan elastic-audit:install
```

The installer asks which features to set up and, when more than one driver is installed, where their data is stored.
For **Log files** it writes the driver to `.env`, publishes `config/audit_file.php` and creates the directories.
`--http-driver=file`, `--activity-driver=file` and `--metrics-driver=file` answer without asking; audit-core's README
lists the
[installer's options](https://github.com/tsitsishvili/audit-core/blob/main/README.md#installer). Starting from the core
alone, the installer can also fetch this package. To do it by hand instead:

1. Select the driver in `.env`. Activity logs are on by default, so set `ACTIVITY_LOGS_DRIVER=file` or
   `ACTIVITY_LOGS_ENABLED=false` even if you only want HTTP logs.

    ```dotenv
    HTTP_LOGS_DRIVER=file
    ACTIVITY_LOGS_DRIVER=file
    ```

    For performance monitoring, also set `ELASTIC_AUDIT_METRICS_ENABLED=true`; see
    [Performance data](#performance-data) for where its data goes.

2. Schedule pruning daily. Nothing else deletes expired records:

    ```php
    Schedule::command('http-logs:prune')->daily();
    Schedule::command('activity-logs:prune')->daily();
    Schedule::command('elastic-audit:metrics:prune')->daily();    // with performance monitoring
    Schedule::command('elastic-audit:profiles:prune')->daily();   // with PHP profiles
    ```

3. Check the directories with `php artisan elastic-audit:health`. Run it as the user the queue workers run as, because
   they write the files.

Then use the logging API as with any driver: `HttpLog::make(...)` for outgoing requests and `ActivityLog::record(...)`
or the `ActivityLoggable` trait for activity. See [Documentation](#documentation).

## The files

```text
storage/logs/audit/
  http/2026-12-16.jsonl
  activity/2026-12-16.jsonl
  metrics/2026-12-16.jsonl
  profiles/2026-12-16.jsonl
```

Each line is one record as JSON, the same document the other drivers store, in the file of the UTC day of its
`@timestamp`. A profile's line also has its id under `event_id`, the key the files are read by. Records are redacted
before they reach any driver, so the files hold no more than the dashboard shows; they still hold audit data, so keep
the directory out of the public directory.

The driver creates its directories with mode `0700` and its files with `0600`, whatever the umask, so only the user
that writes them can read them. When the dashboard runs as a different user from the queue workers, put both in one
group and set `audit_file.permissions` to `0750` and `0640`; a dashboard that may not read the files shows an error,
not an empty list. Directories and files that already exist keep their modes, and `elastic-audit:health` reports a
directory that is more open than the config allows.

- Files are only appended to. A record written again (a retried job) adds a line, and reads use the last one.
- A record JSON can't hold as it is still gets its line: arrays nested more than 1,000 levels deep are cut to 64 levels
  with a note in place of the rest, and `INF` and `NAN` are written as their names.
- `http-logs:prune`, `activity-logs:prune`, `elastic-audit:metrics:prune` and `elastic-audit:profiles:prune` rewrite
  the files that hold expired records and delete the ones left empty. A record with no `retention_days` is kept forever.
- Writers and pruning take turns through a `.lock` file in each directory, using `flock`. Use a local disk: file locks
  are unreliable on some network file systems.
- Do not rotate these files with logrotate or edit them while the application runs; pruning replaces the need.

## Performance data

Transactions and spans go to `metrics/` and PHP profiles to `profiles/`, under `audit_file.path`, one JSON Lines file
per UTC day, with the modes and pruning of the log directories. The
[Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md) covers enabling and capture.

No driver setting is needed when this is the storage the logs use. `ELASTIC_AUDIT_METRICS_DRIVER=file` forces it. The
guide gives the [order of the default](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#the-default):
with the Elasticsearch driver also installed, for example, an unset `ACTIVITY_LOGS_DRIVER` keeps performance data in
Elasticsearch.

Files suit small applications and development, within these limits:

- The overview, transactions and functions pages read all the records in their time window, and the functions page
  also reads the window before it. To compute exact percentiles the store keeps the duration of every transaction or
  function call in the window in memory, so both time and memory grow with the amount of data in the window.
- Every query, cache call and outgoing request of a sampled transaction is a record. Control the volume with the
  sampling rates, the minimum durations and the retention settings.
- Schedule `elastic-audit:metrics:prune` and `elastic-audit:profiles:prune` daily. Nothing else deletes expired
  records.
- With more than one server, each sees only its own files.

Performance figures differ from the Elasticsearch driver's in these ways, on top of the
[differences that apply to logs](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#differences-from-the-other-drivers)
(the Metrics Guide [compares the storages](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#differences-between-storages)):

- Percentiles are exact (nearest rank), per chart bucket too: the overview chart has its p95 line and a function's
  trend shows p75 per bucket.
- A function trend moves from hours to days on a long window, and past 50,000 trend points in all the functions page
  shows its figures without trends.
- Function and transaction names are compared exactly, while the `name` filter ignores case.
- The filter lists (types and services) come from the latest 7 days that have a file.
- The trace page reads every day file for the trace id.

## Limits

- Each server reads and writes its own files. The dashboard on one server does not show another server's records.
- A search or overview reads every file in its date range; without a range it reads them all. The filter dropdowns
  list values from the latest 7 days that have a file. A value older than that can still be filtered by typing it in
  the URL or through the MCP tools.
- Sorting keeps one small entry per matching record in memory, so a search across a very large history can run out of
  memory. Narrow the date range.

## Configuration

| Env variable | Config key | Default |
|---|---|---|
| `HTTP_LOGS_DRIVER` | `http_logs.driver` | `elasticsearch` |
| `ACTIVITY_LOGS_DRIVER` | `activity_logs.driver` | `elasticsearch` |
| `ELASTIC_AUDIT_METRICS_DRIVER` | `elastic_audit_metrics.driver` | none, [where the logs go](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#the-default) |
| `AUDIT_FILE_PATH` | `audit_file.path` | `storage/logs/audit` |
| none | `audit_file.permissions.directory` | `0700` |
| none | `audit_file.permissions.file` | `0600` |

Publish the config with `php artisan vendor:publish --tag=audit-file-config`.

## Upgrading to 1.3

1.3 requires `tsitsishvili/audit-core` 1.5 and stores performance data in two new directories, `metrics/` and
`profiles/`. There is nothing to migrate: `php artisan elastic-audit:install` creates them when you set up performance
monitoring and PHP profiles on files, and otherwise the first write does.

**Performance data in Elasticsearch, activity logs in files?** If the Elasticsearch driver is installed for your
performance data and `ACTIVITY_LOGS_DRIVER` is `file`, that data moves to the files when you update to this version,
unless `ELASTIC_AUDIT_METRICS_DRIVER` is set or your published `config/elastic_audit_metrics.php` has `elasticsearch`
as the default of its `driver` key. To check, open the file and look for this line:

```php
'driver' => env('ELASTIC_AUDIT_METRICS_DRIVER', 'elasticsearch'),
```

A copy without a `driver` key, or with no default on that line, does not keep the data in Elasticsearch. To keep it
there, set `ELASTIC_AUDIT_METRICS_DRIVER=elasticsearch` before updating. An application with only its HTTP logs in files
does not move.

## Documentation

The guides live in [audit-core](https://github.com/tsitsishvili/audit-core#readme), because every driver shares them:

- [File Storage](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#file-storage): this driver's place
  in the Audit Logs guide, next to
  [Database Storage](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#database-storage) and
  [Elasticsearch](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#create-elasticsearch-index).
- [Audit Logs Guide](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md): logging outgoing requests and
  incoming callbacks, the
  [configuration reference](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#configuration-reference),
  redaction, queues, the dashboard and
  [troubleshooting](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#troubleshooting).
- [Activity Logs Guide](https://github.com/tsitsishvili/audit-core/blob/main/ACTIVITY_LOGS.md): manual logging, the
  `ActivityLoggable` trait and the activity dashboard.
- [MCP Server Guide](https://github.com/tsitsishvili/audit-core/blob/main/MCP.md): the optional read-only MCP server.
  Its tools read from this driver too.
- [Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md): performance monitoring, its capture
  settings and dashboard. This driver can be its store; see [Performance data](#performance-data).
- [Agent Guide](https://github.com/tsitsishvili/audit-core/blob/main/AGENTS.md): the rules for AI coding agents
  integrating Elastic Audit.

Other storage: [audit-database](https://github.com/tsitsishvili/audit-database#readme) for MySQL, MariaDB, PostgreSQL
or SQLite, and [elastic-audit](https://github.com/tsitsishvili/elastic-audit#readme) for Elasticsearch. Records are
never moved between stores: switching a subsystem to another driver starts it on an empty store.

Project documents:

- [Changelog](CHANGELOG.md)
- audit-core's [Contributing guide](https://github.com/tsitsishvili/audit-core/blob/main/CONTRIBUTING.md) and
  [Coding Standards](https://github.com/tsitsishvili/audit-core/blob/main/CODING_STANDARDS.md), which cover the drivers
  too

## Development

```bash
composer update
composer test           # phpunit, on temporary directories
composer analyse        # phpstan
composer format:test    # pint
```

To work against a local checkout of audit-core, see its
[Contributing guide](https://github.com/tsitsishvili/audit-core/blob/main/CONTRIBUTING.md#local-setup).

## License

MIT.

# Elastic Audit for log files

[![Tests](https://github.com/tsitsishvili/audit-file/actions/workflows/tests.yml/badge.svg)](https://github.com/tsitsishvili/audit-file/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/tsitsishvili/audit-file)](https://packagist.org/packages/tsitsishvili/audit-file)
[![License](https://img.shields.io/packagist/l/tsitsishvili/audit-file)](LICENSE)
[![PHP](https://img.shields.io/packagist/dependency-v/tsitsishvili/audit-file/php?logo=php&logoColor=white&color=777BB4)](https://packagist.org/packages/tsitsishvili/audit-file)
[![Laravel](https://img.shields.io/packagist/dependency-v/tsitsishvili/audit-core/laravel/framework?label=laravel&logo=laravel&logoColor=white&color=FF2D20)](https://packagist.org/packages/tsitsishvili/audit-core)
[![Log files](https://img.shields.io/badge/log%20files-JSON%20Lines-64748B)](#the-files)

`tsitsishvili/audit-file` is the file storage driver for
[Elastic Audit](https://github.com/tsitsishvili/audit-core#readme). It stores HTTP and activity audit logs in daily JSON
Lines files, with no database tables and no Elasticsearch. It requires
[`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) `^1.4`, which Composer installs with it.

Use it for a small application on one server, or when another tool collects the files. The dashboard and the MCP tools
work, but every read scans the files of the days it covers, so it slows down as they grow. For more than a few thousand
records a day, or more than one server, use the
[database](https://github.com/tsitsishvili/audit-database#readme) or
[Elasticsearch](https://github.com/tsitsishvili/elastic-audit#readme) driver. Performance monitoring (metrics, profiles
and the spans on the trace page) needs the Elasticsearch driver.

## Packages

Elastic Audit is one core and three storage drivers, each in its own repository:

| Package | Role |
|---|---|
| [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) | The core: capture, redaction, queued writes, dashboards, the MCP server, the installer and the health command |
| [`tsitsishvili/elastic-audit`](https://github.com/tsitsishvili/elastic-audit#readme) | The Elasticsearch driver, and the metrics and profile store behind performance monitoring |
| [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database#readme) | The database driver: MySQL, MariaDB, PostgreSQL or SQLite |
| [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file#readme) | The file driver: daily JSON Lines files on one server. This repository |

## Install

```bash
composer require tsitsishvili/audit-file
php artisan elastic-audit:install
```

The installer asks which subsystems to set up and, when more than one driver is installed, where each is stored. For
**Log files** it writes the driver to `.env`, publishes `config/audit_file.php` and creates the log directories.
`--http-driver=file` and `--activity-driver=file` answer without asking; audit-core's README lists the
[installer's options](https://github.com/tsitsishvili/audit-core/blob/main/README.md#installer). Starting from the core
alone, the installer can also fetch this package. To do it by hand instead:

1. Select the driver in `.env`. Activity logs are on by default, so set `ACTIVITY_LOGS_DRIVER=file` or
   `ACTIVITY_LOGS_ENABLED=false` even if you only want HTTP logs.

    ```dotenv
    HTTP_LOGS_DRIVER=file
    ACTIVITY_LOGS_DRIVER=file
    ```

2. Schedule pruning daily. Nothing else deletes expired records:

    ```php
    Schedule::command('http-logs:prune')->daily();
    Schedule::command('activity-logs:prune')->daily();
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
```

Each line is one record as JSON, the same document the other drivers store, in the file of the UTC day of its
`@timestamp`. Records are redacted before they reach any driver, so the files hold no more than the dashboard shows;
they still hold audit data, so keep the directory out of the public directory.

The driver creates its directories with mode `0700` and its files with `0600`, whatever the umask, so only the user
that writes them can read them. When the dashboard runs as a different user from the queue workers, put both in one
group and set `audit_file.permissions` to `0750` and `0640`; a dashboard that may not read the files shows an error,
not an empty list. Directories and files that already exist keep their modes, and `elastic-audit:health` reports a
directory that is more open than the config allows.

- Files are only appended to. A record written again (a retried job) adds a line, and reads use the last one.
- A record JSON can't hold as it is still gets its line: arrays nested more than 1,000 levels deep are cut to 64 levels
  with a note in place of the rest, and `INF` and `NAN` are written as their names.
- `http-logs:prune` and `activity-logs:prune` rewrite the files that hold expired records and delete the ones left
  empty. A record with no `retention_days` is kept forever.
- Writers and pruning take turns through a `.lock` file in each directory, using `flock`. Use a local disk: file locks
  are unreliable on some network file systems.
- Do not rotate these files with logrotate or edit them while the application runs; pruning replaces the need.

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
| `AUDIT_FILE_PATH` | `audit_file.path` | `storage/logs/audit` |
| none | `audit_file.permissions.directory` | `0700` |
| none | `audit_file.permissions.file` | `0600` |

Publish the config with `php artisan vendor:publish --tag=audit-file-config`.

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
- [Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md): performance monitoring, which needs
  the [Elasticsearch driver](https://github.com/tsitsishvili/elastic-audit#performance-monitoring-storage) as its store.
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

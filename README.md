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
HTTP and activity log records a day, or more than one server, use the
[database](https://github.com/tsitsishvili/audit-database#readme) or
[Elasticsearch](https://github.com/tsitsishvili/elastic-audit#readme) driver. Performance monitoring writes far more
records than the logs do, and files hold them for small applications and development, up to about 100,000 a day; see
[Performance data](#performance-data) for the figures.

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
    [Performance data](#performance-data) for where its data goes and how much of it files can take. If your published
    `config/elastic_audit_metrics.php` has `elasticsearch` as the default of its `driver` line, as copies from before
    audit-core 1.5 do, also set `ELASTIC_AUDIT_METRICS_DRIVER=file` or remove that default; otherwise nothing is stored
    in files.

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

No driver setting is needed when this is the storage the logs use, with one exception. Before audit-core 1.5,
`php artisan vendor:publish --tag=elastic-audit` published a `config/elastic_audit_metrics.php` with this line:

```php
'driver' => env('ELASTIC_AUDIT_METRICS_DRIVER', 'elasticsearch'),
```

If yours has that default, set `ELASTIC_AUDIT_METRICS_DRIVER=file` or remove the default from the line. Until you do,
performance data is meant for Elasticsearch, and without the Elasticsearch driver nothing is captured
(`elastic-audit:health` reports it).

`ELASTIC_AUDIT_METRICS_DRIVER=file` always selects the files. The guide gives the
[order of the default](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#the-default): with the
Elasticsearch driver also installed, for example, an unset `ACTIVITY_LOGS_DRIVER` keeps performance data in
Elasticsearch.

### How much files can take

Files suit small applications and development. Every sample rate for transactions and spans defaults to 1.0 with no
minimum duration, so every query, cache call and outgoing request of every request is a record: 5,000 requests a day
with a dozen spans each make about 65,000 records a day.

A page reads every record of the days in its window, so its time grows with them:

| Records in the day files read | 10 thousand | 100 thousand | 1 million |
|---|---|---|---|
| Overview page | 0.06 s | 0.6 s | 5.8 s |
| Functions page | 0.08 s | 0.8 s | 5.8 s |
| Transactions page | 0.06 s | 0.5 s | 4.7 s |
| Trace page | 0.02 s | 0.2 s | 1.3 s |
| Most memory a page added | 1 MB | 10 MB | 42 MB |

These are the store's reads for each page, without rendering, measured on one laptop with an SSD (Apple M1 Pro,
PHP 8.4 on the command line, no Xdebug). The records were generated: about 820 bytes a line, one transaction and one
function call in every 13, spread over 2 days for the first two columns and 10 for the last. The functions page's
records are those of both windows it compares. A slower server takes longer.

- **Time range.** At 65,000 records a day the 24-hour range is comfortable, 7 days (about half a million records) is
  slow, and 30 days (about 2 million) or 90 can pass PHP's time limit. These ranges are worked out from the table above
  (records a day times days), not measured. The functions page also reads the window before the chosen one, and reads a
  window a second time when a function is listed in only one of the two.
- **Transactions.** The list has no time window unless From and To are set, so by default it reads every day that is
  still kept. Its filter lists read the latest 7 day files.
- **Memory.** Reading a day file keeps a small entry for every line in it, whatever the filters, so one very large day
  file is the first thing to break. With PHP's default limit of 128 MB, a file of 500 thousand lines could still be
  read and one of 600 thousand could not: every page that reads that day, and the prune command, run out of memory.
  Both limits were found in a bare PHP script; a Laravel request has less room, because the framework and the
  application use part of the limit first. The durations behind the exact percentiles, and an entry for each listed
  transaction, come on top.
- **What it looks like.** A page that runs out of time or memory is an error page from PHP or the web server (a 500 or a
  gateway timeout), not a message on the dashboard.

So before you choose files for performance data, lower the sample rates or set `min_duration_ms` for the busy kinds of
record (for example `ELASTIC_AUDIT_METRICS_HTTP_SAMPLE_RATE=0.1` or `ELASTIC_AUDIT_METRICS_QUERIES_MIN_DURATION_MS=10`),
keep `ELASTIC_AUDIT_METRICS_RETENTION_DAYS` short (the default is 30), and treat about 100,000 records a day as the
ceiling. Past that, use the [database driver](https://github.com/tsitsishvili/audit-database#readme).

Also:

- Schedule `elastic-audit:metrics:prune` and `elastic-audit:profiles:prune` daily. Nothing else deletes expired
  records.
- With more than one server, each sees only its own files.

### Differences in the figures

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
- Reading a day file keeps one small entry per line of it in memory, whatever the filters, and sorting keeps one per
  matching record of the whole search. A very large day file, or a search across a very large history, can run out of
  memory. A narrower date range helps with the history, but not with a day file that is too large;
  [How much files can take](#how-much-files-can-take) has figures.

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

**To store performance data in the files,** no driver setting is needed when the logs are there, unless your published
`config/elastic_audit_metrics.php` has `elasticsearch` as the default of its `driver` line, as copies from before
audit-core 1.5 do. Then set `ELASTIC_AUDIT_METRICS_DRIVER=file` or remove that default. Read
[How much files can take](#how-much-files-can-take) first.

**Performance monitoring already enabled, but with no storage?** An application with
`ELASTIC_AUDIT_METRICS_ENABLED=true` and no store for its driver captured nothing until now. If its performance data
goes to the files by default, it starts capturing when you update. To prevent that, set
`ELASTIC_AUDIT_METRICS_ENABLED=false` or name another driver in `ELASTIC_AUDIT_METRICS_DRIVER`.

**Performance data in Elasticsearch, activity logs in files?** If the Elasticsearch driver is installed for your
performance data and `ACTIVITY_LOGS_DRIVER` is `file`, that data moves to the files when you update to this version,
unless `ELASTIC_AUDIT_METRICS_DRIVER` is set or your published `config/elastic_audit_metrics.php` has `elasticsearch`
as the default of its `driver` key. To check, open the file and look for this line:

```php
'driver' => env('ELASTIC_AUDIT_METRICS_DRIVER', 'elasticsearch'),
```

A copy without a `driver` key, or with no default on that line, does not keep the data in Elasticsearch. To keep it
there, set `ELASTIC_AUDIT_METRICS_DRIVER=elasticsearch` before updating this driver or the database driver.

What decides is the first of the activity logs' storage and the HTTP logs' storage that can hold performance data. With
only the HTTP logs in files, the data stays in Elasticsearch while the activity logs are there too. It moves to the
files when the activity logs are in a database whose driver is too old to hold performance data (audit-database before
1.4), and moves again, to the database, when that driver is updated.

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

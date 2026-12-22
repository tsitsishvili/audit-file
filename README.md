# Elastic Audit for log files

`tsitsishvili/audit-file` is the file storage driver for [Elastic Audit](https://github.com/tsitsishvili/audit-core).
It stores HTTP and activity audit logs in daily JSON Lines files, with no database tables and no Elasticsearch. It
requires [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core), which Composer installs with it.

Use it for a small application on one server, or when another tool collects the files. The dashboard and the MCP tools
work, but every read scans the files of the days it covers, so it slows down as they grow. For more than a few thousand
records a day, or more than one server, use the
[database](https://github.com/tsitsishvili/audit-database) or
[Elasticsearch](https://github.com/tsitsishvili/elastic-audit) driver. Metrics, profiles and the trace page need the
Elasticsearch driver.

## Install

```bash
composer require tsitsishvili/audit-file
php artisan elastic-audit:install
```

The installer asks which subsystems to set up and, when more than one driver is installed, where each is stored. For
**Log files** it writes the driver to `.env`, publishes `config/audit_file.php` and creates the log directories.
`--http-driver=file` and `--activity-driver=file` answer without asking. To do it by hand instead:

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

## More

The guides for HTTP and activity logs live in [audit-core](https://github.com/tsitsishvili/audit-core#readme).

## License

MIT.

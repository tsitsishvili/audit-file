# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

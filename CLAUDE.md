# CLAUDE.md — moosh2

## Project Overview

**moosh2** is a rewrite of [Moosh (Moodle Shell)](https://github.com/tmuras/moosh) using Symfony Console 7.x. It provides CLI commands for managing Moodle installations. Licensed under GNU GPL v3+.

- **PHP**: >= 8.3
- **Moodle**: >= 5.2
  - **Main dependency**: symfony/console ^7.0
- **Entry points**: `php moosh.php` or `php bin/moosh`

## Repository Structure

```
src/
├── Application.php              # Main Symfony Application, command registration
├── Attribute/
│   └── SinceVersion.php         # PHP attribute for Moodle version gating
├── Bootstrap/
│   ├── BootstrapLevel.php       # Enum: None, Config, Full, FullNoCli, DbOnly, FullNoAdminCheck
│   ├── MoodleBootstrapper.php   # Handles Moodle bootstrap lifecycle
│   ├── MoodlePathResolver.php   # Walks directory tree to find Moodle root
│   └── MoodleVersion.php        # Parses version.php, provides version comparison
├── Command/
│   ├── BaseCommand.php          # Abstract base — bootstraps Moodle then calls handle()
│   ├── BaseHandler.php          # Abstract base for version-specific handlers
│   └── Course/
│       ├── CourseListCommand.php     # course:list command
│       ├── CourseList52Handler.php   # Moodle 5.2 implementation
│       └── CourseListHelperTrait.php # Shared course query helpers
└── Output/
    └── ResultFormatter.php      # Renders table/CSV/JSON output
tests/
    └── test_course_list.sh      # Integration test (requires live Moodle + PostgreSQL)
```

## Common Commands

```bash
# Install dependencies
composer install

# Run the tool against a Moodle installation
php moosh.php course:list --moodle-path=/path/to/moodle

# Run integration tests (requires MOODLE_DIR pointing to a working Moodle)
MOODLE_DIR=/path/to/moodle bash tests/test_course_list.sh
```

There is no unit test suite or linter configured yet. No Makefile.

## Architecture & Conventions

### Command Pattern

Every command follows this structure:

1. **Command class** extends `BaseCommand` — sets name, description, bootstrap level
2. **Handler classes** extend `BaseHandler` — implement version-specific logic
3. Command delegates `configure()` and `handle()` to the appropriate handler based on detected Moodle version
4. `BaseCommand::execute()` handles Moodle bootstrapping before calling `handle()`

### Version-Specific Dispatch

- `Application` detects Moodle version early (constructor, before command registration)
- Handler naming: `{CommandName}{MajorMinor}Handler.php` (e.g., `CourseList52Handler.php`)
- `52` handlers are the default. When Moodle 5.3 needs different code, add `{Name}53Handler.php` (usually extending the `52` one) and dispatch in `resolveHandler()` with `$moodleVersion->isAtLeast('5.3')`; see `CourseDeleteCommand`
- Commands that work only in a newer Moodle have the `#[SinceVersion('5.3')]` attribute on the command class and only a `53` handler; see `ApiTokenCreateCommand`

### Bootstrap Levels

Commands declare a `BootstrapLevel` enum value controlling how deeply Moodle is initialized:
- `None` — no Moodle includes
- `Config` — config.php only (ABORT_AFTER_CONFIG)
- `Full` — standard full CLI bootstrap (defines CLI_SCRIPT; sessions are NOT started)
- `FullNoCli` — browser context (no CLI_SCRIPT; Moodle starts a session). Used by `admin:login` and `user:login`
- `DbOnly` — database only
- `FullNoAdminCheck` — full without admin check (default for most read-only commands)

Handlers can override the command's bootstrap level by implementing `getBootstrapLevel()` on `BaseHandler` (returns `?BootstrapLevel`, default `null`). When a handler returns a non-null value, it takes precedence over the command's `$bootstrapLevel` property. Commands must override `getActiveHandler()` on `BaseCommand` for this to work.

### Output Formatting

`ResultFormatter` supports three formats via `--output` / `-o`:
- `table` — ASCII table (default)
- `csv` — quoted CSV
- `json` — pretty-printed JSON

### Global CLI Options

- `--moodle-path` / `-p` — path to Moodle directory
- `--user` / `-u` — Moodle user (default: admin)
- `--no-login` / `-l` — skip login
- `--no-user-check` — skip data ownership check
- `--output` / `-o` — output format (table, csv, json)
- `--run` — execute write operations (without it, write commands show a dry-run preview)

## Coding Style

- PHP 8.3+ features: enums, readonly properties, named arguments, match expressions, attributes
- Type hints on all parameters and return types
- One class per file, PSR-4 autoloading (`Moosh2\` namespace)
- PascalCase classes, camelCase methods, colon-separated command names (`course:list`)
- Command names use **singular nouns**: `course:list`, `user:info`, `plugin:usage` (not `courses:list` or `plugins:usage`)
- PHPDoc copyright/license headers on all files
- No dev tooling (phpunit, phpcs) configured yet — keep changes manually consistent

## Command naming

Command names follow the pattern:
category:command-name

That is category, then : then command name with each word split with -
For example:
quiz:question-add


## Adding a New Command

1. Create a directory under `src/Command/` for the command group (e.g., `User/`)
2. Create `{Name}Command.php` extending `BaseCommand` — set bootstrap level, name, description
3. Create handler `{Name}52Handler.php` extending `BaseHandler`
4. Optionally create a helper trait for shared logic
5. Register the command in `Application::registerCommands()`
6. Add integration tests in `tests/`

## Testing

Integration tests use a local Moodle instance. Set `MOODLE_DIR` to the Moodle installation parent directory (the one containing `public/`).

```bash
MOODLE_DIR=/var/www/html/moodle52 bash tests/test_course_list.sh
```

The directory has to be named `moodle52` or `moodle53`: the name selects the test data in `tests/test_data_setup_*`. The database and the dataroot of that site are ERASED by `tests/clear.sh`.

Test scripts source `tests/common.sh` which provides `run_moosh`, `assert_output_contains`, and other helpers. The `run_moosh` function captures output in `$OUT` — never pipe `run_moosh` through other commands (it runs in a subshell and `$OUT` won't propagate). Instead, call `run_moosh` first, then extract from `$OUT`:

```bash
# WRONG — $OUT won't be updated:
run_moosh some:command -o csv | grep foo | cut -d, -f1

# RIGHT:
run_moosh some:command -o csv
VALUE=$(echo "$OUT" | grep foo | cut -d, -f1)
```

Always run the relevant test script after making changes to verify no regressions.

## Bash Command Style

Never chain commands with && or ; operators. Run them as separate bash calls instead.


## Releasing new version


---
name: ai-runtime-debugging
description: "Inspects Spryker runtime state with temporary debug logs the agent reads back, or with XDebug breakpoints. Use when code does something unexplained or debug output is not visible."
---

# AI Runtime Debugging in Spryker

All host paths in this skill are written **relative to the project root** (the directory containing `docker/sdk` and `composer.json`). Run shell snippets from that directory. Container paths (anything starting with `/data/`) are absolute inside the Docker container.

## Overview

`error_log()` and `var_dump()` are useless here — output disappears into Docker containers you can't see. Use one of three techniques, each with its own detail file in this folder:

| Technique | Use when | Effort | Detail file |
|---|---|---|---|
| **Logging** (LoggerTrait / `file_put_contents`) | You need a trace of values across many code paths, or to confirm a code path is reached at all | Low — edit one line, run, read file | [`logging.md`](logging.md) |
| **XDebug step-debug** | You need to walk the call stack interactively, inspect locals at a paused breakpoint, evaluate ad-hoc expressions | Medium — needs a DBGp-MCP bridge installed (PHPStorm plugin or standalone) | [`step-debug.md`](step-debug.md) |
| **Narrow test runs** | Debugging through tests; want one method instead of the whole suite | Low | [`test-narrowing.md`](test-narrowing.md) |

**Default to logging.** Use step-debug only when you genuinely need to pause execution. Test-narrowing is independent — useful whenever you run tests, even outside debugging.

## Decision tree

```
Is the question "what is this variable / does this code run / what's the
flow"?  →  logging.md
Is the question "I need to pause and inspect locals interactively"?
                                       →  step-debug.md (check MCP bridge first)
Is the question "how do I run just this one test"?
                                       →  test-narrowing.md
```

When in doubt, start with logging — it works without setup and answers most questions.

## Universal cleanup checklist (run before declaring work done)

Whatever technique you used, sweep before the next stage of your workflow.

**Locations.** `<DEBUG-CLEANUP>` is `<skill-dir>/scripts/ai-debug-cleanup.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute it inline as a literal path; never set a shell variable and never `cd`. `php <DEBUG-CLEANUP> --help` gives the flags, output and exit codes.

1. Run `php <DEBUG-CLEANUP>` from the project root (add `--base <the branch point>` when the branch already has commits). It lists, with `file:line`, in `src/` and `tests/`: the `[AI-DEBUG]` lines and the `ai-debug.log` fallback writes (logging.md), the `LoggerTrait` lines added in a file whose logger calls all carry the tag, and the `@group AITestCase` tags (test-narrowing.md); under TO CHECK, each file with an added `LoggerTrait` that also logs without the tag; or it prints `clean`. Exit 0 clean, 1 hits or a file to check; every line is in `.ai-dev/ai-debug-cleanup.md`. It deletes nothing.
2. Breakpoints set via MCP bridge (step-debug.md) — call `<list_breakpoints>` + `<remove_breakpoint>`.
3. Stop Spryker with `-x` and restart without it (step-debug.md) — Xdebug is slow/breaks workers.

Any hit → remove that change (or `git checkout --` the file if every change in it was instrumentation), then run the check again until it prints `clean`. For each file under TO CHECK, check whether the trait and its log lines are part of the feature: if they were added for debugging, remove them and run the check again; if they are part of the feature, run it again with `--keep <file>`. Treat leftover instrumentation as a blocker: it must not reach a commit, a code review, or production.

## How to verify this skill in a fresh session

Sanity-check before trusting the detail files:

```bash
# 1. LoggerTrait still exists in the documented location?
test -f vendor/spryker/log/src/Spryker/Shared/Log/LoggerTrait.php && echo OK

# 2. File-path constants still wired the same way?
grep -n 'LOG_FILE_PATH' config/Shared/common/config_logs-files.php

# 3. FPM container still routes to stderr? (substitute a real container name from `docker ps`)
docker exec <yves-container-name> sh -c 'env | grep SPRYKER_LOG'
# Expect: SPRYKER_LOG_STDERR=php://stderr

# 4. docker/sdk -x flag still documented?
docker/sdk --help 2>&1 | grep -i xdebug
```

If any of these fails, the skill is stale — update the relevant detail file before continuing.

## Sources (verified against this codebase at 2026-05-11)

- Trait: `vendor/spryker/log/src/Spryker/Shared/Log/LoggerTrait.php`
- Factory + channel loaders: `vendor/spryker/log/src/Spryker/Shared/Log/LoggerFactory.php`, `LoggerConfig/LoggerConfigLoader{Default,Glue,Yves,Zed,ZedCli}.php`
- Constants: `vendor/spryker/log/src/Spryker/Shared/Log/LogConstants.php`
- File paths: `config/Shared/common/config_logs-files.php`
- Log level & channel plugins: `config/Shared/config_default.php` (search `LOGGER_CONFIG_`), `config/Shared/config_default-docker.dev.php` (line ~113)

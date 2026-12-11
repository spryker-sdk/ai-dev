# Conditional edit rules (Step 4)

## PHP version

- **Match the PHP syntax to the project's PHP version.** Read it from `composer.json` `config.platform.php`, else `require.php`, else the PHP image in the deploy file. Examples in this skill can use PHP 8.x syntax, for example typed class constants (8.3) or `readonly` properties (8.1). On an older version, write the older form.

## Identity, plugins and DI wiring

- **Identity and authorization values never travel through client-input channels.** No `$requestParameters` / query string / form payload as the carrier for who-the-caller-is. Derive identity server-side (session, customer client via DI) **in the layer that consumes it**. "One controller unsets/overwrites the parameter" is the named anti-pattern — core re-entrant paths and API Platform bypass any single controller, so the sanitization holds on one path out of several while a docblock claims it as an invariant. The resulting hole: any caller appending `?…-business-unit-id=<n>` reads another business unit's private data.
- **Never `new SomePlugin(...)` with constructor arguments inside business logic.** A stateful plugin is un-autowirable; the failure signature is Symfony DI throwing on the constructor argument → **HTTP 500 on every Back Office / backend-gateway route** (a severe outage; hand it to the diagnoser with this hint).
- **Wiring smoke check — unconditional, both bars.** After any edit to a DependencyProvider, `ApplicationServices.php`, or other DI/container wiring, **run `php <skill-dir>/../spryker-runtime/scripts/runtime.php smoke` before continuing.** It requests one Back Office and one backend-gateway route: exit 0 both answer 200; exit 1 another status stops the build right there instead of surfacing as a whole-project outage at verification; exit 2 the deploy file lacks the application. This check does not belong to any skippable phase.

## Workaround

- **Workaround = re-plan signal, not a comment.** If you catch yourself about to write code you'd describe as a *"workaround"*, *"non-obvious framework trick"*, *"we have to do this because Spryker..."*, or any wording that admits the chosen extension point doesn't fit — **stop**. The right answer is almost never *"write the workaround and explain it in a comment"*. Re-invoke `spryker-feature-expert` with a specific follow-up about the seam you're fighting (e.g. *"the post-execute hook doesn't see the form submission yet — what's the canonical pre-render extension point for this step?"*). Usually the canonical seam exists and the first research pass did not find it. Only after the expert confirms there is no clean seam do you proceed with the workaround; even then, the justification belongs in the PR description, never in an inline comment.

## Generated directories

- **Never add, remove, or edit any file inside generated directories** — `src/Generated/`, `src/Orm/`, and any `*/Generated/*` path. These are produced by codegen commands (`transfer:generate`, `propel:install`, scope-collection, IDE-auto-completion, etc.) and are rewritten on every Step 5 refresh; any manual edit is lost. **To change a transfer field**, edit `*.transfer.xml` in the project layer — the corresponding `src/Generated/Shared/Transfer/*.php` regenerates automatically. **To change an entity**, edit `*.schema.xml` in the project layer — the corresponding `src/Orm/Propel/*` regenerates automatically. **Self-correction signal:** if you find yourself about to `Edit` or `Write` a path under `src/Generated/` or `src/Orm/`, **stop** — you're editing the wrong file. Find the XML source instead.

## Runtime debugging

- **If you get stuck on *"why is this code doing X at runtime"* during the build** — and the answer isn't in the logs or DB state already — invoke the `ai-runtime-debugging` skill by its slash command. It teaches the `[AI-DEBUG]` tagged-log pattern (and optional XDebug step-debug if a debugger MCP is installed) for inspecting runtime state. Use sparingly; remove all instrumentation before Step 7b.

## Re-read the rule

- **Told a rule was not followed → open the rule and read it again before replying.** An answer from a remembered summary tends to defend the mistake instead of correcting it. The same applies after any long research phase: **before emitting a plan, re-read the step that governs it** — a sentence read early is not reliably recalled after a long run of findings.

## Instrumentation cleanup (Step 7b)

Strip every trace of debug instrumentation **before** static validation starts — otherwise phpstan or the reviewer flags it. Run from the project root:

```
php <skill-dir>/../ai-runtime-debugging/scripts/ai-debug-cleanup.php
```

Add `--base <the branch point>` when the branch has commits. It prints each `[AI-DEBUG]` line, `@group AITestCase` tag, `ai-debug.log` fallback write, added `.log` write (`file_put_contents` with `FILE_APPEND`, `error_log` type 3) and debug-only `LoggerTrait` line in `src/` and `tests/` with `file:line`, then under TO CHECK each file with an added `LoggerTrait` that also logs without the tag, or `clean`. Exit 0 clean; exit 1 hits, a file to check, or `incomplete` (the `LoggerTrait` check could not run: no git, or a `--base` that is not a commit). It deletes nothing.

- A hit → remove that line (or `git checkout --` the file when every change in it was instrumentation), then run the check again until it prints `clean`.
- A file under TO CHECK → when the trait and its log lines were added for debugging, remove them and run the check again; when they are part of the feature, run it again with `--keep <file>`.
- `incomplete` → fix the `--base` (or run in the git checkout) and run the check again.
- Removed code that affects autoload or DI → run Step 5 again.

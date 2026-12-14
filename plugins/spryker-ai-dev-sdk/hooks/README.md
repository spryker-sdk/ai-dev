# Hooks

The plugin ships three hooks: `scripts/sync-rules.sh` on session start, `guard-rebuild.php` before a shell
command, and `guard-stop.php` on the end-of-turn event.

| hook | event | what it does |
|---|---|---|
| `scripts/sync-rules.sh` | `SessionStart` / `sessionStart` | Offers, once per project, to install the Spryker coding rules as path-scoped rule files. It writes no rule files itself: it states the offer, stamps `.ai-dev/rules.<tool>.suggested` so the offer is never repeated, and leaves the decision to the person. Installing is a separate call — `sync-rules.sh --target <project> --harness <claude\|copilot>`, which the agent runs on a yes, or the `ai-dev-setup` rules-only flow. Silent once the rules are installed, outside a Spryker project, in CI, and when `.ai-dev/no-rules-sync` exists. |
| `guard-rebuild.php` | `PreToolUse` / `preToolUse` | A shell command that rebuilds the stack or imports data does not run while `validate.php gate` has a gating finding. The hook parses the command (rules below). It acts only when a folder at or above the working folder of the command has `.ai-dev/gate-baseline.json`. It runs `spryker-import-tools/scripts/validate.php gate` in that folder. It takes `validate.php` from the skills folder next to the hook file first (plugin install or setup install), then from the project skills folder of each harness in that folder. `AIDEV_HOOK_GATE_SCRIPT` replaces it only when `AIDEV_HOOK_TEST=1` is set too (tests only). The hook does not write `.ai-dev/hooks.log` when `.ai-dev` or the log is a symlink. On exit 2 with a failing check it blocks, and the reason names the failing check, its first finding and the gate command to run. When the gate cannot run (no `validate.php`, a timeout of 45 s, a crash, output that is not JSON, an error with no failing check such as "no manifest"), the command is allowed, `.ai-dev/hooks.log` records why, and the hook prints a `systemMessage` that says so. The block is exit 2 with the reason on stderr for the harness that reads `hooks/hooks.json`, and `permissionDecision: deny` on exit 0 under Copilot. |
| `guard-stop.php` | `Stop` / `agentStop` | An **autonomous** run does not end its turn with work outstanding. When a state file says `run_mode: autonomous` and its steps table still has a row that is not `done` or `skipped`, the stop is **refused** and the reason names the open steps, starting with the next one. Stops that pass: a turn that ends on a question only the person can answer (not "continue?" or "OK?"), a line starting with `NEEDS YOU:` or another wait-on-the-person marker, or a structured question. Neither harness has loop protection for this event, so the hook carries its own — at most three consecutive refusals, and it lets go at once if the closing message repeats. |

It acts only while a wizard state file (`.ai-dev/project-setup.md` or `.ai-dev/demo-prep.md`) says
`run_mode: autonomous`; in every other project and run mode it has no opinion. Each block and each
release is appended to `.ai-dev/hooks.log`. It needs host `php`; without it the hook exits 0 silently.

## How `guard-rebuild.php` reads a command

The command is parsed like a shell line, not searched as text:

- It is split into simple commands at `;`, `&&`, `||`, `|`, `&`, `(`, `)`, `{ }` and new lines, outside quotes (also `$'…'`). A `\` line break joins two lines. A comment (`#` at the start of a word) is dropped. Redirections and their targets are dropped.
- Shell keywords are not programs: after `if`, `then`, `else`, `elif`, `do`, `while`, `until`, `!`, `{`, `(`, `time` and `coproc`, the next word starts the simple command.
- A heredoc body or a here-string is text, except when it is the input of a shell without `-c` (`bash <<EOF`, `sh -s <<'EOF'`, `bash <<< "…"`): then it is a script and is parsed. The same holds for a pipeline into such a shell (`echo "…" | bash`, `cat <<EOF | sh`): the hook reads what `echo`, `printf` or `cat` of a heredoc prints.
- The words after `docker/sdk cli` are a command line of their own, parsed with the same rules (`docker/sdk cli bash -c "…"`).
- The commands inside `$(...)`, backticks (also inside double quotes), `bash|sh|zsh -c "<...>"`, `script -c "<...>"` and `eval` are parsed too.
- Leading `VAR=value` words are skipped. For a program that runs another command, the rest of the words is that command: `env`, `time`, `nohup`, `sudo`, `nice`, `ionice`, `setsid`, `stdbuf`, `timeout <duration>`, `exec`, `command`, `xargs`, `watch`, `caffeinate`, `script -q <file>`, and the words between `-exec`/`-execdir` and `;`/`+` of `find`. `xargs docker/sdk` with no verb is blocked: the verb comes from the input.
- The project root is searched from the working folder, moved by `cd <dir>` and `pushd <dir>` (also inside `bash -c` and a shell's heredoc) and by `env -C <dir>`. When the program is `docker/sdk` or `vendor/bin/console` with a folder in its path (`/p/docker/sdk`, `../docker/sdk`), the search starts in that folder.
- A simple command is blocked when its program is `docker/sdk` in any path form (`./docker/sdk`, an absolute path, quoted) and its first argument that is not an option is `reset`, `clean-data` or `up`. It is also blocked when it runs `data:import` (or `data:import:<type>`) through `console`, `vendor/bin/console`, `php vendor/bin/console`, `docker/sdk console`, `docker/sdk cli console`, `docker/sdk cli vendor/bin/console` or `docker/sdk cli "<command line>"`.
- `--help` or `-h` anywhere in the arguments: never blocked.

Decisions for the cases that a static parse cannot settle:

| case | decision | why |
|---|---|---|
| text in a heredoc body or here-string of a program that is not a shell (`cat > f <<EOF`, `python3 - <<EOF`, `git commit -F -`) | not a command, allowed | a heredoc body is usually a file the agent writes |
| the body of `bash <<EOF` / `sh -s <<EOF` / `bash <<< "…"` | parsed as commands | the shell runs it |
| `echo up \| xargs docker/sdk` | blocked | the verb comes from the input, which the hook does not evaluate |
| folder options of other programs (`make -C`, `git -C`) | not followed | they do not run `docker/sdk` |
| an argument of `echo`, `printf`, `git commit -m`, `grep` | not a command, allowed | only the program word decides |
| a pipeline into a shell whose producer is not `echo`, `printf` or `cat` of a heredoc (`curl … \| bash`, `cat run.sh \| bash`) | allowed | the hook does not read files or the network |
| a command in a variable (`$CMD`, `D=docker/sdk; $D up`) | allowed | the value is unknown before the shell runs; blocking every `$X up` would block normal commands |
| `cd $VAR`, `cd -`, `cd` to a folder that does not exist | the folder does not change | the target is unknown |
| options before the verb (`docker/sdk -v up`) | blocked | the first argument that is not an option is the verb |
| `docker compose exec`, `docker exec … console data:import` | allowed | the project uses `docker/sdk`; this form is outside the scope |
| a gate that exits 2 with an error and no failing check | allowed, said | a broken gate must not block every rebuild with an empty reason |

## Two hook files, because the harnesses resolve different ones

| file | read by | format |
|---|---|---|
| `hooks/hooks.json` | Claude Code | `PreToolUse`, `Stop` and `SessionStart`, `command` key, `timeout` in seconds |
| `hooks.json` (plugin root) | GitHub Copilot | `version: 1`, `preToolUse`, `agentStop` and `sessionStart`, `bash` key, `timeoutSec` |

Copilot looks for `plugin.json`'s own `hooks` field, then the plugin root's `hooks.json`, then
`hooks/hooks.json`, and the first file that exists **and parses** wins — so the root file shadows
`hooks/hooks.json` for Copilot entirely and must carry every hook. Claude Code reads only
`hooks/hooks.json`. Keep the two in step: a hook added to one belongs in the other.

`guard-stop.php` handles both. It reads the harness off the payload's key casing (Claude Code sends
`session_id` / `transcript_path`, Copilot `sessionId` / `transcriptPath`), reads the closing message
from the payload under Claude Code and from the transcript under Copilot (which does not send one),
and emits the decision in both shapes. The exit code is the one real difference: Claude Code treats
exit 2 as the block, while Copilot discards the output of any hook that exits non-zero, so a Copilot
block exits 0.

**Windows.** Both hooks run through `bash`. Spryker on Windows runs in WSL2, where that is
available; native Windows needs Git Bash. There is deliberately no `powershell` entry: Copilot
prefers it over `bash` on Windows, so it would replace the working path rather than add one.

## Plugin install

Nothing to do — both hook files are picked up with the plugin. The `permissions` block of
`settings.example.json` is still worth merging into the project's harness settings file (Claude Code:
`.claude/settings.json`): it has no
`ask` rules and denies `sudo` / `docker volume rm` / `docker system prune` / `git push`. Do not add a
blanket `Bash(docker/sdk:*)` rule.

## Setup install (skills copied into the harness's project skills folder, no plugin)

Copy `guard-stop.php`, `guard-rebuild.php` and `lib.php` into the harness's project hooks folder under a
`spryker-ai-dev-sdk/` subfolder (Claude Code: `.claude/hooks/spryker-ai-dev-sdk/`) and merge the
`hooks` and `permissions` blocks of `settings.example.json` into the harness settings file
(Claude Code: `.claude/settings.json`). Only that harness has a project settings file for hooks; under
Copilot both hooks come from the plugin install.

## Test

```bash
php tests/plugins/spryker-ai-dev-sdk/hooks/hooks.test.php          # from the repository root
php tests/plugins/spryker-ai-dev-sdk/hooks/guard-rebuild.test.php
```

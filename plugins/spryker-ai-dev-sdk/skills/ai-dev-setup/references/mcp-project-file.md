# Step 3 — Branch C

### Branch C — project-scoped `.mcp.json` (offered to both, recommended for shared repos)

`php <SETUP> mcp --harness <h> --write project` adds the entry to `.mcp.json` at the project root (`mcpServers` key, command `docker/sdk`, args `console ai-dev:mcp-server -q`). Both Claude Code and Copilot CLI read it, so one file covers a mixed team. Other entries of an existing file are kept; a different entry under the same name is refused and both are shown. The script writes the file with a two-space indent. When a rewrite would change an existing file (another indent, a number such as `1.0`), it writes nothing and prints the entry: add it by hand, or show it to the user. Without `--write` the mode shows the planned entry: show it to the user first.

The name is the project root folder name, as everywhere else. (`--name spryker-ai-dev` is an acceptable fixed alternative when the team would rather not depend on the folder each developer clones into — the file is project-scoped, so the two cannot collide across checkouts. Ask the user which they want before writing.)

The relative `command` resolves against the project root, which is what both CLIs use as the working directory. **If it does not resolve** — the harness was started elsewhere, or the file is consumed from a different working directory — add `--absolute` (the command becomes `<project>/docker/sdk`).

Because this file lands in the team's diff, ask before creating it. The mode prints whether git ignores the file. An ignored `.mcp.json` stays on this machine: tell the user that the team does not get it. Never edit `.gitignore`; the user decides about the ignore rule.

Exit 1 after a write means that a line asks the user: another name for this server, a stale or failing user-level entry, or an entry without `-q`.

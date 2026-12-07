# What to refuse / escalate

- If the harness cannot be determined and the user cannot say which one they are using, stop. Do not guess a layout and write files — a wrong guess puts valid content at paths nothing reads.
- If `composer require` fails due to a version conflict, surface the conflict — do **not** force-install with `--ignore-platform-reqs` or `-W` without asking.
- If `ConsoleDependencyProvider.php` is missing or has a structure you cannot safely parse, stop and ask the user where to wire the commands. Do not invent a new file.
- If the harness's `mcp add` subcommand is unavailable (an older CLI, or a harness without one), tell the user and offer the project-scoped entry from Step 3 Branch C (the `mcp` mode shows it; `--write project` writes it) instead of failing silently.
- If the only thing blocking progress is a missing Composer or a `docker/sdk` environment that is not up, offer the **rules-only flow** rather than stopping flat — it delivers the coding rules without either.

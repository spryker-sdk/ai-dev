# Step 4 — an entry that Step 3 deferred

If Step 3 deferred a previously-failing entry, this is the moment to re-check it:

- **Now connected** → success. The earlier failure was a downstream symptom of Step 1/2 not having run yet. Report `MCP server <name> recovered after Step 1+2 completed` and continue.
- **Still failing** → only now ask the user whether to run the harness's `mcp remove <name>` and re-register. Surface the exact error string from the list output so the user can see what's broken: `.ai-dev/ai-dev-setup/verify.md` holds it. The most common remaining causes are (a) `docker/sdk` not actually running, (b) the consoles in Step 2 wired in a file that isn't the leaf override (see Step 2's "Override detection" block), or (c) an unrelated MCP transport problem.

A listed-but-failing entry is not a pass — surface the error and stop until the user decides.

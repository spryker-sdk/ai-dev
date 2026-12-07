# Step 3 — Branches B and E

### Branch B — GitHub Copilot CLI (harness = `copilot`)

Same shape, same name, same mandatory `-q`: run the `copilot mcp add …` command the `mcp` mode prints, then run the mode again.

### Branch E — Copilot cloud agent

MCP servers for the Copilot coding agent are configured in the **repository's Copilot coding agent settings on GitHub**, not on any developer's machine — repository *Settings → Copilot → Coding agent → MCP configuration*. Point the user at it; do **not** try to automate it from here. Note also that the cloud agent has no `docker/sdk` environment of its own, so this server is only useful there if the repository provides one.

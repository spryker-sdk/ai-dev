# Step 3 — Branch A

### Branch A — Claude Code (harness = `claude`)

Run the `claude mcp add "<name>" -- "<project>/docker/sdk" console ai-dev:mcp-server -q` command that the `mcp` mode prints, with the literal name and path filled in (for `/Users/alice/work/b2b-demo-marketplace` the server name is `b2b-demo-marketplace`). It writes the user-level config, outside the project, so the script never runs it. Then run the `mcp` mode again: the entry must appear. If it does not, show the user the detail file.

# Step 3 — Branch D

### Branch D — VS Code (harness = `vscode`)

VS Code reads `.vscode/mcp.json`, which uses a **`servers`** key rather than `mcpServers`: `php <SETUP> mcp --harness vscode --write vscode`.

**`.vscode/mcp.json` is NOT read by Copilot CLI**, and `.mcp.json` is not read by VS Code. A developer who uses both needs **both** files. Say so explicitly when the harness is `vscode`, and offer to write `.mcp.json` as well.

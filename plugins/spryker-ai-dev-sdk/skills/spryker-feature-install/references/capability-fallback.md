# Capability tools not available

**If the capability tools are not available**, tell the two causes apart, as `find-existing-capability`
describes:

- **Not registered** (no `ai-dev:mcp-server` entry in `.mcp.json` or `.vscode/mcp.json`, and the
  harness's MCP server list does not show it): go straight to the script below. There is nothing to
  reconnect.
- **Registered but not connected:** start the server and ask the developer for a reload. After two
  failed reconnects, use the script.

The script searches the same capability map and reads `composer.lock`. Run it from the project root,
one quoted argument per query (the feature name and its synonyms):

```bash
php <skill-dir>/../find-existing-capability/scripts/capability-search.php "recurring orders" "subscription order" "scheduled reorder"
```

Per hit it prints `slug`, `installStatus`, `features`, `missingPackages`, `composerRequire` and
`url`. In place of `getSprykerCapability`, fetch the hit's `url`: it is the card. Without PHP or
network, use the web fallback of `find-existing-capability` (`INDEX.md`). **Never guess a card slug
or a package name.** Record in `state.md` that the search ran through a fallback.

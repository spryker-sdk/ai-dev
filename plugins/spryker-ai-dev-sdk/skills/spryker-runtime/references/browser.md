# Browser tool map and network checks

## Browser tool map

This mode needs a browser-automation MCP server. Match tools by **capability and tool name**, not by
server name — server names are install-specific. The two common setups:

| Capability | Claude in Chrome | Playwright MCP |
|---|---|---|
| Open a URL | `navigate` | `browser_navigate` |
| Read page content | `get_page_text`, `read_page`, `find` | `browser_snapshot` |
| Click | `computer` (`left_click`) | `browser_click` |
| Type / fill a form | `form_input`, `computer` (`type`) | `browser_type`, `browser_fill_form`, `browser_select_option` |
| Press a key | `computer` (`key`) | `browser_press_key` |
| Several actions in one call | `browser_batch` | one call per action |
| Run JavaScript | `javascript_tool` | `browser_evaluate` |
| Network requests | `read_network_requests` | `browser_network_requests`, `browser_network_request` |
| Console messages | `read_console_messages` | `browser_console_messages` |
| Screenshot | `computer` (`screenshot`) | `browser_take_screenshot` |
| Animated GIF | `gif_creator` | not available — capture a numbered screenshot per step |
| Tabs | `tabs_context_mcp`, `tabs_create_mcp` | `browser_tabs` |

The rest of this section names the Claude in Chrome tools. Substitute the equivalent from the column
that matches your setup. Two practical notes:

- **If your harness defers MCP tools until requested, load the ones you need first.** In Claude Code
  that means `ToolSearch` with a `select:` query naming the tools.
- **If no browser MCP server is connected, say so and fall back to Mode 2 or Mode 4** (curl), which
  proves server behavior without a browser. Do not report a UI assertion you could not actually run.

Session startup:
1. List tabs first — see what already exists. **Do not reuse a tab unless the user asks**; create a fresh one.
2. Navigate to the login URL for the target surface.
3. Fill the credentials and submit **in one atomic sequence** (see the tip below) — do not navigate between filling and submitting.
4. Verify success: Yves redirects to `/DE/en/customer/overview`; Back Office lands on the dashboard.

> **Browser forms lose typed values on navigation — fill and submit atomically.** A common failure: setting field values, then navigating elsewhere (or letting a batch navigate) before submitting — the page reloads and the form is blank, so you land back on the login page. Type the email + password **and** click submit without navigating in between; only navigate *after* you've confirmed login succeeded. Where the setup supports batching several actions in one call, put the whole sequence in one batch. Note that setting a field value does **not** submit the form — you still need an actual click or Enter. Verify with a screenshot or a page-text read that you're past the login page before continuing.

Login as a specific actor: use the exact login URL for that role from the **"Login per role" reference** above and an account of that role from the accounts call (each role has a different login path). If the default credentials fail, run the DB lookup there and, if still blocked, ask the user.

Reading state: prefer `get_page_text` / `read_page` for content, `read_network_requests` to see the actual XHR/endpoint a UI action hits (useful for resolving the real endpoint behind a button), and `read_console_messages` (with a `pattern` filter) for app logs.

**Get auth cookies** (to hand off to Mode 2): after login, read cookies from a network request. Format for reuse:
```
Cookie: <cookie:yves>=<session_id>; last-visit=<ts>
```
(`<cookie:yves>` = the cookie name the env call prints for `yves`.)

## Instrument the network at the browser layer BEFORE the action

For "did clicking X actually fire a request?", don't rely on a `window.fetch` monkey-patch alone — a bundle that captured its own `fetch`/`XHR` reference will slip past it, giving a false "no request". Instead:
- Call **`read_network_requests` with `clear:true` immediately *before*** the click (tracking starts when first called, so prime it first), perform the action, then read again filtered by the endpoint path. This captures the request at the browser layer regardless of how the page issued it.
- **Corroborate with the server side** (an interaction/audit log row, a DB change, `data/logs/*`). The combination "no browser-layer request **and** no new server-side row" is conclusive that the click did nothing.

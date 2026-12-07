# Report format

ALWAYS structure the final report like this:

```markdown
# QA Report: [Feature Name]

**Source:** [PRD path | feature description]
**Environment:** [hosts from deploy.dev.yml | user-specified target]
**Actors tested:** [list]

## Summary
- Total: N  | ✅ Pass: N  | 🟡 Pass (server only): N  | ❌ Fail: N  | ⛔ Blocked: N

## Results
| # | Test case | Actor | Mode | Layer | Result | Evidence | Severity |
|---|-----------|-------|------|-------|--------|----------|----------|
| 1 | … | Customer | Chrome | E2E | ✅ PASS | clicked Add to cart; cart shows 3 items; `spy_quote` row updated | — |
| 2 | … (no permission) | Customer | API | endpoint(synthetic) | ✅ PASS | 403 as expected | — |
| 3 | … generate via button | BO content editor | Chrome | E2E | ❌ FAIL | button inert; no request fired (browser net + server log) | blocker |
| 3s | … generate endpoint (server) | BO content editor | Mode 5 | endpoint(synthetic) | 🟡 PASS (server only) | 200; valid JSON; logged in `spy_ai_interaction_log` | — |

## Failures (detail)
### [#3 title] — blocker
- **Actor / endpoint / layer:** …
- **Steps:** …
- **Expected:** …
- **Actual:** … (+ evidence: status / DB row / Redis key / log / screenshot)
- **Reproduction:** …
- **Note:** if a `PASS (server only)` companion case exists, state that the server works but the user flow does not.

## Blocked
- [case] — needs [what]

## Not covered
- [anything skipped and why — keeps the report honest]
```

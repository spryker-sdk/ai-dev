# Step 0c: PRD source

## A PRD is present

- **A PRD is present in context** (the user attached/pasted one, named a `*.prd.md` path, or created one earlier this session): **confirm before relying on it** — don't silently assume it's current, since requests drift from stale PRDs. Ask the user a structured multiple-choice question (use your harness's question tool if it has one, otherwise ask in chat and wait for the answer) with options: (a) *Use this PRD* (recommended), (b) *Refresh/extend the existing one* with the `product-requirement-document` skill, (c) *Create a new PRD from scratch* with the `product-requirement-document` skill.

## No PRD is present

- **No PRD is present:** ask how to proceed — again a structured multiple-choice question, with options: (a) *I'll provide a PRD* — the user has one to share; ask for the path or pasted content, then treat it as "PRD present" above, (b) *Create a new PRD first* with the `product-requirement-document` skill (recommended), (c) *Proceed from acceptance criteria / a feature description only* — no PRD; intake works from what the user states directly (note in the final report that the build wasn't PRD-grounded).

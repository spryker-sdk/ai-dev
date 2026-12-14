# Step 5 — Artifact 1 cases

**Case A — `absent`.** Ask: *"Add `<instructions-file>` to the project from the bundled template?"* If yes: `--apply copy` (it creates the parent folder).

**Case B — `a bundled install`** (the first 10 lines match the bundled file → user previously installed it; `same as the bundled template` needs nothing). Ask: *"`<instructions-file>` looks like a previous bundled install. Overwrite with the current bundled version, or keep as-is?"* On overwrite: `--apply overwrite`.

**Case C — `custom`** (project-specific content not from the bundled template; the line lists the bundled `#` and `##` sections it lacks). Offer THREE choices, not two:

1. **Keep mine (skip)** — leave the file untouched.
2. **Overwrite with bundled** (`--apply overwrite`) — replace; the user's custom content is lost. Recommend this only when the user explicitly says they want a clean reset.
3. **Merge** (`--apply merge`) — recommended default. Appends the whole bundled sections the file lacks at its end, under a `# Spryker AI Dev — bundled additions` divider; prose paragraphs and existing sections are not touched. Surface the list of appended sections (the script prints it) so the user can review.

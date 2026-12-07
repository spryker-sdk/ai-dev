# Step 7c: Demo artifact capture

**Run this before the commit gate**, not after — the captures become part of the implementation report the user reviews when deciding to commit.

If the "Demo artifact capture" phase is on (per Step 0b), delegate to the `spryker-screenshot-collector` agent with your harness's subagent tool (see the cheatsheet at the end of this document, including the plugin-prefix retry) and pass it the list of states to capture — typically one per green AC, plus any before/after pairs the feature suggests. The agent writes GIFs to `~/Downloads/` and returns the file paths.

Include the returned paths in the **Evidence** column of the Step 8 final report (under the AC the screenshot illustrates), so the user can open them in `~/Downloads/` before deciding whether to commit.

If the screenshots phase is off, skip this step entirely.

**Do not capture screenshots after the commit.** Once the commit gate has fired, the workflow is done; further screenshot capture is a separate user request, not a workflow phase.

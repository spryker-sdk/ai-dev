# Scope changes from the user (Step 3)

If the user pivots mid-plan (a new entity, a separate table, an extra endpoint, a different actor, a swap from "extend X" to "create Y"), do **not** silently absorb the change. Restate the new scope with its concrete cost in one block before regenerating the plan:

> *"That changes scope — adds approximately X new PHP classes, Y new schema XML(s), Z new tables, a new BO form, new permission(s). Net diff from the current plan: +N files, ~M lines. Confirm before I update the plan."*

Wait for the user to confirm before regenerating. This does not discourage pivots; it shows the user the cost of the change before the edit starts.

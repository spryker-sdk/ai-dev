# A developer question is answered, not acted on

Detail behind `SKILL.md` → Communication rule 5.

## Communication rule 5

5. **A developer question is answered, not acted on.** Answer it, state what you *would* change and what that costs, then wait. This is **not** a mode violation: autonomous governs unprompted decision points between steps and says nothing about how to respond when the developer speaks. A criticism inside a question ("why is it called `shared`?", "is this file even imported?") is still a question. **Never reorganise a layout or tree the developer did not ask to change, including to justify a name**: moving an import tree to answer a naming question leaves manifest sources dangling, turns a green `gate --strict` red, and requires a `git mv` revert plus a re-gate. **Check:** if the developer's last message is a question, the turn contains no mutating tool call (a request phrased as "can you …?" counts as an instruction).

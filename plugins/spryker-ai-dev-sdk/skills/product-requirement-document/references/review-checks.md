# Review checks — critical requirements, red flags and storage location

Read § Critical requirements before Phase 3, and § Red flags and § Storage location at Phase 8.

## Critical requirements

### 1. Research before requirements — code first
Codebase facts (step 1) are not optional and come **first** - whether Spryker already ships the capability comes from `searchSprykerCapabilities` (the first call), and module names, transfer fields, controller/actions, and endpoint paths trace to the inline codebase tools (`getSprykerModules`/`getSprykerModuleMap`/`getTransferStructureByName` + `deploy.dev.yml`), never guessed, and they target the docs research that follows. Docs research (step 2) and running-app validation (step 3) are **opt-in — ask the user first**. Docs research, when run, is dispatched to **`spryker-docs-research` subagent(s) with your harness's subagent tool** (parallel subagents with explicit non-overlap boundaries when the feature spans multiple concepts) so documented behavior/actors trace to the merged subagent briefs — with the stated harness fallback (consent, else inline) when subagent dispatch isn't permitted; existing-flow behavior traces to what `spryker-runtime` observed. If the tooling MCP server is down, start it and ask the user to reload the MCP connection before falling back to the built-in file read/search tools.

### 2. Strict actor assignment
Every story names one canonical actor from [actors.md](actors.md). One actor per story — if two actors are involved, split the story.

### 3. Endpoint path per story
See Phase 5. Real, resolved URL **paths** only in the body — no controller/action class names (those go in the `.refs.md` attachment).

### 3a. No code references in the PRD body
The PRD body MUST be code-free: no FQCNs, no `Class::method()`, no controller/action/plugin/facade/transfer/repository class names, no file paths. Use **feature/module names** and **configuration names** instead.

**Explicit exception — composer package names and version constraints.** A package name (`spryker/quote-requests-rest-api`) is a **product identifier**, not a code reference — the slash is incidental. It is *allowed* in the body, and **required** in any story whose scope includes adding a dependency: a story that says "install a package" without naming the package and version is missing its single most important fact. Present it as a small **"Packages to add"** table under the affected endpoint (package · version constraint · installed-or-not). The FQCNs, plugin interfaces and resource-config constants that come *with* those packages still belong in `.refs.md`. **Corollary (Phase 0):** when a story installs a package, resolve its **published version and dependency compatibility against the project's `composer.lock`** during research, the same way endpoints are resolved — "not installed" is not a sufficient answer; "not installed, published at X, dependency-clean / needs an upgrade of Y" is. This check also verifies resource/endpoint names against the package *source*, which has caught documentation errors the docs brief propagated. All discovered code references are captured in the sibling `<feature-name>.refs.md` attachment (see [refs-attachment.md](refs-attachment.md)) and linked from the PRD's research header. This applies to **every** section, **including Dependencies** — list dependencies as module/feature names and configuration names, never as class/method references.

### 4. Gherkin acceptance criteria
ALL criteria use Gherkin. See [gherkin-guide.md](gherkin-guide.md). Max 4 steps, one behavior per scenario, every outcome quantified, two trailing spaces per line for Markdown line breaks.

### 5. Quantified outcomes — no vague language
- ❌ "Fast" → ✅ "within 500 ms"  ❌ "Good experience" → ✅ "≥90% satisfaction"  ❌ "Works well" → ✅ "handles 1000 req/sec"

### 6. Interactive checkpoints — at the user's chosen pacing
Approval required after Background & Goals, at each story/criterion checkpoint **per the pacing the user chose at Phase 3** (per-criterion / per-story / draft-then-review), after NFRs, and before saving. Ask the pacing once and honour it — don't hardcode the slowest mode, and don't silently skip checkpoints the chosen pacing implies. **Whenever a story is surfaced, the checkpoint MUST include the chosen actor and the affected endpoint (name + path, or "No endpoint affected") so the user explicitly confirms — or corrects — both, not just the story sentence.**

## Red flags — STOP and revise

- "I'll write the whole PRD at once" → NO — unless the user explicitly chose **draft-then-review** pacing, which is still interactive (a full revision pass follows).
- "I'll hardcode one-checkpoint-per-criterion because it's safest" → NO. Ask the pacing once at Phase 3 and honour it; imposing the slowest mode is how users abandon the skill.
- "I'll skip the research" → NO. Always gather codebase facts first (no invented module/transfer/endpoint names); and ASK the user before docs research and before running-app validation — never silently skip the question.
- "I'll run docs research inline without the user choosing that" → NO. The research-depth question offers subagents / inline / skip — the user picks. Subagent dispatch (parallel for multi-concept features, each with a non-overlap boundary) is the recommended option; inline is legitimate only as the user's explicit choice (e.g. the harness forbids unrequested subagents).
- "As a user…" → NO. Use a canonical actor from [actors.md](actors.md).
- "I'll guess the endpoint path" → NO. Take it from the research brief.
- "Add the phpstan/codecept commands / Quality Gates" → NO. Excluded by design.
- "Let me add implementation details" → NO. WHAT and WHY only.
- "This criterion is obvious" → NO. Gherkin + quantified.
- "I'll put the controller/facade/transfer class name in the body" → NO. Code-free body. Path-only endpoint; FQCNs and config keys go in `<feature-name>.refs.md`.
- "Dependencies can list the facade method I'll call" → NO. Module/feature names + configuration names only; the methods/classes go in the `.refs.md` attachment.
- "I'll discard the FQCNs I found" → NO. Save them to `<feature-name>.refs.md` so the planner has the crosswalk.

## Storage location

Ask the user at Phase 8 which location:
- **Global feature:** `resources/plan/PRD/Features/{FeatureName}/{feature-name}.prd.md`
- **Module-specific:** `src/{Org}/{Module}/resources/plan/PRD/{feature-name}.prd.md`

**Always save the code-reference attachment alongside the PRD** as `<feature-name>.refs.md` in the **same directory** as the `.prd.md`. The PRD's research header links to it. When you confirm the save to the user, mention both files (the code-free PRD and the `.refs.md` containing the discovered code references). See [refs-attachment.md](refs-attachment.md) for its structure.

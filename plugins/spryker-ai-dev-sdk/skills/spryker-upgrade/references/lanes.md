# Lanes 1–5 — resolution detail

Read the section for a lane when you enter it. SKILL.md holds the lane order, the gate and the rules
that close a lane; this file holds how to do the work inside it.

Match the PHP syntax of the code you write to the PHP version of the project after the upgrade:
`composer.json` `config.platform.php`, else `require.php`, else the PHP image in the deploy file.

- [Lane 0 — Migration guides (mandatory for every major bump)](#lane-0--migration-guides-mandatory-for-every-major-bump)
- [Lane 1 — Dead overrides and broken classes](#lane-1--dead-overrides-and-broken-classes)
- [Lane 2 — Shadowed frontend/presentation files](#lane-2--shadowed-frontendpresentation-files)
- [Lane 3 — Plugin stacks and deprecations](#lane-3--plugin-stacks-and-deprecations)
- [Lane 4 — Config constants and transfer definitions](#lane-4--config-constants-and-transfer-definitions)
- [Constant overrides (all lanes)](#constant-overrides-all-lanes)
- [Application containers and the install recipe (before Phase 4.9)](#application-containers-and-the-install-recipe-before-phase-49)
- [Lane 5 — A dependency with no compatible release](#lane-5--a-dependency-with-no-compatible-release)

## Lane 0 — Migration guides (mandatory for every major bump)

For each package in the MAJOR list of `.spryker-upgrade/state/lock-diff-report.json`:
1. Locate the guide — the `spryker-docs-research` skill, or a web search for
   `site:docs.spryker.com upgrade the <Module> module` ("Upgrade the <Module> module" pages under
   `docs.spryker.com/docs/pbc/all/<pbc>/<version>/…/upgrade-modules/`).
2. Fetch it with your harness's web fetch tool and extract the sections for the crossed major boundary only (e.g. 10.x → 11.0).
3. **Sort the steps into two piles before executing any of them** — guides freely mix them, and the
   distinction is the Scope rule applied:
   - **Required to keep working** — interface swaps, constant→config-method moves, plugin rewiring,
     schema/transfer adjustments, console commands. Execute these; they restore existing behaviour.
   - **New capability the guide offers** — "to use the new X, register Y". Do not execute these; they
     are Phase 6 material, even when the guide numbers them alongside the mandatory ones.

   Ambiguous? Ask what breaks if it is skipped — "nothing the project currently does" means new.
   Cross-check the "required" pile against the Phase 3 detectors' findings: a guide step no detector
   corroborates and no existing behaviour needs is a strong candidate for the "new capability" pile.
4. No guide → the module's CHANGELOG.md and the GitHub compare URL from the report; extract the
   `[BC]`/breaking notes for the crossed majors. A guide contradicting the tag diff loses (matrix #37).
5. If neither yields clarity, stop for that module and ask the developer — never invent steps.
6. Record per module: guide URL (or "none published"), steps applied, steps deliberately not applied
   as new capabilities (with what they would have added), steps skipped for other reasons + why. The
   table goes into the final report verbatim.

## Lane 1 — Dead overrides and broken classes

- **Lane 1 — Dead overrides and broken classes** (`dead-overrides-report.json`, `typed-members-report.json`,
  PHPStan). Order: typed members (the console will not start until they are gone), constructor arity,
  signature changes, dead overrides. Every touched behaviour gets a test through the Facade/Client.

Inputs: `dead-overrides-report.json`, `typed-members-report.json`, PHPStan. Fix in this order, because
each unblocks the next.

**1a. Typed members** (`check-typed-members.php`) — the console will not start until these are gone.

- `CONSTANT`: add the parent's type, e.g. `public const FACADE_X` → `public const string FACADE_X`.
- `PROPERTY`: usually the redeclaration exists only to narrow a docblock type. Newer core often
  promotes it as a typed constructor property, which cannot be redeclared narrower — so delete the
  redeclaration and narrow locally at the usage site instead:

  ```php
  /** @var \Pyz\...\ProjectConfig $config */
  $config = $this->config;
  $config->projectOnlyMethod();
  ```

**1b. Constructor arity** (PHPStan `constructor invoked with N parameters, M required`) — reflection
cannot see this. Compare the project factory's `create*()` against core's and mirror the current
argument list including order; core both appends and reorders. Prefer delegating to `parent::` and
adding only the project's extra value, so future core additions flow through by themselves.

**1c. Signature changes** on overridden methods. When core narrows a return type to a bridge that
drops methods the project needs (e.g. a session client exposing only `set`/`remove`), keep core's
return type and register the raw dependency under a project key (`PYZ_*`) and expose it via a distinctly named
accessor, leaving core's contract intact. Check whether the project also overrides the registration
of that key — if so it may be handing core the wrong type.

**1d. Dead overrides.** For each OVERRIDE_ORPHANED / CLASS_BROKEN entry:

1. Check Lane 0 first: the migration guide for that module usually names the replacement. Otherwise
   diff the vendor class between versions (GitHub compare URL / composer cache).
2. Resolution preference order:
   - a. New extension point exists → move business logic into a project plugin, wire it, delete the
     override.
   - b. Logic moved to another method → re-anchor the override against the new structure.
   - c. No seam → override the (larger) calling method and mark it with an `upgrade-debt:` docblock
     (removal condition, vendor issue); tell the developer an extension-point request to Spryker is
     warranted.
   - d. New core already covers the business requirement → delete the override.
3. Every touched behaviour needs a test proving it survived — through the Facade or Client, per
   [testing.md](testing.md). Write it before porting if none exists.

**1e. Constant overrides on other classes** (`constant-overrides-report.json`, `lane: Lane 1` — a
Factory or any class that is neither DependencyProvider nor Config). Resolve them as in
[Constant overrides](#constant-overrides-all-lanes) below.

## Lane 2 — Shadowed frontend/presentation files

- **Lane 2 — Shadowed frontend/presentation files** (`twig-conflicts-report.json`, `PRODUCT_GROUP_WIDGET_REMOVED`).
  `merge-shadowed-files.php --dry-run`, then `--apply`; resolve the CONFLICTED rest semantically
  (vendor structure wins, project business content wins); never commit `*.merge-conflict` files;
  drop comments copied verbatim from the vendor counterpart (an `upgrade-debt:` marker stays);
  finish with a clean `npm run yves` (only when the project runs Yves; `npm run zed` / `npm run mp:build`
  for Zed/MP entries) in the container, then render the merged pages — the Yves build does no
  type-checking.

**A project that does not run Yves.** The deploy files have no `yves` application
([environment.md](environment.md), "Which applications exist"). Ask the developer to confirm that the
Yves files are out of scope. After the confirmation, record it:
`php $UP/twig-shadow-map.php skip-app Yves --reason <the developer's answer>`. Then leave the Yves
files untouched, skip `npm run yves`, the `PRODUCT_GROUP_WIDGET_REMOVED` restore and the Yves page
renders, and name the skipped files in the report. The Zed Presentation entries still go through
this lane.

Inputs: `twig-conflicts-report.json`, and the `PRODUCT_GROUP_WIDGET_REMOVED` finding of
`performance-report.json` — `spryker-shop/shop-ui` 1.103.0 removes `ProductGroupWidget` from the
`groups` block of the `product-card`, `product-item` and `product-list-item` molecules, so product
groups stop rendering on catalog, search and product lists. Restore it in the project, never in
`vendor/`: for each molecule take the project template, or create one that extends the vendor
molecule (`{% extends molecule('product-item', '@SprykerShop:ShopUi') %}`), and render the widget in
its `groups` block with the arguments the pre-upgrade vendor template used (the Phase 0
`twig-shadow-map.php` baseline) — typically `args [data.abstractId]` in `product-card` and
`product-list-item`, `args [data.idProductAbstract]` in `product-item`. Then `check-performance.php`
exits 0, `npm run yves` passes, and the swatches render as on the Phase 0 pages for every customer type.
Batch the mechanical part of the shadowed files first:

```bash
php $UP/merge-shadowed-files.php --dry-run   # classify
php $UP/merge-shadowed-files.php --apply     # write the clean merges
```

It sorts every conflict into CLEAN (applied), IDENTICAL (the override carried no customisation at
all — delete it), CONFLICTED (left untouched; the merged result is written beside the file as
`<file>.merge-conflict` for review) and REMOVED. Never commit the `.merge-conflict` files — they are
gitignored, but `git add -A` still stages them.

Expect the clean-merge rate to be low where the overrides restructured components rather than tweaking
them: no textual merge can carry the vendor change across a restructured component. Each needs a design
decision; record them in a worklist instead of forcing a textual merge.

1. VENDOR_FILE_CHANGED: run the report's three-way merge command
   (`git merge-file -p <project> <baseline> <vendor-new>`). Clean merge → review and apply; conflict
   markers → resolve semantically (vendor structural changes win, project business content wins).
   `twig-shadow-map.php diff` counts a file as PORTED when the merge of the vendor change into it
   changes nothing. A file ported by hand (a semantic merge, or the explicit-extends case below)
   stays a conflict until you record it: `php $UP/twig-shadow-map.php resolve <project file> --reason
   <what was ported>`. The record holds while the vendor file stays as it was when recorded.
   **Exception — a Twig override that extends the core file explicitly**
   (`{% extends molecule('<name>', '@SprykerShop:<Module>') %}`, `'@Spryker:<Module>/…'`) is not a full
   shadow: vendor changes outside its blocks already reach the page. Do not text-merge it; check that
   every block it overrides still exists in the new vendor template and that `parent()` calls still fit.
2. Components are triplets — if a `.twig` changed, check sibling `.scss`/`.ts` entries.
3. Small customizations: convert the full override to a block-level extension that names the core
   file explicitly (`{% extends molecule('<name>', '@SprykerShop:<Module>') %}` + `{% block %}`; Zed:
   `{% extends '@Spryker:<Module>/<path>.twig' %}`) — permanently shrinks the surface. A plain
   `molecule('<name>', '<Module>')` resolves to the override itself. See `yves-atomic-frontend` /
   `backoffice-frontend`.
4. VENDOR_FILE_REMOVED → changelog/guide for the rename; re-point or drop the override.
5. NEW_VENDOR_FILE (info) → check whether the overridden parent template must now include it.
6. Zed Presentation entries (Backoffice twig, OMS mail templates) follow the same merge flow.
7. CSS framework majors: run `check-legacy-css-classes.php` before rewriting any class (matrix #55).
8. Comments carried in by a merge: a Twig, TS or JS comment copied verbatim from the vendor
   counterpart into the override counts as an added comment for `check-added-comments.php`. Drop it
   from the override; the vendor file keeps it. An `upgrade-debt:` marker on a temporary shim stays
   allowed.
9. Rebuild: `script -q /dev/null docker/sdk cli npm run yves` when the project runs Yves (and
   `npm run zed` / `npm run mp:build` for Zed/MP entries) — zero webpack errors, then render the merged
   pages: the Yves build does no type-checking.

## Lane 3 — Plugin stacks and deprecations

Inputs: `plugin-usage-report.json`, and the `constant-overrides-report.json` entries with
`lane: Lane 3` (DependencyProvider constants; see [Constant overrides](#constant-overrides-all-lanes)).

**MISSING is the only category that is upgrade damage**, and it is fixed without asking: rewire to the
replacement the Lane 0 guide or the old class's `@deprecated` note names, in the guide's order, and
carry over the extension points a removed module wired. Project plugins on a removed interface are
ported, behaviour-tested first.

**Deprecated items are neither left alone nor swapped blindly.** Collect every deprecated plugin
(`check-plugin-usage.php` DEPRECATED, and PORTING on a deprecated interface) and every other deprecated
vendor API the project uses where detectable (PHPStan deprecation rules, `@deprecated` on vendor
parents and instantiated classes). Per item, analyse the old item and its replacement; the difference
(inputs, outputs, when it runs); the possible consequences (logic change, other extension point, new
config or data needed, position in the stack); and a recommendation (swap, swap plus config, port, or
keep for now).

Present the table ([references/lanes.md](references/lanes.md) has the format) with a structured question
(multiSelect: apply now / defer / keep) and apply only what the developer chose, one item at a time,
linting every touched file and running the covering test — a chosen replacement is not a Scope
violation. Deferred and kept items go into the report with their analysis.

### MISSING vendor plugins (damage)

The replacement comes from the Lane 0 guide or the old class's `@deprecated` note (read it from the
composer-cache copy of the old package, since the class is gone from the new one). Rewire in the
position/order the guide specifies.

- When a whole module was removed in favour of a feature, check whether the new version registers the
  replacement widgets globally — the per-page widget-plugin lists that held the old ones may simply be
  deleted.
- Watch for empty override methods left behind: an override returning `[]` suppresses core's own
  defaults, so delete the method rather than leaving it empty.
- Carry over the extension points the removed module's dependency provider wired — core frequently
  registers nothing by default there, so those plugins are silently lost otherwise.

### PROJECT plugins on a removed interface (damage)

Test the behaviour through the Facade/Client first → port to the new interface (granularity often
changes: one plugin may become several strategy plugins) → wire → run the test.

### The deprecation analysis (input for gate #3)

Collect every deprecated item the project still uses:

- `check-plugin-usage.php` DEPRECATED entries (wired vendor plugins) and PORTING entries on a
  deprecated (not removed) interface;
- deprecated vendor classes and methods the project extends, overrides or calls — from PHPStan when
  the project has `phpstan/phpstan-deprecation-rules` enabled, otherwise from `@deprecated` on the
  vendor parents of Pyz classes (`check-dead-overrides.php` snapshot lists them) and on the vendor
  classes Pyz factories instantiate.

For each item, read both classes (the deprecated one and the named replacement) and fill one row:

| Item | Where it is used | Replacement | Difference | Possible consequences | Recommendation |
|---|---|---|---|---|---|
| `<OldPlugin>` | `<DependencyProvider>::<method>()` position N | `<NewPlugin>` | what the replacement does differently (inputs, outputs, when it runs) | logic change / different extension point / new config or data needed / ordering in the stack / none | swap / swap + config / port / keep for now |

How to fill the consequences column:

- **Same extension-point interface, single import, single registration** → a mechanical swap; say so.
- **Replacement already imported and registered** next to the deprecated one → the change is a
  deletion; substituting would duplicate the import and double-register (matrix #45).
- **Two deprecated plugins naming the same successor** → a consolidation across two lists; the
  developer picks which list keeps it (matrix #46).
- **Replacement on a different extension point** → it moves to another dependency-provider key and
  the semantics change; treat it as porting (matrix #47). Compare the two classes'
  `Extension`/`Dependency\Plugin` interfaces to tell "same" from "different".
- **Replacement needs configuration or data** (a new config method, a new import, a new glossary key,
  a queue) → name it.
- **Order matters** (expanders, pre-/post-save hooks, validators) → say where the replacement goes in
  the stack.
- **No replacement named** → whether the behaviour is still wanted is the developer's question.

`php $UP/deprecations.php table` pre-fills the first columns (replacement, flags registered, shared,
interface) from `plugin-usage-report.json` into `deprecation-table.md`; fill the other columns by hand.
Running `table` again keeps the decisions, the hand-filled columns, and the decided items that left
the report. Record each answer: `deprecations.php decide <item> apply|defer|keep --reason <text>`.
After the changes, `deprecations.php verify` exits 0 when every item has a decision and the code
agrees: an applied item is gone from its files (by full class name) and has a passed or accepted
check of its page or flow (below), a deferred or kept item is still there. A project plugin to port has no file to check; verify lists it as not checked, so check
its class by hand. Each item of `plugin-usage-report.json` needs a decision in the table, with the
same usedIn files as the report; a new run of `check-plugin-usage.php` with the same result passes.
A usedIn file that is gone needs `decide <item> apply --reason <text> --removed <file>`. Exit 2: no
`deprecations.json` or report, or a file that cannot be read (run `table` again).

Present the table at gate #3. Apply what the developer chose, one item at a time, lint every touched
file, and run the test that covers the behaviour. Items the developer deferred go into the report as
the open deprecation list, with the table row.

**An applied swap needs the check of its page or flow.** A replaced or added plugin stack runs only
on the page or flow that has its data; order-detail expanders, for example, run only on an order
detail page with an order. After each applied item, check that page or flow and record the result:

```bash
php $UP/deprecations.php check <item> passed --flow "<page or flow>" --evidence "<verifier or command output>"
php $UP/deprecations.php check <item> blocked --flow "<page or flow>" --reason "<no data, no user, page not reachable>" --evidence "<output>"
```

`verify` exits 1 for an applied item without a check. A blocked check makes the item
applied-unverified: `verify` lists its `- not-proven:` line and exits 1 until the developer decides.
Ask: accept it unverified, revert the swap, or give the data and check again. Record accept with
`deprecations.php accept <item> --reason "<the developer's reason>"`. A new decision for the item
drops its check and accept. Section 12 of the report lists each applied-unverified item as
`- not-proven: <short class name> — <reason>`; `check-upgrade-report.php developer` requires the line
and refuses a report that calls the item verified.

## Lane 4 — Config constants and transfer definitions

- **Lane 4 — Config constants and transfer definitions** (`config-constants-report.json`,
  `transfer:generate`). Constants move to config methods per the guide; transfer `strict` attributes
  match core at both transfer and property level.

**Config classes and `*Constants` interfaces** (`constant-overrides-report.json`, `lane: Lane 4`):
see [Constant overrides](#constant-overrides-all-lanes).

**Config** (`config-constants-report.json`): for each TYPE_MISSING / CONSTANT_MISSING the migration
guide names the replacement (typical pattern: `XConstants::FOO` moves to `XConfig::getFoo()` — then
the value belongs in a Pyz config class override, not `config_default.php`). Apply, and verify with
`script -q /dev/null docker/sdk cli vendor/bin/console config:convert-check || true` plus a console
boot smoke test (`... vendor/bin/console list >/dev/null`).

**Transfer XML.** `transfer:generate` refuses to merge a definition whose `strict` attribute differs
from any other definition of the same thing, and it reports one violation per run — so scan for all
of them at once instead of iterating. Check both levels, because they are separate failures:

```bash
# property level: <property name="x" strict="true"/>
# transfer level: <transfer name="X" strict="true">
```

For each project transfer/property that core also declares, match core's `strict` value. A strict
transfer generates typed constants (`public const string FOO = 'foo'`) rather than untyped ones — the
constants still exist, so `Transfer::FOO` references keep working.

## Constant overrides (all lanes)

`check-constant-overrides.php` lists every constant a project class or interface redeclares with a
value that differs from its nearest vendor supertype, a parent class or an interface (`differing`, for
review), and every core value that changed or disappeared since the Phase 0 snapshot under a project
override (`coreChanges`, the findings).

- **`CORE_VALUE_CHANGED`** — the project keeps its value while core moved. Read why core changed it
  (Lane 0 guide, CHANGELOG, tag diff). When the new core code depends on the new value (a renamed
  queue, key, resource or format), port the project value to the new form. When the project value is
  a setting core still supports, keep it: the pre-upgrade behaviour is the default under the Scope
  rule. A project value equal to the old core value only restated the old default; ask the developer
  whether that pin is intended, and record the answer.
- **`CORE_CONSTANT_REMOVED`** — core removed the constant, so the project value has no effect.
  Find the replacement (a config method, a renamed constant) and move the value there, or
  delete the constant.
- `newOverlaps` — core added a constant the project already declared, so the project value replaces
  core's. Review each `NEW_OVERLAP` like a `CORE_VALUE_CHANGED`. `NEW_OVERLAP_SAME_VALUE` means that
  core declares the project value: the behaviour is the same, and no change is necessary.
- `differing` entries without a core change are the project's existing configuration: list them in
  the report, change nothing. `comparison: expression` means the values reference other classes or
  call functions and were compared as text.

The report names each decision; every changed behaviour gets a test through the Facade or Client.

## Application containers and the install recipe (before Phase 4.9)

The detectors do not boot the applications. A dependency injection container or a router that no
longer compiles (a service definition, a compiler pass, a bundle that a new package requires) shows
only at runtime: a 500 on each page of one application, or an aborted `api:generate`.

1. After the lanes, run each application console in the container. Each command must exit 0:

   ```bash
   script -q /dev/null docker/sdk cli vendor/bin/console list >/dev/null
   script -q /dev/null docker/sdk cli vendor/bin/glue list >/dev/null
   ```

   Run `vendor/bin/glue list` once for each `GLUE_APPLICATION` value of the install recipe
   (`GLUE_APPLICATION=GLUE_BACKEND vendor/bin/glue list`, …).
2. Run the router and cache warm-up commands of the install recipe (`config/install/docker.yml`: the
   `router:cache:warm-up*`, `cache:warmup` and `api:generate` steps) for each application that the
   deploy files define. Skip the Yves commands when the project does not run Yves.
3. A failing command is Lane 1 work. Read the first exception line, fix the project wiring or
   configuration, and run the command again. Record the cause and the fix for the report.
4. Compare the install recipe with the reference demo shop of the target release:
   `diff config/install/docker.yml .spryker-upgrade/state/reference/config/install/docker.yml`, and
   the same for each other recipe that both have. A reference command next to a step the project
   also runs (a cache clear or warm-up after `api:generate`, a new router warm-up) belongs in the
   project recipe at the same position. Leave out commands for applications or features the project
   does not run. List each added command as a release step.

## Lane 5 — A dependency with no compatible release

When `resolve-constraints.php` reports UNRESOLVED for a third-party/eco package, first establish why,
because it changes the options:

- scan its versions on packagist for one that allows the target majors;
- if none, check what it actually uses from the blocking module. If it only touches stable APIs, a
  constraint widening upstream is enough (that is a PR to them). If it references a class the new
  major removed, no constraint change can help — it needs upstream code work.

Present that finding with the options (drop / fork / wait) and let the developer choose. Never drop a
feature unilaterally — measure its footprint first (`grep -rl` the module name across `src/` and
`config/`) and report the file count, because that is what makes the decision.

If the decision is to drop: remove the package, its plugin registrations, the project module, and
every asset/twig/JS reference. Two cases need care: keep project functionality that merely hosted a vendor hook
(e.g. a form field whose only link to the dropped feature was a `template_path` attribute), and when a
removed partial was `{% embed %}`-ed around project markup, unwrap it rather than deleting the block,
or the wrapped fields disappear with it (matrix #48).

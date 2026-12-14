# Visual fit of new UI elements

## Visual fit (Step 0a)

- **Reuse existing atomic components first** (`Theme/default/components/atoms/*`, `.../molecules/*`, `.../organisms/*`) rather than writing standalone HTML. If a "badge" atom exists, use it; don't recreate one.
- **Match surrounding styling** — if a checkout step uses specific button atoms, a new button there uses the same atom. If product info uses a specific label pattern, a new label uses that pattern.
- **No new visual idioms without justification** — if the project's PDP price block uses a specific layout, don't introduce a totally different layout for an additional price line.
- **The `yves-atomic-frontend` skill** covers this — invoke it via the `Skill` tool when adding Yves UI components, so the new element extends the atomic design system properly. For Back Office (Zed) pages use `backoffice-frontend`.

This rule has the same weight in PoC as in MVP: a new feature that looks out of place fails the demo however well the underlying logic works.

## Frontend edits (Step 4)

- **Visual fit is mandatory for any new UI element.** When adding a badge, label, button, form field, banner, widget, table column, or any other visible UI piece — to Yves, Zed, Merchant Portal — **invoke the frontend skill for that surface** (via the `Skill` tool): `yves-atomic-frontend` for Yves, `backoffice-frontend` for Back Office (Zed) pages. On Yves, reuse existing atoms/molecules/organisms from `Theme/default/components/` rather than writing standalone HTML; in the Back Office and Merchant Portal, reuse Bootstrap 5 / Gui partials and the installed `@spryker/*` components respectively. The output must look like part of the shop, not like unstyled text on a styled page. This rule applies equally to PoC and MVP — *"PoC"* is about code minimum, not visual minimum.
- **Hard pre-edit gate for any `.scss` / `.ts` / atomic-component file.** The `yves-atomic-frontend` skill must be invoked **before** the first `Write` or `Edit` on any file under `Theme/default/components/`, or any new `.scss` / `.ts` file in that tree — not after. Without it, codegen can write a new SCSS file that references an undefined mixin (e.g. `@include pyz-foo-tag`) or doesn't follow the project's atom convention (style.scss split, index.ts export, etc.), and `frontend:yves:build` fails in Step 5. Self-correction signal: if you're about to create a new `Theme/default/components/atoms/<name>/<name>.scss` file and you haven't loaded `yves-atomic-frontend` in this run, **stop** — load it first, then write the file using the skill's templates. The same gate applies to Back Office `assets/Zed/**` and Zed `Presentation/**` Twig (`backoffice-frontend`).

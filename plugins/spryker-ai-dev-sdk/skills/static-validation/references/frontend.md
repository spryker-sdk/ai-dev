# Frontend files

## Frontend surfaces

A project has three frontend surfaces. The script routes each changed file by path and resolves the
same config the project's npm script would. Two layouts exist: **legacy** (a root
`eslint.config.{js,mjs,cjs}` / `.stylelintrc.js` covering everything — plain config lookup) and
**builder** (no root eslint config; `yves:*` / `mp:*` delegate to the lint wrappers packaged in
`vendor/spryker-shop/shop-ui/…/FrontendBuilder/libs/lint/` and `vendor/spryker/zed-ui/…/FrontendBuilder/libs/lint/`,
each taking a project-root override first). In the builder layout plain lookup finds nothing and the
linters crash, which is why the config is passed explicitly.

| Surface (path) | eslint config (override → packaged) | stylelint config | Full-tree npm gate | Rebuild to see the change |
|---|---|---|---|---|
| **Yves** `src/*/Yves/*/Theme/**` (`.ts/.js/.scss/.twig`) | `eslint.config.yves.mjs` → ShopUi `eslint.config.mjs` | `.stylelintrc.js` → ShopUi `stylelint.config.mjs` | `yves:lint`, `yves:stylelint`, `formatter` | `npm run yves` (or `yves:watch`) |
| **Merchant Portal** `src/*/Zed/*/Presentation/Components/**` (`.ts/.html/.less`) | `eslint.config.mp.mjs` → ZedUi `eslint.config.mjs` | `.stylelintrc.mp.js` → ZedUi `stylelint.config.mjs` | `mp:lint`, `mp:stylelint`, `mp:test` (Jest), `formatter` | `npm run mp:build` |
| **Back Office** `src/*/Zed/*/Presentation/**/*.twig`, `src/*/Zed/*/assets/Zed/**` | none in the builder layout — prettier only | none in the builder layout — prettier only | `formatter` | `npm run zed` for assets |

Run npm scripts wherever `node_modules` lives — `docker/sdk cli npm run <script>` or `npm run <script>`
on the host. **New or moved Twig** file on any surface: `docker/sdk cli console twig:cache:warmer` (the
template path cache is on by default); run it too if an edited template still renders stale. After a
lint-clean change, run the surface's rebuild — it is how the change becomes visible, and a build
error is not something a linter catches. The Merchant Portal Angular build type-checks; the Yves
webpack build transpiles TS **without** type-checking and there is no `tsc` gate, so Yves type errors
surface only at runtime. When Merchant Portal `*.spec.ts` exist for a changed component, also run
`npm run mp:test` (Jest via `ng test`; the script does not run it). Narrow it to the changed specs with
`npm run mp:test -- --test-path-patterns=<name>` — that is the option name of the
`@angular-builders/jest` 22 the lockfile pins; an older install (≤20) calls it `--test-path-pattern`,
so if the flag is rejected, `npm ci` first. Check the summary that your spec actually ran.

**One file by hand** (e.g. to autofix — the `yves:lint` / `mp:lint` wrappers ignore `-- --fix`):
`node_modules/.bin/eslint --no-config-lookup --config <config from the table> [--fix] <file>`. Any
*"File ignored because no matching configuration"* in the output means the file was **not
validated** — report it as such, never as passed.

**What no tool checks** — say so in the report rather than implying coverage: Twig (no linter or
formatter), accessibility (no axe/pa11y/Lighthouse), TypeScript types, and any file eslint reports as
*"File ignored because no matching configuration"* (see caveats). Those are reviewed against the
project's frontend rules (`yves-frontend`, `zed-backoffice-frontend`, `merchant-portal-angular`)
by the `code-review` skill.

## Frontend caveats

- **Frontend tools run wherever `node_modules` actually is.** eslint/stylelint must resolve the plugins
  their configs `extend`, so the script probes the container (`/data`) first, then falls back to the
  host, and errors out if neither has them. It invokes the project's own `node_modules/.bin/<tool>` —
  never bare `npx`, which would silently download a different major from the registry and crash on
  plugin resolution. Many Spryker projects install `node_modules` on the **host** only, so the host
  fallback is the normal path, not an edge case.

- **eslint "File ignored because no matching configuration" = NOT linted, never clean.** The file
  matched no `files:` block of the resolved config (the script counts and flags it). The packaged
  ShopUi/ZedUi configs' TS/HTML globs are monorepo-shaped (`src/Pyz/*/src/Pyz/…`), so in a builder-
  layout project changed Yves/Merchant Portal `.ts`/`.html` can come back this way — and
  `npm run yves:lint` / `mp:lint` then pass without linting them. Report those files as unlinted;
  fixing the globs is a project (`eslint.config.{yves,mp}.mjs`) or vendor change, not a code fix.
- **Custom project namespace (`{ProjectNamespace}` = listed first in `KernelConstants::PROJECT_NAMESPACES`,
  otherwise `Pyz`).** Routing is by path shape (`src/*/…`), so a file in any
  project namespace lands on the same surface and config as its `Pyz` twin. One extra trap: with an
  override config that does match it, a Yves `.ts` can fail `Parsing error: … was not found in any of
  the provided project(s)` — `tsconfig.yves.json` `include` lacks `./src/{ProjectNamespace}/Yves/**/*`
  (the same entry the build needs; one-time setup in the `configure-codebase` skill). That is a wiring
  gap, not a violation. Merchant Portal Angular code outside `src/Pyz` is linted but never built — the
  ZedUi builder only builds `src/Pyz/Zed`.

- **To autofix eslint, use this script's `--fix`** (it calls eslint directly). `npm run yves:lint -- --fix`
  and `npm run mp:lint -- --fix` are silently ignored — the wrappers build a fixed argv — and still
  exit 0. `yves:stylelint` / `mp:stylelint` do accept `-- --fix` and `-- -p <file>`.
- **Never silence a rule to get green** (`eslint-disable`, `stylelint-disable`, `@ts-expect-error`)
  unless a comment explains why the rule cannot apply; fix the cause the rule names (a
  `selector-max-compound-selectors` error means the BEM nesting is too deep, `max-lines` means split
  the component).

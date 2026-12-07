---
name: yves-atomic-frontend
description: "Creates, extends or overrides Yves storefront components, templates, views and widgets (Twig, SCSS, TypeScript). Use for any Yves theme work or a frontend change that does not show up."
---

# Spryker Yves Atomic Frontend

Boundary: not for linting a diff (`static-validation`) or rebrands (`brand-project`). Which change a page needs belongs to `match-reference-design`, the rows a component renders to `project-data`.

Non-negotiables live in the `yves-frontend` rule — read it from `<plugin-root>/rules/yves-frontend.md`, or skip it where the project has the rules installed and the harness is already applying them. This skill is the workflow.
`{ProjectNamespace}` = the namespace the project writes to — its custom namespace if one is defined (listed
first in `KernelConstants::PROJECT_NAMESPACES`, `config/Shared/config_default.php`), otherwise `Pyz`.

## Where code lives

| | Path |
|---|---|
| Project (write here) | `src/{ProjectNamespace}/Yves/{Module}/Theme/default/{components/{atoms,molecules,organisms},templates,views}/{name}/` |
| Core (read-only) | `vendor/spryker-shop/{module}/src/SprykerShop/Yves/{Module}/Theme/default/...`, same under `vendor/spryker-feature/` |
| ShopUi base, settings, helpers | `vendor/spryker-shop/shop-ui/src/SprykerShop/Yves/ShopUi/Theme/default/{models,app,styles/settings,styles/helpers}/`; project overrides in the `project` source's `ShopUi/Theme/default/styles/` (`src/Pyz/Yves/...` by default) |

Copy the nearest existing component (`src/*/Yves` first, then core ShopUi). The builder scans only `paths.sources`
(default `./src/Pyz/Yves`): assets in a custom namespace build only once it is added to `frontend/yves.settings.mts`
`paths.sources` (after `project` — later wins) and `tsconfig.yves.json` `include` (`configure-codebase` skill).

## How the builder resolves components

- Entry points are `{tier}/{name}/index.ts`, **one level deep** under `atoms|molecules|organisms|templates|views`.
- They are keyed by `{tier}/{name}` **across all modules**, and the project wins. So:
  - a project `index.ts` **replaces** the core entry — it must re-import styles and re-register the TS class;
  - a new component whose name exists in another module's same tier **silently shadows** it — check vendor first.
- Mixin names resolve project-last too: redefining a core mixin name replaces it everywhere.
- Webpack aliases = `tsconfig.yves.json` `paths`: `ShopUi/...` (core), `{Module}/components/...`; add a missing one as
  `"{Module}/*": ["./vendor/spryker-shop/{module}/src/SprykerShop/Yves/{Module}/Theme/default/*"]`.

## Create a new component

**Locations.** `<NEW-COMPONENT>` is `<skill-dir>/scripts/new-component.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute it inline as a literal path; never set a shell variable and never `cd`. Run it from the project root. `php <NEW-COMPONENT> --help` gives the flags, the output and the exit codes (0 written, 1 refused or the namespace missing from the builder sources, 2 could not run). It writes only the component folder, its detail to `.ai-dev/yves-atomic-frontend/new-component.md`, and runs no npm or console command.

```bash
php <NEW-COMPONENT> --module LoyaltyWidget --tier molecules --name loyalty-badge --ts
```

- It refuses a name that a component of the same tier has in `vendor/` (the new one would shadow it) or in another project module (edit those files), and an existing folder (`--force` writes it again).
- It writes `src/{ProjectNamespace}/Yves/{Module}/Theme/default/components/{tier}/{name}/` from `templates/component/`: `{name}.twig` (`config.name` == the folder name, with `--ts` also `config.tag`), `{name}.scss` (one file: the mixin `{module-kebab}-{name}` with `@content`, then its `@include`), with `--ts` the class in `{name}.ts` (setup in `init()`; lifecycle and base API in `references/components.md`), and `index.ts` (the style import; with `--ts` the `register()` of the tag with a lazy import). Leave out `--ts` for a CSS-only component.
- For a namespace other than Pyz it checks that `frontend/yves.settings.mts` and `tsconfig.yves.json` name `./src/{ProjectNamespace}/Yves` (see above).

Then fill in the files. New `data` keys on existing components must be optional. `$setting-*`, `helper-*` and `map.get` are injected into the SCSS — no import. Where the module's neighbours split the SCSS into `style.scss` + `helper-import` (the core layout), match them.

## Override or extend a core component

**First `ls src/*/Yves/{Module}/Theme/default/...`** (every project namespace). If the project already overrides the component (demo shops
override most ShopUi ones, e.g. `product-item`), edit those files — never replace them with a fresh
override, which silently drops the project's markup, styles and TS. Otherwise mirror the core path under
`src/{ProjectNamespace}/Yves/{Module}/Theme/default/...` and extend the core file explicitly — a plain `'{Module}'`
resolves to your own file and extends itself:

```twig
{# src/{ProjectNamespace}/Yves/ShopUi/Theme/default/components/molecules/product-item/product-item.twig #}
{% extends molecule('product-item', '@SprykerShop:ShopUi') %}   {# @SprykerFeature:{Module} for features #}

{% block price %}
    <span class="{{ config.name }}__badge">{{ 'product.loyalty' | trans }}</span>
    {{ parent() }}
{% endblock %}

{% block colors %}{% endblock %}   {# block names must exist in the core template — read it first #}
```

| You change | Ship |
|---|---|
| Markup only | `.twig` only — **no `index.ts`**, the core entry keeps loading core TS and styles |
| Styles | `{name}.scss` that `@include`s the core mixin with project rules in its `@content` + `index.ts` importing it **and** re-registering the core class. Redefine a mixin under the core name only with a copy of its body — it replaces the core one and cannot call it (Sass `Stack Overflow`) |
| Behaviour | `{name}.ts` extending the core class via its alias + `index.ts` registering `./{name}` |

Write a replacing `index.ts` from the core one: keep every import, the tag and `webpackMode`, change only
the style import and the lazy target (core alias to restyle, `./{name}` to extend). The tag must equal
the Twig `config.tag` — core can disagree (`cart-items-list` renders `<cart-items-list>` but registers
`product-cart-items-list`, so its TS never binds); compare both before copying.

## Widgets

PHP `src/{ProjectNamespace}/Yves/{Module}/Widget/{Name}Widget.php` + `Theme/default/views/{view}/{view}.twig`, plus
`{Module}Factory` / `{Module}DependencyProvider` when it calls `getFactory()`. Register in
`src/{ProjectNamespace}/Yves/ShopApplication/ShopApplicationDependencyProvider::getGlobalWidgets()` — unregistered
widgets render nothing. The tag needs `{% endwidget %}`. Details: `references/components.md`.
A registered core widget that does not show usually lost its call in a project override of the vendor template that places it: `yves-twig-integration` finds those places and puts the call back in the project's design.

## Build and verify

`docker/sdk cli npm run yves` (or `yves:watch`); `console twig:cache:warmer` for a new/moved Twig override,
`console cache:class-resolver:build` for a new PHP class. Confirm the builder picked your component up
(`grep -l '{name}' public/Yves/assets/current/*/js/*.js`), lint per `references/validation.md` (mind the
ESLint coverage trap) and render the page — a green build or lint proves nothing about the failures below.
When a change "does nothing", when a template must hide or suppress something, when a checkout address
form is involved, or before reporting a UI fix as verified, read `references/storefront-fixes.md` (Twig
traps, the compiled Twig cache in `src/Generated/Yves/Twig/codeBucket` vs the DI container in
`data/cache/Yves/<env>`, the stylesheet the page actually links, form-field suppression, measuring the
rendered page).

## Troubleshooting

- **Style not applied:** the `.scss` defines a mixin but never `@include`s it (single-file convention);
  no `index.ts` imports it; a project `index.ts` replaced the core entry and dropped its style import;
  the selector targets a `js-` class; stale build or browser cache — rebuild, hard-reload.
- **Component not initializing:** the Twig lacks `config.tag` (renders a `div`) or it differs from the
  `register()` tag; `index.ts` is missing or nested deeper than `{tier}/{name}/`; setup is in the
  constructor instead of `init()`; markup injected by AJAX needs `await mount()` from `ShopUi/app`.

## References

- `references/components.md` — Component lifecycle and base API, extending core TS, SCSS tokens/helpers and overriding core SCSS, design tokens, Widget PHP + view + tag
- `references/validation.md` — where checks run, autofix, the ESLint coverage trap with a covering config, `tsc` as advisory
- `references/storefront-fixes.md` — Twig traps, vendor mixins, form-field suppression, checkout address forms, builds and caches, verifying a UI fix

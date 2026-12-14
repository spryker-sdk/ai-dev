# Requirements — failure cases

### Composer

- If `composer` is not on `PATH`, ask the user: *"Composer is required for onboarding but is not installed (or not on PATH). Please install Composer (https://getcomposer.org/) or activate it in your shell, then re-run me — or I can install just the Spryker coding rules now, which needs neither Composer nor Docker. Which do you want?"* — stop or switch to rules-only flow on their answer.
- If the version is older than Composer 2.x, mention it and ask whether to continue (most Spryker tooling assumes Composer 2). Do not auto-upgrade Composer.
- If `composer` is the project-internal wrapper invoked via `docker/sdk cli composer`, that is fine — just note it in the one-line preflight report and prefer the `docker/sdk cli composer` form in Step 1.

### `docker/sdk` is run and reachable

A `docker/sdk` *file* on disk is not enough — the environment behind it must be up. When the line says `docker/sdk: present, docker/sdk help fails`, the environment is not up. Tell the user:

> "`docker/sdk` is present but does not appear to be running. This onboarder needs the container stack up to generate transfers, list consoles, and run the MCP server. Please run `docker/sdk up` (and any environment-specific bootstrap) in another terminal, then tell me to continue."

Then stop and wait. Do **not** run `docker/sdk up` yourself — it starts long-running local services and is the user's call.

If `docker/sdk` does not exist at all in the project root, ask the user where their Spryker development environment lives. The onboarder can in principle adapt to a non-`docker/sdk` workflow, but only with explicit guidance — stop and ask rather than guessing. Offer the rules-only flow as the alternative that works regardless.

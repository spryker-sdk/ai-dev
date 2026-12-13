# Glue API smoke check — api-smoke.php

`api-smoke.php` calls each GET route of the Glue applications and records the status code and the
top-level keys of each response. Phase 0 records the baseline. A later run compares with it. The
check finds a route that answers 500 after the upgrade, a changed status code and changed response
keys. The Back Office crawl does not call the API.

## When it runs

| Phase | Command | Result |
|---|---|---|
| 0, after the boot | the route list (below), then `php $UP/api-smoke.php --baseline --user glue=<customer> --user glue-backend=<Back Office user>` | `api-smoke-baseline.json`; `check-baselines.php` requires it |
| 4.9 or 5, after the regeneration | the route list again, then the same command without `--baseline` | `api-smoke-report.json`, exit 1 on a new finding |
| 6.5 | the same command as in Phase 4.9 or 5, against the final code | no new finding before the report |

Give one `--user` for each Glue application that the deploy file names (`glue`, `glue-storefront`,
`glue-backend`). Use the same `--user` options in each run: a call of the baseline that a later run
does not make is not compared, and a NOTE names it.

The login is the login of `spryker-runtime` (`runtime.php login <app> <user>`). The password comes
from `SPRYKER_RUNTIME_PASSWORD`, else from the project's seeded accounts. Never write a password or a
token into a file. `SPRYKER_RUNTIME_PASSWORD` applies to each `--user` of the run. When the passwords
differ, use seeded accounts, or set the variable to the one password of both users.

## The route list

The script reads the GET paths of the OpenAPI documents of each application. Generate the documents
in the booted environment before each run, so they show the code that runs:

```bash
# The REST API resource route plugins of the glue application
script -q /dev/null docker/sdk cli vendor/bin/console rest-api:generate:documentation
# The Storefront API and Backend API applications (glue-storefront, glue-backend)
script -q /dev/null docker/sdk cli vendor/bin/glue api:generate:documentation
# The API Platform resources: once for each config/<Application>/packages/api_platform.php
script -q /dev/null docker/sdk cli vendor/bin/glue api:openapi:export --output=.spryker-upgrade/state/openapi-glue.json
script -q /dev/null docker/sdk cli env GLUE_APPLICATION=GLUE_STOREFRONT vendor/bin/glue api:openapi:export --output=.spryker-upgrade/state/openapi-glue-storefront.json
script -q /dev/null docker/sdk cli env GLUE_APPLICATION=GLUE_BACKEND vendor/bin/glue api:openapi:export --output=.spryker-upgrade/state/openapi-glue-backend.json
```

Skip a command when the project does not have the console command or the application. The script
reads each of these files that exists:

| Application | Files |
|---|---|
| `glue` | `src/Generated/Glue/Specification/spryker_rest_api.schema.yml`, `.spryker-upgrade/state/openapi-glue.json` |
| `glue-storefront` | `src/Generated/GlueStorefront/Specification/spryker_storefront_api.schema.yml`, `.spryker-upgrade/state/openapi-glue-storefront.json` |
| `glue-backend` | `src/Generated/GlueBackend/Specification/spryker_backend_api.schema.yml`, `.spryker-upgrade/state/openapi-glue-backend.json` |

`--spec <app>=<file>` adds one more OpenAPI file: JSON, or YAML in block style (as the commands
above write it). An application without a file gets a NOTE. No file for any application is "not
applicable" with `--baseline` (below), else exit 2. A run with a baseline also calls each route of
the baseline, so a route that left the list answers with its new status code.

## Not applicable

The check is not applicable when the deploy file names no Glue application (and `--app` is not
given), or when no OpenAPI document of the applications exists. Then `--baseline` writes
`api-smoke-baseline.json` with the reason in `notApplicable` and no calls. The verdict line is
`api-smoke: not applicable: <reason>`, and the exit code is 0. `check-baselines.php` accepts this
baseline. A later run without `--baseline` says that the baseline is not applicable, writes no
report and exits 0. The upgrade report needs no line for the check.

Generate the documents first when the project serves a Glue API. A missing document is not a reason
to skip the check. When a document appears later, record the baseline again with `--baseline --force`
before the upgrade.

## The calls

- **GET only.** The script never sends POST, PATCH, PUT or DELETE. The only other request is the token
  request of the login.
- **Credentials.** Each route is called without credentials. With `--user <app>=<user>`, each route of
  that application is called again with `Authorization: Bearer <token>`.
- **Path parameters.** A path with one parameter gets the id of the first item (`data[0].id`) of the
  collection route before the parameter: `/carts/{cartId}/items` uses the first id of `GET /carts`,
  with the same credentials. A path with more than one parameter, or without such an id, is skipped.
  The report names each skipped call with the reason (`results[].skipped`).
- **Hosts.** The base URL of each application is its endpoint in the deploy file (`--deploy-file`,
  default `deploy.dev.yml`; `--region` selects the region or store). Each URL is checked against the
  hosts of the deploy file. Redirects are not followed. A deploy file with a host that is not local is
  refused with exit 2 before any request. Local: localhost, `127.0.0.0/8`, `::1`, `*.local`,
  `*.localhost`, `*.test`, or a name whose addresses are all loopback addresses; a private address and
  `host.docker.internal` are not local. Each call connects to the checked address, never through a proxy.
- **Limits.** `--max` (default 300) stops the calls; a NOTE says so. `--timeout` (default 30) is per call.
  `--insecure` accepts the local self-signed certificate only.

## Reading the result

The first line is the verdict: `api-smoke (<calls> call(s) on <applications>, <n> skipped): OK|FOUND`
with the count of each category. A run with a baseline marks each finding `[new]` or `[Phase 0]`.

| Category | Meaning | Action |
|---|---|---|
| `[5xx]` | the call answers 5xx, and the baseline call did not | upgrade damage: find the exception in the application log and fix the cause |
| `[status]` | the status code differs from the baseline | find the change in the migration guide or the tag diff of the module that owns the route; intended → behaviour change in the report, else damage |
| `[keys]` | the same status, other top-level response keys (`+added -removed`) | as `[status]` |
| `[no-answer]` | the call got no response | check the application container, then run again |

- A route that answers 200 without credentials in the baseline is a NOTE, not a finding. Public
  storefront routes do that. A Backend API route on that list needs a check with the developer.
- A `[status]` finding on a call with `[id from …]` can come from other data: the first item of the
  collection changed. Call the route with the baseline id before you call it damage.
- In the baseline run, every 5xx and every call without an answer is a finding (exit 1). Record them
  in the report as failing before the upgrade.

Exit codes: 0 no new finding, or not applicable; 1 a new finding; 2 a usage error, no deploy file,
no route list without `--baseline`, a failed login, an application that answers no call, or
`--baseline` when the baseline exists (add `--force` to record it again). Exit 2 writes no report
and no baseline.

After the upgrade, `check-upgrade-report.php unproven` prints `- not-run: api-smoke` when no
`api-smoke-report.json` is newer than `api-smoke-baseline.json`, or when the baseline is missing.

## Limits

- The route list is as current as the OpenAPI documents. A resource route plugin, a Backend API
  resource or an API Platform resource without an entry in a document is not called.
- `api:openapi:export` exists only where the Glue console of the environment registers the API
  Platform commands. Without it, the API Platform routes of that application are not called. The
  upgrade report names these routes as not verified.
- A route that needs a header other than `Authorization` (for example a store or locale header) or
  query parameters answers 4xx in each run. The comparison still shows a change of that answer.
- Only the top-level keys are compared, not the values or the nested attributes.

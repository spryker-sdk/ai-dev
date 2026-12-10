# Release steps

**Goal:** find the commands that staging and production must run after the normal deployment.

## 1. Keep the log

During the whole upgrade, write each release action into `.spryker-upgrade/state/release-steps.md`:
a migration, an environment variable, a one-time command, a new job, or an action that a guide names
— a migration guide, the integration guide of a new feature, a performance fix, or a security release
note.

```
| <action> | <why> | to verify / verified / not needed |
```

## 2. Prove the steps (Phase 6.8)

**Ask the developer first:**

- Which branch does production run?
- Which commands does the normal deployment run? Read them from the pipeline if it is in the
  repository.
- May you run `docker/sdk reset` two times? It deletes the local data.

**Then do these steps in this order.** Use the same deploy file in both parts. For a clean state,
prefer `docker/sdk reset`: it imports the project data, so load no other data. Wait until the
queues are empty after each reset and after the deployment.

| # | Do | State |
|---|---|---|
| 1 | Commit all changes on the upgrade branch. Check out the production branch. | |
| 2 | `docker/sdk reset` | production today |
| 3 | Check out the upgrade branch. | |
| 4 | Build the images and assets as the pipeline does, without data: `docker/sdk up --build --assets`. Then run only the normal deployment commands. | |
| 5 | `cp $UP/../../spryker-feature-install/scripts/dump-state.php .spryker-upgrade/state/` (the script needs no other file), then `script -q /dev/null docker/sdk cli php .spryker-upgrade/state/dump-state.php --dump deployed`: tables, Redis key counts per prefix, search documents, mappings and settings. | **deployed** |
| 6 | `docker/sdk reset` | |
| 7 | `script -q /dev/null docker/sdk cli php .spryker-upgrade/state/dump-state.php --dump fresh` | **fresh** |
| 8 | `php .spryker-upgrade/state/dump-state.php --compare deployed fresh`: exit 0 `EQUAL`; exit 1 lists each difference; exit 2 when a dump has no tables or both name the same file. Ids and timestamps are left out; a relation (`fk_*`, also `fk_parent_*`) compares by the natural key of the row it points to; `--dump` lists the relation columns and the search indices whose mappings or settings it could not read, and `--compare` is then exit 1, not `EQUAL`. `--dump` is exit 2 when the search or key-value host does not answer. | |

**For each difference:**

- **A command fixes it** → find the smallest command, for example
  `publish:trigger-events -r <resource>`. Do steps 1–5 again, run only that command, and compare
  again. If the difference is gone, it is a release step.
- **No command fixes it** → write down what differs and what it changes.
- **Your own tests caused it** → ignore it.

**Never:**

- `publish:trigger-events` without `-r`.
- A reset before the dump of the step before is saved.
- A command on the deployed state that the normal deployment does not run — ask first.
- Two Docker builds, resets or imports at the same time.
- Tests or page checks instead of the comparison.

## 3. Write the steps

In the handover report, use only the `verified` steps. `verified` needs `.spryker-upgrade/state/state-compare-report.json`
from step 8, newer than both dumps, with the database, key-value and search parts, equal or each
difference named in the log; `check-upgrade-report.php handover` refuses it otherwise. Row counts are no proof.

- Staging first. Production after the check on staging passes.
- Per step: the command, the reason, and that the team runs it as a pipeline job.
- Environment variables: make sure they are set, or set them, or use your own names.
- After the deployment: run the tests against the environment and check the critical workflows by
  hand.

If step 2 did not run, write that the release steps are not verified.

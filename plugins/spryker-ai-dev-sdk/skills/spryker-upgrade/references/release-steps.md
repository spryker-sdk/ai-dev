# Release steps

**Goal:** find the commands that staging and production must run after the normal deployment.

## 1. Keep the log

During the whole upgrade, write each release action into `.spryker-upgrade/state/release-steps.md`:
a migration, an environment variable, a one-time command, a new job, or an action that a guide names
— a migration guide, the integration guide of a new feature, a performance fix, or a security release
note.

```
| <action> | <why> | verified / not needed / to verify: <reason> / not proven: <reason> |
```

A note may follow the state word.

## 2. Prove the steps (Phase 6.8)

**Ask the developer first:**

- Which branch does production run?
- Which commands does the normal deployment run? Read them from the pipeline if it is in the
  repository.
- May you run `docker/sdk reset` two times? It deletes the local data.

**Then do these steps in this order.** The procedure needs two resets: the fresh dump comes first,
and the deployed state stays for the proof of each command. Use the same deploy file in both parts.
For a clean state, prefer `docker/sdk reset`: it imports the project data, so load no other data.
Wait until the queues are empty after each reset, after the deployment and after each command.

| # | Do | State |
|---|---|---|
| 1 | Commit all changes on the upgrade branch. `cp $UP/../../spryker-feature-install/scripts/dump-state.php .spryker-upgrade/state/` (the script needs no other file). | |
| 2 | `docker/sdk reset` on the upgrade branch. | fresh install |
| 3 | `script -q /dev/null docker/sdk cli php .spryker-upgrade/state/dump-state.php --dump fresh`: tables, Redis key counts per prefix, search documents, mappings and settings. | **fresh** |
| 4 | Check out the production branch. `docker/sdk reset` | production today |
| 5 | Check out the upgrade branch. Build the images and assets as the pipeline does, without data: `docker/sdk up --build --assets`. Then run only the normal deployment commands. | |
| 6 | `script -q /dev/null docker/sdk cli php .spryker-upgrade/state/dump-state.php --dump deployed` | **deployed** |
| 7 | `php .spryker-upgrade/state/dump-state.php --compare deployed fresh` | |

`--compare`: exit 0 `EQUAL`; exit 1 lists each difference; exit 2 when a dump has no tables, both
name the same file, or the two dumps leave out other columns. It writes
`state-compare-report.json`.

- Ids and timestamps are left out. A relation (`fk_*`) compares by the natural key of the row it
  points to: the declared foreign key, else the id column of the same name.
- A relation column without a target is listed as not compared. It is no difference.
- Columns that differ on every install (salted password hashes, generated secrets) are left out:
  the default list in the script. Add a known column of the project with
  `--ignore-column <table>.<column>` in both dumps.
- A search index whose mappings or settings were not read is a difference.
- `--dump` is exit 2 when the search or key-value host does not answer. It reads the key-value
  database `SPRYKER_KEY_VALUE_STORE_NAMESPACE`.

**For each difference:**

- **A command fixes it** → find the smallest command, for example
  `publish:trigger-events -r <resource>`. Run it on the deployed state. Then
  `--dump deployed-2` (a new label for each round) and `--compare deployed-2 fresh`. If the
  difference is gone and no new difference shows, it is a release step. The fresh dump stays: this
  needs no reset.
- **A command that you do not keep** changed the deployed state. Ask for one more reset. Then do
  steps 4–7 again and run only the commands that you keep.
- **A column differs on every install** and is not in the default list → name it in the log as
  such. It is no release step.
- **No command fixes it** → write down what differs and what it changes.
- **Your own tests caused it** → ignore it.

**Never:**

- `publish:trigger-events` without `-r`.
- A reset before the dump of the step before is saved.
- A command on the deployed state other than the normal deployment and the command under proof —
  ask first.
- Two Docker builds, resets or imports at the same time.
- Tests or page checks instead of the comparison.

## 3. Write the steps

In the handover report, use only the `verified` steps. `verified` needs `.spryker-upgrade/state/state-compare-report.json`
from the last `--compare`, newer than both dumps, with the database, key-value and search parts, equal or each
difference named in the log; `check-upgrade-report.php handover` refuses it otherwise. Row counts are no proof.
`to verify` and `not proven` steps go to the report as not verified, with their reason: the check lists
them as open items (exit 3).

- Staging first. Production after the check on staging passes.
- Per step: the command, the reason, and that the team runs it as a pipeline job.
- Environment variables: make sure they are set, or set them, or use your own names.
- After the deployment: run the tests against the environment and check the critical workflows by
  hand.

If step 4 did not run, write that the release steps are not verified.

# Abort, change an answer, return to fresh

Detail behind `SKILL.md` → Abort, change an answer, return to fresh.

## The three recovery paths

The run's only verbs are not "continue" and "stop" — these three recovery paths exist, and a stop must always hand the applicable one over:

- **Change an answer BEFORE boot** (the common "I picked the wrong stores" case): everything pre-boot is file edits on a fresh clone, so git is the undo. Revert the affected files (`git checkout -- <paths>` + delete created files/dirs the diff shows), update the answer in `.ai-dev/project-setup.md`, reset the affected steps' statuses to `pending`, and re-run from the earliest reverted step. Cheap for stores/data answers; identity/namespace answers touch many files — when in doubt, prefer the full return-to-fresh below over a partial revert you can't fully enumerate.
- **Change an answer AFTER boot:** file-level revert as above, plus the data/DB consequences follow `boot-and-verify` §3b (a store/catalog answer change = deletions = a DB drop via `reset`). Announce the blast radius per the destructive-op gate first.
- **Return to fresh** (a booted-once clone, an abandoned run, a hopeless half-state): (1) `git checkout -- .` + `git clean` of the run's created files — surface the `git clean` file list and get a yes first (it deletes untracked files; scope it to the paths the run created, never the developer's tooling); (2) hand the developer one `rm` command for `.ai-dev/project-setup.md`, `.ai-dev/run.log`, `.ai-dev/decision-log.md` and `.ai-dev/skill-improvement-log.md`, listing each file, for the developer to run (the run's records are the developer's to delete); (3) the developer stops/removes this project's containers and — their call — the `<namespace>_*` volumes (`docker/sdk down`; `docker volume rm` is theirs to run); (4) re-run pre-flight. A re-clone plus a new namespace is the equally valid lazy path — offer both.

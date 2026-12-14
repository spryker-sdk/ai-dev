# Skill feedback channel — `.ai-dev/skill-improvement-log.md`

Detail behind `SKILL.md` → Skill feedback channel.

## The log and its two rules

**This section describes how to report skill gaps back to the SDK maintainers.** The log is a local file in the project's `.ai-dev/` directory; nothing is transmitted anywhere.

Maintain **`.ai-dev/skill-improvement-log.md`**. Whenever any step hits a gap, surprise, workaround, or a place a tool/skill fell short — you had to fall back to a foreign interpreter, an enumerated list missed a file, a boot- or runtime-blocker, an inherited demo-data bug, a manual fix the skill didn't cover — append an entry: **symptom → root cause → which skill → suggested change**. This is the feedback trail maintainers use to improve the skills. Keep it accurate and specific; it is *for the maintainer*, not the end user.

Two rules about it:

- **The log is the ONLY feedback channel. Never edit the installed skill copies** in the target project (the harness's skills folder — `.claude/skills/**`, `.github/skills/**` — and `.cursor/**`, `.windsurf*/**`) — not even when the fix is one line, obvious, and you have verified it. A patched installed copy **forks from the source repo**, the source keeps shipping the defect, and the diff is lost the next time the plugin is reinstalled. Write the entry instead. Failure signature: a `git status` in the target project showing modified files under the installed skills folder.
- **An entry is also required for any RUNTIME defect you debugged to resolution** — not only for skill gaps. A post-boot failure you diagnosed and fixed (a queue-worker write not landing in the KV store, an index installer misbehaving) is the most expensive knowledge a long run produces, and it is unrecoverable from the conversation once the session ends. Record it in the same *symptom → root cause → which skill → suggested change* shape, naming the signature precisely enough to be pasted into `references/pitfalls.md`. Failure signature: a run whose log has no entry for a defect it spent an hour fixing.

# translate-content — translator prompt

## What every translator prompt must carry

A sub-agent inherits the work and **none** of the discipline. It loads no skill, no project
the project instructions file and none of this session's conventions, so every rule below exists for that worker only
if you wrote it into the prompt.

> A parent that uses the named tools consistently still loses that discipline at the **dispatch** if
> the prompt omits it. For example, a `general-purpose` worker told to "hand-write RFC4180 CSV with
> the file write tool" hand-rolls quoting, reaches for python to verify it, and produces both malformed
> data and a stream of permission prompts.

The first two parts — `TOOLING` (the CSV tooling) and `SKILL` (the owning skill, named as "per `translate-content`") — are the ones a worker cannot reconstruct. Paste this block into every dispatch:

```
TOOLING — do not hand-write CSV, and do not use python, awk or a heredoc to build or check it:
  create    the file must EXIST first: Write it with exactly one line — source,target
            (`add-row` on a missing file returns `csv_read: cannot open '<file>'`)
  build     php <literal path>/csv.php add-row <out.csv> --set source=... --set target=...
  bulk      php <literal path>/csv.php append <out.csv> --from <rows.csv>
  verify    php <literal path>/csv.php count <out.csv> --plain
            php <literal path>/csv.php columns <out.csv> --plain
SKILL — per `translate-content` (follow its rules below): <paste the preserve-list,
  the placeholder-parity rule and the script-family rule literally — the worker cannot read them>.
OUTPUT — exactly one file you own: map.<locale>.<NN>.csv. Scratch goes in work/<locale>/<NN>/.
```

**"Stopped by the user" on a worker means a denied tool call, not a cancellation.** A DENIED tool call
inside a sub-agent surfaces to you as `Agent "…" was stopped by user` — the notification cannot tell
a cancelled task from a denied command. Re-dispatch it with tools inside the allowlist (replacing the
shell assembly usually resolves it), or record the chunk as blocked and carry on. Never tell
the developer they stopped your work: the message does not mean the developer withdrew the
instruction.

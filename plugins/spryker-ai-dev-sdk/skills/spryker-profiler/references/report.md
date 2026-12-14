# Writing a profiling report

**Write a report when it will actually be read.** Produce one when the user asks for a
report, doc, summary or "something I can share"; when the finding is significant enough
to deserve attention on its own (a page running hundreds of queries, a regression against
a previous measurement); or when the investigation covered enough ground that the
reasoning matters as much as the numbers.

Ask which format they want if it is not obvious, and default to Markdown when there is no
signal — it renders anywhere and diffs cleanly. Use standalone HTML when the user asks for
HTML, or when the result is visual enough (comparison tables, before/after) that styling
helps. Write it to `.ai-dev/local-trash/` unless the user names a location.

### Link to the profiler, do not copy it

The rendered profiler page already presents every query, header and timing, far better
than a report can restate. Copying that content produces a document that is long, stale
the moment it is written, and impossible to verify.

So reference instead of reproduce. Every profile the script reports carries a
`profiler_url`; use it, and deep-link to the relevant panel with `?panel=<collector>`
(`propel`, `redis`, `elasticsearch`, `zed_request`, `external_http`, `time`, `memory`,
`logger`, `audit_log`, `exception`, `twig`, `events`, `request`, `router`, `session`,
`config`):

```markdown
Back Office product edit ran **261 queries** (44 duplicated) — [full SQL breakdown](http://backoffice.eu.spryker.local/_profiler/cf708c?panel=propel)
```

A good report contains the numbers, the comparison that makes them meaningful, the
conclusion, and links out for the raw detail. Quote at most a line or two of SQL when a
specific statement *is* the finding — never a dump of the panel.

**Open every report with a "Profiles this report is based on" table** — one row per
profile, with token, request, application, headline metric, and links to the relevant
panel and the overview. Sourcing scattered through the prose reads as unsourced. For a
traced action, that table *is* the request tree: list the entry request and every Zed
call beneath it, so the reader sees the cross-application shape before the analysis.
Add the per-application `/_profiler/latest` links so they can browse from there.

Two caveats worth stating in any report: profiler links only work while the profile is on
disk (Symfony prunes after two days), and they resolve only on the machine running the
environment. If the report needs to outlive that, include the few numbers it depends on
inline as well.

# When there is no data, or a metric is missing

Three layers must all be in place for a number to appear, and they fail differently:

1. **`IS_WEB_PROFILER_ENABLED`** — off by default, and set in the gitignored
   `config/Shared/config_local.php`, so it is routinely missing on a fresh checkout or a
   colleague's machine. Symptom: no profiles at all.
2. **The application plugin** — registered per application, and Zed alone has four
   separate stacks (Zed, Back Office, Backend Gateway, Backend API). Symptom: one
   application records nothing while others work.
3. **The data collector** — one plugin per metric. Symptom: profiles exist but a metric
   reports `collector: "absent"`.

**Read `references/setup.md` for the full picture**: how to enable each layer, which
applications this project currently profiles and where each writes, the `class_exists()`
guard that keeps `require-dev` plugins out of production, and the cache clear that must
follow any change. It also links the official integration docs per application — fetch
those when the installed module version disagrees with the reference.

Console commands, queue workers, and cron jobs are never profiled — the WebProfiler is
request-scoped. Use Xdebug profiling or explicit timing for those.

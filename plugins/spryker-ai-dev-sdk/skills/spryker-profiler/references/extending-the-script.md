# Extending the script

`profiler-read.php` surfaces the metrics that answer most questions, but a stored profile
holds far more than it prints — full SQL text with timestamps, request and response
headers, routing, events, Twig render data, logger entries, and every collector the
application registered. If the question needs something the script does not expose,
change the script. That is expected, not a workaround.

Reach for an edit when you find yourself wanting to:

- group or normalise SQL (strip literals so `IN (1)` and `IN (2)` collapse to one shape,
  which turns "22 similar queries" into a countable pattern)
- sort or filter on a field there is no flag for
- pull a collector the script ignores, or a field inside one it already reads
- correlate across profiles — the same URL over time, or a request against its
  sub-requests

How to do it without wasting the run:

- **Look at the data first.** `$profile->getCollector('<name>')` exposes the collector's
  own methods; check what is actually there before writing code against an assumed shape.
- **Prefer a throwaway script for one-off questions.** Copy the loading logic
  (`readProfileWithoutTree()`) into a scratch file rather than growing the shared tool
  with single-use flags.
- **Fold it back in when it generalises.** If an addition would help the next
  investigation too, add it properly — with the same care about distinguishing "absent"
  from "zero".
- **Do not hydrate the profile tree.** `FileProfilerStorage::read()` recursively loads
  parents and children and exhausts memory across many profiles; that is why the script
  decodes the stored payload directly.

Say what you changed and why when you report findings, so the numbers can be reproduced.

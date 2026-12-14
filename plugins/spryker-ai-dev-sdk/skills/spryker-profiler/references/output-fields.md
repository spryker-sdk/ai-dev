# Output fields beyond the I/O counters

### Beyond the I/O counters

The I/O metrics answer "how much work", the rest answer "why" and "is this
comparable". Reach for them when the counters alone do not explain the number:

| Field | Reads | Use it when |
|---|---|---|
| `logs` | application log | A request is slow or wrong — errors and warnings often name the cause outright. `deprecations` surfaces upgrade debt nothing else reports. |
| `audit_log` | Spryker audit log | Security/compliance events (logins, permission changes). A separate stream from `logs`, grouped by channel. |
| `exception` | thrown exception | Explaining a 4xx/5xx. `thrown: true` carries the message and status code. |
| `twig` | template rendering | Counts are fine but the page is slow — hundreds of templates points at the view layer, not storage. |
| `events` | listeners + Spryker application events | Listeners run synchronously inside the request; a large `called_listeners` is unattributed cost. |
| `http` | request + router | Tying a profile back to code: which controller and route ran. `redirect_to` explains a 3xx. |
| `session` | session payload | A large session is re-written every request — cost that no query or storage counter shows. |
| `runtime` | PHP config | **Check before comparing any timings.** `xdebug: true` inflates wall-clock several-fold; `debug: true` disables caches. Only true flags print — no `runtime` block means both were off. |

`--verbose` adds the top repeated SQL statements plus the top repeated log and audit messages,
ranked by frequency. It does **not** add per-template Twig detail.

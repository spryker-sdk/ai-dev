# Situations that need more steps

### Pages behind a login record the redirect, not the page

Zed, Back Office, and Merchant Portal redirect unauthenticated requests to the login
form — and that 302 is itself profiled. Its handful of queries looks like a plausible
answer for the page and is completely wrong. Reproduce with an authenticated session
(browser, or curl with a cookie jar and the CSRF token):

```bash
JAR=$(mktemp)
CSRF=$(curl -s -c $JAR http://backoffice.eu.spryker.local/security-gui/login \
  | grep -o 'name="auth\[_token\]" value="[^"]*"' | sed 's/.*value="//;s/"$//')
curl -s -b $JAR -c $JAR -o /dev/null \
  -d "auth[username]=admin@spryker.com" -d "auth[password]=change123" -d "auth[_token]=$CSRF" \
  http://backoffice.eu.spryker.local/login_check
curl -s -b $JAR -o /dev/null http://backoffice.eu.spryker.local/sales
```

Then check `status` in the profile you read: a 302 where you expected 200 means you
profiled the redirect, not the page.

### Back Office list screens are two requests

BO tables render an empty grid shell and fetch their rows through a separate AJAX call
at `<route>/table` (e.g. `/sales` → `/sales/index/table`). The shell is usually cheap;
the table request holds the real cost — order grids, product lists, customer lists all
follow this pattern. Profile both and report them together, or a "fast" shell hides a
heavy grid.

### Finding a problem you cannot name

When someone reports "the shop feels slow" without a specific page, rank instead of
guess, then compare the winner against its neighbours:

```bash
docker/sdk cli php $SCRIPT --worst=queries --scan=300 --limit=10
docker/sdk cli php $SCRIPT --token=<worst> --verbose
```

A big number means nothing alone. What makes it a finding is the gap: if the suspect
runs 200 queries while every other screen in the same application runs under 25, that
contrast is the evidence. The ranking output gives you both for free.

### Attributing queries to a code path

A count says the request runs 261 queries; it does not say which part is responsible.
When several code paths could own the cost, wrap them in segments and re-run:

```php
use Spryker\Shared\Propel\Logger\PropelInMemoryLogger;

PropelInMemoryLogger::startSegment('order-validation');
try {
    $this->validateOrder($orderTransfer);
} finally {
    PropelInMemoryLogger::endSegment();
}
```

The reader reports these under `database.segments`, each with its own counts. Always
pair the calls in `try`/`finally` — the logger is static, so a segment left open
attributes every later query in the request to it. Treat segments as temporary
debugging scaffolding and remove them once the culprit is found.

`references/setup.md` covers the mechanics and the gotchas.

### Separating fixed waste from a real N+1

`duplicates` counts the same statement running repeatedly. That catches redundant
re-loads, but it systematically misses the more damaging pattern — per-item queries
that differ only by parameter, which are all "unique" and never register as duplicates.

So do not stop at the duplicate count. Profile the same page for a small entity and a
large one (a product with one variant and one with six, say) and compare:

- **Total grows with item count** — a real N+1. This is what degrades as the catalog
  grows, and it is the important finding.
- **Total stays flat while duplicates are high** — fixed redundant work. Cheaper to fix
  and still worth fixing, but it will not get worse with scale.

Both are usually present at once, and they need different fixes. Expressing the result
as a shape (`queries ≈ fixed + n × items`) tells whoever fixes it which half to attack.

# Conditional steps — async operations and redirect domains

Read § Async operations when Stage 2 marks any operation async. Read § Redirect domain whitelist when any method has Flow = `redirect`.

## Async operations

For any operation marked async in Stage 2: write the pending status on command execution;
final status is set by the webhook processor. OMS conditions check against the **final** status,
not the pending one. Use timeout-driven re-evaluation, not on-enter immediate check:

```xml
<state name="authorization pending">
    <flag>exclude timeout</flag>
</state>

<event name="check authorization" onEnter="false" manual="false" timeout="5 minutes"/>
```

## Redirect domain whitelist (Phase 6)

If any method uses redirect flow, also output a `KernelConstants::DOMAIN_WHITELIST` merge block
using the domains from Stage 3:

```php
use Spryker\Shared\Kernel\KernelConstants;

$config[KernelConstants::DOMAIN_WHITELIST] = array_merge(
    $config[KernelConstants::DOMAIN_WHITELIST] ?? [],
    [
        '{psp-hosted-page-domain}',
        '{psp-hosted-page-sandbox-domain}',
    ],
);
```

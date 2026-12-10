# MVP plan rules (Step 3)

## Code-convention resolution

Projects legitimately differ — one writes interfaces per business model, another writes none. Never hardcode either; resolve the convention per project, in this order (an established convention wins outright, exactly like the plugin-stack rule above):

1. **An explicit project rule wins.** A project instructions file (`CLAUDE.md` for Claude Code, `.github/copilot-instructions.md` for GitHub Copilot) or contribution doc that *deliberately states* its convention is followed as written. (The SDK-shipped skeleton tables show canonical *shapes*, not a project rule — only the project's own stated convention counts.)
2. **No stated rule → read the existing customizations, feature code only.** Sample already-developed feature classes in the project layer — Business models, resolvers, mappers with real logic. **Config / DependencyProvider / Factory classes are excluded as evidence**: every module has them regardless of convention, so they prove nothing about how this project writes business code. Consistent interfaces on the sampled feature classes → follow that.
3. **No rule and no feature-code signal** (sparse/new project layer, or only config/DP boilerplate) → **default: no interfaces for single-implementation classes**, except the published framework seams: `…FacadeInterface`, `…RepositoryInterface`, `…EntityManagerInterface`, and plugin/extension contracts. Everything else (`…ResolverInterface`, `…MapperInterface`, one-consumer `Dependency/…To…Interface` bridges) must pass the justification check: *"what breaks if I inline this?"* — core-level rules exist for code with third-party consumers across versions; a project layer has exactly one consumer, itself. An interface nothing requires adds a file, an import, and a second place to change every signature.

Emit the finding as one line in the plan:

```
Convention: <interfaces per business model | no single-impl interfaces (default)> — evidence: <project rule at <path> | n/m existing feature classes | none>
```

## Floor and ceiling

Use the chain as the feature-expert describes. The MVP-grade check verifies that nothing is missing — proper plugin registration, project-layer transfer extension via XML, config/DI for parameters, all locales covered, ACL where applicable.

That is the **floor**. MVP also has a **ceiling**: canonical where the canonical class does real work, never the maximum skeleton. Every class beyond the canonical chain must name what breaks without it — or match the convention resolved in the Code-convention block above, which decides the interface question. The PoC justification check is not PoC-only; MVP runs it too. (Reading "canonical patterns" as the maximum skeleton ships single-implementation interfaces: a completeness floor with no ceiling.)

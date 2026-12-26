# Roadmap

**Now: v0.1, then v0.2.**

**v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `TokenService`, `RoleGuard`, `LinkRepository`, `LinkFactory` and the create form (F1). Milestone 2: `LoginEndpoint`, `SessionEnforcer`, `AccessLimiter`, `RateLimiter` (F2); every §6 rule's test lands with the component it constrains. Milestone 3: `ExpiryCleaner`, `Revoker` and the removal of the temporary user (F3, F4, F6). Milestone 4: `UseLog`, the Log tab, `Privacy` (F5). Milestone 5: `Cli`, `HealthTest`, Copy diagnostics, the multisite and uninstall suites (F7, §14).

**v0.2** (SPEC §7 "v0.2 scope", the **v0.2** parity row, F8). v0.2 issues do not wait for a v0.1 release (Mike, 2026-12-25). **v0.2 build order, after Milestone 5:** Milestone 6: `LocaleChoice`, the Language field on the create form and `--locale=` in `Cli` (F8), with `LocaleChoiceTest`, the extended `NoContentWritesTest` and `create.spec`. The row "Links beyond these" in SPEC §4 stays later until SPEC §15.1 is answered.

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).

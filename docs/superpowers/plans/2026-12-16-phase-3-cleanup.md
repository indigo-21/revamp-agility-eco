# Phase 3 Implementation Plan

**Spec:** docs/superpowers/specs/2026-12-16-phase-3-cleanup-design.md
**Constraint:** no visible behaviour change; full suite (190 tests) green after every task.

1. `composer update`; `composer audit` clean; suite.
2. `npm audit fix`; `npm run build`; compare the build output list; suite.
3. `git rm` stray files; `.gitignore`; remove commented code; check unrouted controllers; suite.
4. `.github/workflows/tests.yml`; run its commands locally.
5. `vendor/bin/pint`; suite; separate commit.
6. Suite, audit, review of the diff; report.

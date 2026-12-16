# Phase 3: dependencies, clean-up, CI (design)

Approved by the user on 2026-12-16 ("Yes, approve it", formatting commit included).

## Goal
Clear the GitHub security alerts and leftovers with no visible change, and make every pull request run the tests.

## Decisions
- PHP: `composer update` within current constraints (no major bumps). JavaScript: non-breaking `npm audit fix`; asset build must still work.
- Remove tracked `.DS_Store`, `.bak`, `-bak` files and ignore them. Remove commented-out code in `app/`, `routes/`. Delete unrouted controllers only if nothing references them.
- One GitHub Actions workflow: tests on MySQL 8, `pint --test`, `composer audit`.
- Formatting (`pint`) is one separate commit at the end.
- Branch protection (main: PR + checks, no force-push; stage/dev: no force-push or delete) only with the user's explicit go-ahead.
- Keep dev's JobsDataTable without the "All" page length.

## Non-goals
Replacing abandoned packages (simple-qrcode, nexmo-bridge), major upgrades, refactoring duplicated booking logic.

## Deploy note
Production `vendor/` is on shared storage: `composer install` changes the live site at once; run it in the release window right after the pull.

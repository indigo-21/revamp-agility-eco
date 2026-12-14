# Phase 1: web speed and broken pages

## Why

Measured on the live site: Account Reconciliation times out (504, 60 s), Document Exception errors (500), Booking Exception takes 28 s (5 MB), Manage Jobs shows rows after about 10 s, the login page loads in 17 s, and simple pages take 1.5 s on the server.

## Rule

No change to process. Same pages, columns, filters, buttons, permissions, search, sorting, 10 rows per page and CSV export of all filtered rows.

## Approaches

- **A, server-side tables (chosen for big lists):** the server sends one page at a time, as Manage Jobs already does. Looks the same; needs its own search, sort and CSV export code.
- **B, keep loading everything but fetch related data in bulk (chosen for small lists):** a small change; page size still grows with the data.
- **C, date limits or caps:** rejected, it changes what staff see.

## Changes

| Page | Change |
|---|---|
| Account Reconciliation | A. Filters, job count and Invoice button unchanged; the button handler must work on rows loaded later |
| Booking Exception, Remove Job Exception | A |
| Property Inspector Exception | B |
| Document Exception | Find the cause of the 500 with a failing test (a missing related record is the likely one); show the row with "N/A" instead of failing |
| Manage Jobs | Look up the booked date once for the 10 rows shown instead of twice per row; same matching rule. Remove the duplicated column filters |
| Login | Background image from 6000×4000 (6.2 MB) to 1920 wide, under 400 KB |
| All list pages | Load PDF and Excel code only where those buttons exist (Reminder Exceptions, Client Configuration) |
| Our own scripts and styles | Add a version to the address, so browser caching never serves an old file after a deploy |

## Server settings (applied by whoever manages AWS)

Compression, browser caching for static files, HTTP/2, and PHP OPcache. Exact Apache and PHP steps come with the plan, each with a way to check it and undo it. The 1.5 s on simple pages is re-measured afterwards; its cause is not yet confirmed.

## Testing and done

- Tests per converted page: same rows for each filter and search, same CSV, same permissions, query count independent of row count.
- After deploy, measured the same way as before: the two broken pages load; big lists show in under 4 s; login image under 400 KB.

## Not in this phase

Indexes and the Booked Date search (phase 2), code cleanup (phase 3), other pages' duplicated code.

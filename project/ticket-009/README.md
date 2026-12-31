# Ticket 009: Cover payment repository paths in the native allocator (PLF-44458)

- **ID**: ticket-009
- **Owner**: agent:codex
- **Status**: IN_PROGRESS
- **Workflow state**: PUBLICATION
- **Created**: 2026-12-31

## Goal and scope

SESSION_EXECUTION_AUTHORIZATION under the 2026-12-31 owner request for
Booking Bridge and the follow-up verification in PLF-44458 (issue #8).
The owner merged the installation in #13 at
36de4d1c495004ff1df8b6a4f36964e13dfe2bec. The three required checks passed.
There was no independent approval of that PR before the owner merge.

The installed allocator rejected three tracked files with GOV-WORKSTREAM-003.
Map only these exact paths to integration in the repository manifest. They
connect the build checks, the deployment entry point and the project contract.
Leave their contents, every other workstream and all managed hashes intact.
Routing a future ticket grants no deployment, payment or credential rights.

Review this correction independently. Verify the original mandatory TODO.md
instructions, native allocator and review gates on the adopted base as well.
This review cannot supply a missing approval for the earlier owner merge.

## Acceptance criteria

- [x] AC-01: Resolve the three exact paths and keep adjacent paths denied.
- [x] AC-02: Preserve all managed hashes, original payment rules and CI gates.
- [x] AC-03: Verify admission, governance, PHP tests and Wellman offline.

## Verification

The read-only admission probe for all three files changed from RECONCILE
to NEW_TICKET_CANDIDATE. The delivery gate accepted the combined integration
scope and each file separately. It rejected 12 claims under other workstreams,
six nearby names and three wildcard claims. The initial overlap check alone
can return a candidate for a wildcard. It grants no write permission.

All other 171 base files match the adoption tree. The 130 managed hashes,
419 bytes of original rules in mandatory TODO.md and the CI definitions match.
PHP passed all 14 booking and eight consultation groups, PersonAuth routing,
commission checks and syntax checks for 15 files. Governance passed without
warnings. Wellman reported the existing Plesk, requirement, authentication
and secrets warnings. The local checkout warning is rechecked after commit.

## Tracking boundary

This directory contains the minimal reviewed intent. Optional participant prose
and raw command logs are not required delivery output.

<!-- ticket-radar:start -->
## Ticket Radar

Initial planned-scope estimate; advisory only, not execution or merge approval.

| Measure | Initial assessment |
| --- | --- |
| Impact score | 48/100 |
| Complexity | M |
| Estimated effort | 44 min |
| Planning budget | 30 min |
| Split recommended | yes |

Diagnostics: RADAR-ACCEPTANCE-MISSING, RADAR-BUDGET-EXCEEDED.
<!-- ticket-radar:end -->

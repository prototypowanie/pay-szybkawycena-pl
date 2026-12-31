# Ticket 008: Adopt the native worktree allocator and preserve payment rules (PLF-44466)

- **ID**: ticket-008
- **Owner**: agent:codex
- **Status**: IN_PROGRESS
- **Workflow state**: PUBLICATION
- **Created**: 2026-12-31

## Goal and scope

SESSION_EXECUTION_AUTHORIZATION under the 2026-12-31 owner decision for
PLF-44458 and PLF-44466 (issue #12). Use the published adopter to
install the first governed ticket allocator and its two hosted workflows.
The managed AGENTS.md requires reading TODO.md. The start of TODO.md
preserves the prior repository instructions byte for byte, including
PersonAuth, HTTP 401, keeping HMAC credentials outside Git, and both tests.

The accepted base is `568ca74b7d40e20dca220a42433415e4ff1a369a`.
The four-file seed plan has SHA-256 `a815d70afab3f66233de3f977f74bfcc4bc945af6128ee0e7c9e3b6d0fb5d1ad`.
The reviewed 144-path plan has SHA-256 `eb5cbe1f4d8ea0bad4e409e911e55169184d714413023bcf1f42f9b530e00df2`.
The initial takeover digests cover only AGENTS.md and the standard pack map.
Local requirements for docs, logs and worktrees remain at S3.

Keep the PHP CI workflow, application, SSOT, deployment and tests unchanged.
Independent review must verify the payment test and both governance jobs.
No payment, credential, service or Plesk effect is requested.

## Acceptance criteria

- [x] AC-01: Verify first allocation, exact managed files, lock and original rules.
- [x] AC-02: Verify the payment tests, CI bindings and unchanged application paths.

## Tracking boundary

This directory contains the minimal reviewed intent. Optional participant prose
and raw command logs are not required delivery output.

<!-- ticket-radar:start -->
## Ticket Radar

Initial planned-scope estimate; advisory only, not execution or merge approval.

| Measure | Initial assessment |
| --- | --- |
| Impact score | 72/100 |
| Complexity | L |
| Estimated effort | 220 min |
| Planning budget | 30 min |
| Split recommended | yes |

Diagnostics: RADAR-ACCEPTANCE-MISSING, RADAR-BUDGET-EXCEEDED.
<!-- ticket-radar:end -->

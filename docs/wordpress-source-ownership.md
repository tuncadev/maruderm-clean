# WordPress source ownership

The repository deploys owned code, not installed WordPress core or third-party plugins. Core (including root core files), the plugin directory bootstrap index, and vendor plugin directories are runtime files. The bespoke Maruderm Nova Poshta plugin, MU plugins, both the Maruderm child theme and its Martfury parent, project data and tooling remain tracked. The theme scope is unchanged in this migration.

A fresh source checkout is not a complete WordPress installation: provision WordPress and vendor packages separately using trusted package sources, required versions and commercial licenses, and maintain a version inventory with hashes. Review customizations before replacing an installed vendor package; move reviewed owned changes into owned extension code rather than editing vendor source. Preserve installation prerequisites and database schema compatibility. Plugin/core version operations are separate from code deploys.

## One-time existing-installation migration (not a normal deploy)

**Do not use ordinary pull, checkout, reset/clean or a rollback to the old vendor-bearing tree.** Deleting paths from Git removes physical files from a clean downstream checkout, and a dirty vendor checkout ordinarily refuses the operation. The standard workflow now refuses this transition. No automated file deletion/restoration, bypass, or database action is included here.

Before separately authorized migration:
- Verify exact site identity, branch, origin, old and reviewed new SHA, fast-forward ancestry. Freeze competing deployment and update jobs; do not invoke WordPress hooks.
- Require the release delta to consist only of the exact approved vendor tracked deletions, ownership/CI/docs changes; classify other changes and unexpected untracked files individually. Preserve all custom code and locally modified/added vendor files.
- Capture recoverable backup of installed runtime, owned source, Git metadata (including ref and index) and database recovery state; record versions, checksums, permissions, symlinks, file counts and restore procedure. Verify backup and restore on a disposable installation first.
- Review a file-preserving migration in isolation on the exact old/new revisions. The migration must leave installed vendor/core bytes and permissions intact, retain new/untracked vendor files, and change Git ownership metadata only for these paths. Separately update allowlisted owned housekeeping files to the exact candidate. Require controlled failure recovery, matching before/after runtime inventories and no owned source drift. Preserve the live DB; no order sync, fiscal, SMS or TTN automation, no WordPress boot in migration.
- After reviewed handoff, confirm exact target SHA, clean owned-code status including any reviewed host-local ignore decisions, guard success, runtime byte/permission parity, and ordinary read-only site health. Verify normal deployment and scheduled read-only observability separately. Do not rollback migrated DB by restoring old vendor bytes. The original version-control protection remains in place; if any precondition fails, stop and recover metadata without altering runtime.

This procedure must be rehearsed and authorized separately for each installation. The guard and ordinary deploy remain fail-closed while the one-time handoff is pending. Ordinary deployment also requires successful worktree status reads, no added-path or ancestor collisions, and a Git fast-forward with ignored-file overwrites forbidden.

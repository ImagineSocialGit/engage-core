# Engage Core — Deployment Command Ownership

## Purpose

This maintainer-facing document defines what each deployment-related Artisan command owns.

It intentionally does not repeat the complete operator workflow. Operators should use:

```text
docs/operations/deployment-runbook.md
```

## Source/runtime boundary

Normal application bootstrap does not run migrations.

After the modular migration path-selection cutover:

```text
normal runtime migration registration
    platform path only

optional module schema
    selected explicitly by module installation/migration commands
```

Runtime module enablement, provider loading, and migration-directory existence are not substitutes for installation-ledger state.

Migration ownership is explicit at the directory boundary. `config/module_migrations.php` declares owned paths only; direct-child migration files inside those paths are the authoritative inventory. `schemaVersion` is derived from the discovered file count for compatibility and is not a manually maintained release number. The installation ledger records the accepted SHA-256 checksum map for each installed module scope.

## Command ownership

### `engage:deployment-plan`

```text
read-only
resolves environment/runtime requirements for the configured client/module set
reports blocking names/reasons without exposing secret values
contributes external/provider setup steps
does not mutate environment files or infrastructure
```

### `engage:environment:sync --write-missing`

```text
adds missing operator-owned required variable names only; never managed signing placeholders
does not invent values
does not overwrite existing values
does not delete values
preserves the approved root/client secret-file access policy
```

Variable necessity, ownership and filesystem access are specified only in `client-environment-reference.md`.

### `engage:refresh`

Development/disposable-environment rebuild only. It must run the **read-only** deployment preflight before the destructive `db:wipe` step and refuse a wipe if the selected client's enabled runtime requirements are not satisfied. It is not a production deployment procedure.

### `engage:install`

New-client/new-environment application installer.

Owns these stages:

```text
1. deployment preflight
2. platform migrations
3. configured schema-owning module installation
4. preset synchronization
5. setup validation
6. optional interactive CRM-user creation after successful installation
```

`--installation-only` explicitly runs the installation boundary before managed credential delivery. It uses `setup:validate --installation`; full readiness is still required before functional acceptance/activation. See [the deployment plan contract](deployment-orchestrator-contract.md#installation-before-managed-signing-credential-delivery). Without the flag, installation and refresh retain strict final environment preflight.

`--no-create-user` is the non-interactive/controlled-rebuild choice when the environment-owned CRM user is created separately.

An explicit `--modules=` selection may add schema scope, but may not omit configured enabled schema required by the runtime deployment plan.

### `migrate --force`

```text
platform migrations only
```

Do not treat it as an all-module migration command.

### `modules:preflight [module]`

```text
read-only
inspects the enabled schema set or one module dependency closure
compares accepted migration checksums with discovered source and Laravel migration history
blocks changed or removed accepted history and unsafe first-baseline rollouts
does not write migration or module-installation ledgers
```

### `modules:install <module> --force`

```text
installs the requested module's schema-owning dependency closure
uses migration files discovered inside explicitly owned directories
adopts an already-current untracked scope through the normal executor
runs only required pending discovered migrations
runs checksum/history preflight under the migration lock before mutation
does not install unrelated optional modules
```

### `modules:migrate --force`

```text
upgrades every ledger-installed module scope
runs checksum/history preflight before any module migration or ledger mutation
accepts the new checksum baseline only after the scope reaches installed/current state
does not install arbitrary enabled-but-uninstalled optional modules
```

### `modules:migrate <module> --force`

```text
upgrades one installed module dependency closure
```

### `modules:reconcile <module> --force`

```text
adopts already-current schema into the module installation ledger
runs no migrations
must not be used to conceal partial, missing, or checksum-drifted migration history
```

### `modules:status [module]`

```text
read-only
inspects discovered migration files, ledger state, derived schema version, manifest identity, and checksum integrity
```

### `presets:sync`

```text
materializes configured DB-owned definitions
is not schema migration
may create/update preset-owned records according to ownership contracts
does not imply that every contributed definition is activated for runtime use
```

### `setup:validate`

```text
read-only readiness gate
validates current schema/config/provider/runtime contracts represented by contributors
errors block handoff
warnings require deliberate review
```

### `engage:user:add`

```text
creates an operational CRM login through hidden password input
user credentials are not environment configuration
```

### `engage:user:password <email>`

```text
explicitly resets one CRM login password through hidden input
```

## Pre-ledger databases

Reconciliation is valid only when the selected schema is already fully current.

For mixed existing states:

```text
current
partial
not_migrated
```

do not bulk-reconcile.

The safe executor path is:

```text
run platform migrations so module_installations and its checksum column exist
run modules:preflight before module mutation
use modules:install for enabled schema scopes that require installation/adoption
allow the normal executor to adopt current scopes
allow the normal executor to run registered pending migrations for partial/not_migrated scopes
ignore disabled optional scopes
```

The audit/fix path automates this decision and must never edit installation-ledger rows directly. A migration already accepted on a live database is immutable: change schema with a new migration rather than editing or deleting accepted history.

For the first checksum-ledger rollout, deploy this infrastructure without unrelated module migrations. Run platform migrations first, then `modules:preflight`; schema-current installed scopes may report baseline warnings. `modules:migrate --force` records those initial baselines without replaying current migrations, after which preflight must be clean.

## Module-specific post-install registry

Only commands not already owned by `engage:install` or `presets:sync` belong here.

### Forms external-intake credential issuance

Condition:

```text
Forms selected and external intake required
Committed caller policy present with explicit allowed forms and domains
Caller registration and protected credential delivery not yet completed
```

Use the approved `engage deploy client` internal-caller registration and
credential lifecycle after its delivery phase is implemented. The former
`forms:external-intake:issue-secret` command has been retired because it printed
credential material and bypassed controller custody. Caller metadata alone does
not authorize a form or prove credential equality.

After installing values:

```bash
php artisan optimize:clear
php artisan setup:validate
```

No other current module requires a mandatory module-specific post-install command beyond the normal install/preset lifecycle.

## Failure semantics

```text
platform migration failure
    correct the database/migration problem and rerun

module installation failure
    inspect modules:status, correct the registered schema/path issue, rerun the installer

module upgrade failure
    inspect modules:status, correct the affected installed scope, rerun modules:migrate

preset synchronization failure
    correct preset/config ownership/contracts, rerun presets:sync or the owning installer stage

setup validation failure
    correct the reported readiness issue; do not bypass it

current schema with no ledger row
    reconcile only after status proves the scope is fully current
```

Never mark ledger rows manually merely to clear an error.

Never run optional module migration directories with broad ad-hoc `migrate --path` commands.
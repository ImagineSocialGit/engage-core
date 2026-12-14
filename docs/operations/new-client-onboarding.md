# New Client Onboarding — Engage Core + Engage SEO

## Purpose and authorities

This is the **one starting point** whenever creating a new client for Engage Core, Engage SEO, or both. It owns the sequence and the completion checklist, not the implementation details of all the underlying tools.

- **Core staging/production launch, update, audit and rollback:** `docs/operations/deployment-runbook.md` (sole operator deployment authority).
- **Core private packages, module/provider contribution and local symlinks:** `docs/architecture/client-packages.md`.
- **Core environment ownership, permissions and isolation:** `docs/operations/client-environment-reference.md`.
- **Provider accounts, DNS and service setup:** `docs/operations/client-third-party-services-checklist.md`.
- **Core/SEO database topology:** `docs/architecture/cross-platform-deployment-topology.md`.
- **Errors and drift:** `docs/operations/deployment-safety-and-troubleshooting.md`.

Do not substitute an archived Project State transfer workflow for a new-client launch, or edit version-controlled code/configuration on staging or production.

## 0. Define the identities and scope

Before running scripts, record:

- Legal client/business name, timezone, canonical public domain, owner and operator contact.
- Platform choice: `core`, `seo`, or both; required modules, verticals, integration packages and presets.
- **Separate names per platform** when both are used. Each client key, local client-repository directory basename and remote GitHub repository name must be identical for that platform; never assume both platforms use the same key.
- Which system owns each hostname, database, payment/provider account, webhook endpoint and customer-facing journey.
- Whether the owner has provided or approved access to domain, DNS, email, payment and other third-party accounts.
- Staging and production runtime topology, release acceptance requirements, and data/backup ownership.

Example (Holly Hatcher Education Foundation):

| Platform | Client key = repository basename = GitHub name |
| --- | --- |
| Core | `holly-hatcher-ef-core` |
| SEO | `holly-hatcher-ef-seo` |

Engage Core's nested client repository lives at `engage-core/client/<core-key>/`, not automatically at `/var/www/<core-key>`. If that distinction matters to a workstation layout, review the location before creating any remote repository. The GitHub basename still matches the nested repository directory basename.

## 1. Create the Core client in development

From the trusted development checkout:

```bash
cd /var/www/engage-core
bash -n scripts/create-client.sh
./scripts/create-client.sh holly-hatcher-ef-core America/Chicago \
  --name "Holly Hatcher Education Foundation" \
  --preset basic \
  --modules billing \
  --dry-run
```

Review the planned client key, paths, GitHub owner, preset and optional modules. `core` is always on and must **not** appear in the explicit optional-module list. `--modules` intentionally replaces the `basic` template's Tasks + Workflow module choice without editing generated files after creation.

After reviewing the plan:

```bash
./scripts/create-client.sh holly-hatcher-ef-core America/Chicago \
  --name "Holly Hatcher Education Foundation" \
  --preset basic \
  --modules billing
```

The command checks GitHub authentication, creates a **private** remote repository, commits and pushes the generated client config, and by default calls `bootstrap-client-local.sh`. That bootstrap selects the client in the **development** root `.env`, provisions an isolated local MySQL database/user using privileged local socket authentication when available (interactive MySQL administrator password fallback otherwise), runs `engage:install --installation-only --local-default-user`, and verifies CLI/PHP-FPM runtime identity. Final deployment-plan and setup validation, managed credential delivery if applicable, and functional acceptance remain separate. It does **not** deploy to staging or production. The machine must have the required sudo and MySQL permissions before starting. The bootstrap creates `admin@example.test` with password `password` only when the local database has no CRM users. Existing logins and hashes are never changed. This fixed development credential is not available to staging/production or ordinary CRM account creation. Local database, signing and provider credentials retain their existing provisioning policy. Operator input convention: state constraints before asking for values and allow correction of invalid entries without discarding completed steps. Manual CRM creation/reset follows this convention; other interactive commands should follow it as they are revised. No MySQL root password is stored, and no authentication plugin or sudo policy is changed.

Use `--skip-local-bootstrap` when intentionally creating and pushing source first (e.g. to compose new Composer packages before installing the runtime). Resume later with:

```bash
./scripts/bootstrap-client-local.sh holly-hatcher-ef-core
```

For Infrastructure-guided Development New, source creation and local install
are separately approved. After source-only publication and configuration use
`./scripts/bootstrap-client-local.sh CLIENT --new-database` for a strictly fresh
local runtime. This mode rejects an existing client environment, database or
account and never uses account alteration or database adoption. A failed
attempt can leave newly created resources; inspect them before recovery.
The existing no-flag reconciliation behavior is unchanged.

**Safety:** `create-client.sh` publishes the GitHub repository before local bootstrap. A later bootstrap failure does not remove the remote/client checkout. Repair the reported issue and rerun the bootstrap; do not create a second remote. Local bootstrap changes the shared development checkout's selected `CLIENT_KEY` and its config cache; it does not leave every client active simultaneously.

## 2. Select modules and configure the client

The source of truth for optional module enablement is:

```text
client/<core-key>/config/modules.php
```

To discover the available built-in and installed-package modules:

```bash
./scripts/add-client-modules.sh holly-hatcher-ef-core --list
```

To add optional modules without overwriting existing selections:

```bash
./scripts/add-client-modules.sh holly-hatcher-ef-core donations --dry-run
./scripts/add-client-modules.sh holly-hatcher-ef-core donations
```

Run the Donations commands **only after** its private Composer package is installed and its module is contributed through `client_packages.php`. Packages are not enabled simply because Composer installed them. Commit client-config changes to the **client repository**, not the platform repository.

Client `.env` contains local runtime credentials and is ignored by Git. Keep root process keys in root `.env`; client-scoped keys belong in `client/<core-key>/.env`. Never copy `.env.example` wholesale or commit secrets. Run the plan to discover required values:

```bash
php artisan engage:deployment-plan
php artisan engage:environment:sync --write-missing
php artisan engage:deployment-plan
```

Do not add Messaging, Events, Forms, Tasks, Workflow, Commerce, or other modules to a new client without a concrete workflow requiring them.

## 3. Scaffold, install, and develop private Composer packages

Use the **single** Core package workflow, documented in `docs/operations/private-package-workflow.md`, after choosing the client. Each package is a separate private Git repository, not part of the Core or client Git histories. All generated package, directory and GitHub repository basenames match.

Create a new package only once; `--dry-run` performs no mutations:

```bash
./scripts/package.sh create engage-integration-stripe \
  --type integration \
  --description 'Stripe billing collection adapter for Engage Core' --dry-run
./scripts/package.sh create engage-integration-stripe \
  --type integration \
  --description 'Stripe billing collection adapter for Engage Core'
```

For the optional nonprofit vertical, use `--type vertical` with `engage-donations`. Provider-neutral libraries use `--type library`.

With `CLIENT_KEY=holly-hatcher-ef-core` selected in the local Core `.env`, install only the approved package from its published private remote into the **client-owned** nested Composer project:

```bash
./scripts/package.sh install holly-hatcher-ef-core \
  /var/www/engage-integration-stripe --dry-run
./scripts/package.sh install holly-hatcher-ef-core \
  /var/www/engage-integration-stripe --link
./scripts/package.sh verify holly-hatcher-ef-core
```

This keeps `composer.json`/`composer.lock` in the client repository, adds the selected-client package manifest from package metadata, and uses the existing local-only link helper. The CLI **refuses** to replace an existing hand-maintained `client_packages.php`; migrate that client deliberately rather than overwriting it.

During development, use `package.sh link` and `package.sh unlink` to switch between local source and the committed lock-pinned package version. Changes to package dependencies/autoload require Composer reconciliation, not only a symlink. Commit the package, client configuration and platform repositories separately. **Never deploy symlinks to staging/production.**

Only after an optional vertical's module definition and schema are implemented, installed and registered should its module key be enabled via `add-client-modules.sh`. Follow the package workflow guide for environment key declarations, metadata sync and safe deployment.

## 4. Validate the Core development runtime

After applying package, module or schema changes, select the client, clear stale config, reconcile approved schema and run focused tests **against a dedicated MySQL test database**:

```bash
php artisan optimize:clear
php artisan engage:deployment-plan
php artisan modules:preflight
php artisan modules:status
php artisan setup:validate
```

Use `modules:install <module>` or `modules:migrate` only as prescribed in `docs/architecture/deployment/command-ownership.md`. Running `engage:refresh` or schema-destructive commands is permitted only on verified disposable development databases, never production or a production-backed SEO preview. Validate actual CRM/operator surfaces and server-to-server behavior manually, not by brittle UI-copy assertions.

For payments: use Stripe test keys, test webhooks, test checkout cards and asynchronous completion cases. The Core webhook reconciliation is authoritative; a browser success return is not evidence of a settled donation. Test QR codes against the stable SEO `/donate` URL, never a temporary Stripe session URL. Check receipt/acknowledgment rules separately.

Before deployment, commit and push the **platform**, **private packages** and **client** repositories, then ensure the client's lockfile references reachable approved package commits. The staging server must be able to fetch those locked packages with its authorized credentials.

### Client-owned source and webinar content checks

Core's ordinary regression suite uses synthetic client configuration and does not discover other client repositories. Run the following separately when validating the selected client's own source, using the Core test runtime and an explicitly selected, trusted client checkout:

```bash
cd /var/www/engage-core
ENGAGE_CLIENT_CONTRACT_ROOT="$PWD/client/<CLIENT_KEY>" CLIENT_KEY= DB_URL= \
    TELNYX_REAL_SEND_TEST=false php vendor/bin/phpunit \
    --fail-on-warning --fail-on-risky --fail-on-skipped \
    tests/ClientContracts/ClientPhpRuntimeSourceOutputSafetyTest.php
```

For a client with a `config/webinars/register/content.php` override, also run:

```bash
ENGAGE_CLIENT_CONTRACT_ROOT="$PWD/client/<CLIENT_KEY>" CLIENT_KEY= DB_URL= \
    TELNYX_REAL_SEND_TEST=false php vendor/bin/phpunit \
    --fail-on-warning --fail-on-risky --fail-on-skipped \
    tests/ClientContracts/ClientWebinarRegistrationConsentContentConfigTest.php
```

These are explicit client-validation gates, not part of Core's default Feature suite. The webinar check evaluates the selected client's base content and each series override using the same contract assertions as Core's synthetic cases. A client without its own webinar registration content does not need the second command. A missing selected checkout or missing explicitly requested content fails the corresponding audit. No other client repositories are required; client runtime environments and live provider credentials are not inputs to these checks. Include the applicable commands in the selected client's own validation before publishing changes to its source or content. They do not replace functional acceptance.

## 5. Set up Engage SEO, when selected

Engage SEO has its **own** client key, client repository, local installation and deployment lifecycle. Do not create its client by renaming or copying the Core client repository.

Create the SEO client from the SEO checkout using its verified client bootstrap script and SEO-specific baseline; verify that the resulting local repository basename and private GitHub repository name match the SEO client key. For Holly Hatcher, both must be `holly-hatcher-ef-seo`.

**SEO command verification required:** the exact current SEO creation/launch command interface has not been included in the Core source snapshots reviewed for this document. Inspect the current SEO `scripts/create-client.sh` and its deployment runbook before adding literal SEO commands here. Do not invent a cross-platform one-line deployment command or assume Core launch scripts manage SEO.

For the combined public workflow, SEO owns the donation page and its branded form; Core owns the donation/payment state; Stripe owns the sensitive payment controls. Integrate via explicit configured authenticated interfaces. Keep Core keys and Stripe secret keys out of client-side JavaScript.

### Local updates of an accepted Core client

The guided Infrastructure Development Update uses `scripts/bootstrap-client-local.sh <client-key> --existing-database` only after reviewing published platform/client revisions and the accepted local database identity. The client must already be selected and have its original client database environment. The strict update performs no privileged database/account provisioning, requires the existing application database connection to succeed before installation, skips administrator creation, and uses the normal non-destructive installation path. A missing environment, invalid database connection, or failed installation is a blocker rather than permission to allocate or repair credentials. Functional acceptance is separate from successful installation.

## 6. Launch Core staging

**Use only the current Core deployment authority** rather than ad hoc SSH checkout editing:

```bash
cd /var/www/engage-core
bash scripts/operations/launch-client-environment.sh new
```

Select the verified **staging** environment, `holly-hatcher-ef-core` client repository, root domain, Core-owned hosts and topology in the interactive launcher. The launcher stages the approved Core/client source, dependencies and locked packages, isolated staging database, environment requirements, module migrations, Nginx, TLS, Horizon, Scheduler and final verification, stopping for operator-owned work. Save the non-secret launcher state file for `resume`, `update` and `add-modules` operations.

Core staging is an isolated development/test database. **SEO/Artist staging is different:** by documented default it previews production content on a shared production database; do not run migrations, refreshes, seeders or background side-effect workers against that preview. Confirm the actual SEO topology before exposing a staging URL.

Validate Core staging with the launcher's read-only audit and the feature-specific acceptance paths in the deployment runbook, including signed webhook delivery and reconciliation where applicable. Never use live payment credentials during payment test exercises.

## 7. Launch production

Production requires approved code and committed client configuration, working private-package access, provider ownership and DNS/TLS readiness, a backup/restore plan, and green staging acceptance. Ensure live provider keys and webhook endpoints are configured only for the intended production runtime.

Use the same **new** launcher workflow with production selected:

```bash
bash scripts/operations/launch-client-environment.sh new
```

Follow `docs/operations/deployment-runbook.md` for interactive pauses, verified environment values, app/server ownership, migrations, runtime process setup and final audit. Production is **deploy-only**. Do not manually patch repository source or run `engage:refresh`, `migrate:fresh`, or production-side tests. Use the launcher's `update` and `add-modules` commands for subsequent approved changes; preserve the generated state files.

For SEO production, use its own approved deployment pipeline after separately verifying SEO's source and database topology. The cross-platform operator must prove public URLs resolve to the correct owning applications, then exercise a real end-to-end payment in a controlled manner before accepting live donations.

## 8. Completion gate and recordkeeping

Mark a client launched only when all of the following are true:

- [ ] Each platform has the intended client key, local repository basename and matching private remote repository basename; source refs are recorded.
- [ ] The right module closure, package versions, service providers, migrations and Composer lockfiles are committed and installed; no local package symlinks remain on targets.
- [ ] Dev, staging and production have intentionally separate secrets, account permissions, app keys, DB identities and cache/Redis/Horizon prefixes; verified filesystem permissions deny unauthorized readers.
- [ ] Only the intended service owns each public hostname and Nginx document root; DNS/TLS/redirects and canonical URLs are verified.
- [ ] Core staging is isolated; SEO preview staging's actual database privileges and write/worker restrictions are verified.
- [ ] Setup validation, migration preflight/status, host/process audit, Horizon and Scheduler checks pass for the enabled capabilities.
- [ ] End-to-end forms, payments, receipts, webhooks and QR links pass their applicable acceptance tests without relying on browser redirects as financial evidence.
- [ ] Client-owned third-party accounts, support ownership, operator access and handoff records are documented.
- [ ] Backups/restoration, update/rollback ownership, monitoring, incident contacts and launch acceptance are recorded.

This page is a **workflow entry point**. Keep all deep command, provider, environment and architecture detail in the authority documents linked above. If one of those authorities changes, update this sequence instead of copying or forking the original instructions.
#!/usr/bin/env bash

set -euo pipefail

usage() {
  cat <<'USAGE'
Usage:
  ./scripts/create-client.sh client-key timezone [options]

Options:
  --name "Client Name"
      Explicit human-readable client name.

  --preset PRESET
      Client product family. Supported presets:
        basic   Tasks + Workflow. Default.
        artist  Artist client family.

  --modules MODULE[,MODULE...]
      Override the initial explicit optional-module selection from the starter preset.
      Example: --modules billing (Core is always on).

  --onboarding-package-plan FILE
      Reviewed external Core package revisions and explicit external module choices.
      Requires --skip-local-bootstrap; creates a locked source package only.

  --skip-local-bootstrap
      Create and push client source without selecting/installing the local runtime.

  --dry-run
      Validate and preview client creation without creating a Git repository.

  --starter-package PACKAGE
      Creation-time starter package for presets that define package choices.
      Artist packages:
        audience    Fan engagement, inbound replies, media, and reporting. Default.
        management  Tasks, workflow, relationships, and automation.
        full        Artist Audience + Artist Management.

      Starter packages choose the initial explicit module list and runtime preset
      package. They do not change runtime module ownership: config/modules.php
      remains authoritative after creation, and modules may be added later.

  -h, --help
      Show this help.

Environment overrides:
  ENGAGE_CORE_WEB_GROUP=www-data
  ENGAGE_CORE_GITHUB_OWNER=ImagineSocialGit

The command builds the selected client package, initializes it as a Git
repository, creates a private GitHub repository, pushes the initial main branch,
then bootstraps the new client as the active local development runtime.

Examples:
  ./scripts/create-client.sh example-client America/Chicago

  ./scripts/create-client.sh stevie-woodward-crm America/Chicago \
    --name "Stevie Woodward" \
    --preset artist \
    --starter-package audience

  ./scripts/create-client.sh thompson-square-core America/Chicago \
    --name "Thompson Square" \
    --preset artist \
    --starter-package full
USAGE
}

CLIENT_KEY=""
CLIENT_TIMEZONE=""
CLIENT_NAME=""
CLIENT_PRESET="basic"
CLIENT_STARTER_PACKAGE=""
CLIENT_MODULE_OVERRIDES=""
ONBOARDING_PACKAGE_PLAN=""
SKIP_LOCAL_BOOTSTRAP=false
DRY_RUN=false
WEB_GROUP="${ENGAGE_CORE_WEB_GROUP:-www-data}"
GITHUB_OWNER="${ENGAGE_CORE_GITHUB_OWNER:-ImagineSocialGit}"

while (($#)); do
  case "$1" in
    --name)
      [[ $# -ge 2 ]] || {
        echo "--name requires a value." >&2
        exit 1
      }
      CLIENT_NAME="$2"
      shift 2
      ;;
    --preset)
      [[ $# -ge 2 ]] || {
        echo "--preset requires a value." >&2
        exit 1
      }
      CLIENT_PRESET="$2"
      shift 2
      ;;
    --modules)
      [[ $# -ge 2 && -n "$2" ]] || {
        echo "--modules requires a comma-separated list." >&2
        exit 1
      }
      CLIENT_MODULE_OVERRIDES="$2"
      shift 2
      ;;
    --onboarding-package-plan)
      [[ $# -ge 2 && -n "$2" && -z "$ONBOARDING_PACKAGE_PLAN" ]] || {
        echo "--onboarding-package-plan requires one file." >&2
        exit 1
      }
      ONBOARDING_PACKAGE_PLAN="$2"
      shift 2
      ;;
    --skip-local-bootstrap)
      SKIP_LOCAL_BOOTSTRAP=true
      shift
      ;;
    --dry-run)
      DRY_RUN=true
      shift
      ;;
    --starter-package)
      [[ $# -ge 2 ]] || {
        echo "--starter-package requires a value." >&2
        exit 1
      }
      CLIENT_STARTER_PACKAGE="$2"
      shift 2
      ;;
    -h|--help)
      usage
      exit 0
      ;;
    --*)
      echo "Unknown option: $1" >&2
      usage >&2
      exit 1
      ;;
    *)
      if [[ -z "$CLIENT_KEY" ]]; then
        CLIENT_KEY="$1"
      elif [[ -z "$CLIENT_TIMEZONE" ]]; then
        CLIENT_TIMEZONE="$1"
      else
        echo "Unexpected positional argument: $1" >&2
        usage >&2
        exit 1
      fi
      shift
      ;;
  esac
done

if [[ -z "$CLIENT_KEY" || -z "$CLIENT_TIMEZONE" ]]; then
  usage >&2
  exit 1
fi

if [[ -n "$ONBOARDING_PACKAGE_PLAN" && "$SKIP_LOCAL_BOOTSTRAP" != true ]]; then
  echo "External package composition requires --skip-local-bootstrap." >&2
  exit 1
fi

# Enforce the persisted Core environment before invoking GitHub, checking
# external services, or constructing a temporary client source checkout.
# Read-only previews remain available regardless of environment.
if [[ "$DRY_RUN" != true ]]; then
  ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
  python3 "$ROOT_DIR/scripts/operations/lib/creation_environment.py" \
    "$ROOT_DIR" "Client creation"
fi

if [[ ! "$CLIENT_KEY" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
  echo "Client key must start with a lowercase letter or number and contain only lowercase letters, numbers, hyphens, and underscores."
  exit 1
fi

if [[ -n "$CLIENT_NAME" && "$CLIENT_NAME" =~ [[:cntrl:]] ]]; then
  echo "Client name must not contain control characters."
  exit 1
fi

if [[ ! "$CLIENT_PRESET" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
  echo "Invalid client preset: $CLIENT_PRESET"
  exit 1
fi

if [[ -n "$CLIENT_STARTER_PACKAGE" && ! "$CLIENT_STARTER_PACKAGE" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
  echo "Invalid starter package: $CLIENT_STARTER_PACKAGE"
  exit 1
fi

if [[ ! "$GITHUB_OWNER" =~ ^[A-Za-z0-9][A-Za-z0-9-]*$ ]]; then
  echo "Invalid GitHub owner: $GITHUB_OWNER"
  exit 1
fi

for command in php python3 git gh getent; do
  if ! command -v "$command" >/dev/null 2>&1; then
    echo "$command is required to create a client and its GitHub repository."
    exit 1
  fi
done

if ! getent group "$WEB_GROUP" >/dev/null 2>&1; then
  echo "Web server group does not exist: $WEB_GROUP"
  echo "Set ENGAGE_CORE_WEB_GROUP when the PHP-FPM group is not www-data."
  exit 1
fi

if ! gh auth status --hostname github.com >/dev/null 2>&1; then
  echo "GitHub CLI is not authenticated for github.com."
  echo "Run: gh auth login"
  exit 1
fi

php -r '
$timezone = $argv[1] ?? "";

if (! in_array($timezone, timezone_identifiers_list(), true)) {
    fwrite(STDERR, "Invalid timezone: {$timezone}\n");
    exit(1);
}
' "$CLIENT_TIMEZONE"

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CLIENTS_DIR="$ROOT_DIR/client"
CLIENT_DIR="$CLIENTS_DIR/$CLIENT_KEY"
TEMP_CLIENT_DIR=""
GITHUB_REPOSITORY="$GITHUB_OWNER/$CLIENT_KEY"
GITHUB_SSH_URL="git@github.com:${GITHUB_REPOSITORY}.git"
PRESET_TEMPLATES_DIR="$ROOT_DIR/docs/config-templates/client-presets"
PRESET_TEMPLATE_DIR="$PRESET_TEMPLATES_DIR/$CLIENT_PRESET"
STARTER_PACKAGE_RESOLVER="$ROOT_DIR/scripts/resolve-client-starter-package.php"
STARTER_PACKAGES_FILE="$ROOT_DIR/docs/config-templates/client-starter-packages/$CLIENT_PRESET.php"

if [[ ! -d "$PRESET_TEMPLATE_DIR" ]]; then
  echo "Unsupported client preset: $CLIENT_PRESET"
  echo
  echo "Available presets:"
  find "$PRESET_TEMPLATES_DIR" \
    -mindepth 1 \
    -maxdepth 1 \
    -type d \
    -printf '  %f\n' \
    | sort
  exit 1
fi

if [[ ! -f "$PRESET_TEMPLATE_DIR/config/modules.php" ]]; then
  echo "Client preset is missing config/modules.php: $PRESET_TEMPLATE_DIR"
  exit 1
fi

if [[ ! -f "$STARTER_PACKAGE_RESOLVER" ]]; then
  echo "Starter-package resolver is missing: $STARTER_PACKAGE_RESOLVER"
  exit 1
fi

for reserved_path in \
  config/client.php \
  .env \
  .env.example \
  .gitignore \
  README.md
do
  if [[ -e "$PRESET_TEMPLATE_DIR/$reserved_path" ]]; then
    echo "Client preset must not own generated/reserved path: $reserved_path"
    echo "Preset: $CLIENT_PRESET"
    exit 1
  fi
done

if [[ -e "$CLIENT_DIR" ]]; then
  echo "Client already exists: $CLIENT_DIR"
  exit 1
fi

if gh repo view "$GITHUB_REPOSITORY" --json nameWithOwner >/dev/null 2>&1; then
  echo "GitHub repository already exists: $GITHUB_REPOSITORY"
  echo "Refusing to attach a new client scaffold to an existing remote repository."
  exit 1
fi

GIT_AUTHOR_NAME="$(git -C "$ROOT_DIR" config user.name 2>/dev/null || true)"
GIT_AUTHOR_EMAIL="$(git -C "$ROOT_DIR" config user.email 2>/dev/null || true)"

if [[ -z "$GIT_AUTHOR_NAME" || -z "$GIT_AUTHOR_EMAIL" ]]; then
  echo "Git author identity is required before creating a client repository."
  echo "Configure user.name and user.email in this Core checkout or globally."
  exit 1
fi

mkdir -p "$CLIENTS_DIR"
TEMP_CLIENT_DIR="$(mktemp -d "$CLIENTS_DIR/.${CLIENT_KEY}.creating.XXXXXX")"

cleanup() {
  if [[ -n "$TEMP_CLIENT_DIR" && -d "$TEMP_CLIENT_DIR" ]]; then
    rm -rf "$TEMP_CLIENT_DIR"
  fi
}

trap cleanup EXIT

if [[ -z "$CLIENT_NAME" ]]; then
  CLIENT_NAME="$(
    echo "$CLIENT_KEY" \
      | tr '_-' '  ' \
      | awk '{
          for (i = 1; i <= NF; i++) {
            $i = toupper(substr($i, 1, 1)) substr($i, 2)
          }
        } 1'
  )"
fi

CLIENT_NAME_PHP="$(php -r 'echo var_export($argv[1], true);' "$CLIENT_NAME")"
CLIENT_KEY_PHP="$(php -r 'echo var_export($argv[1], true);' "$CLIENT_KEY")"
CLIENT_TIMEZONE_PHP="$(php -r 'echo var_export($argv[1], true);' "$CLIENT_TIMEZONE")"

mkdir -p "$TEMP_CLIENT_DIR/config"
mkdir -p "$TEMP_CLIENT_DIR/resources/views"
mkdir -p "$TEMP_CLIENT_DIR/resources/images/raw"

cp -R "$PRESET_TEMPLATE_DIR/." "$TEMP_CLIENT_DIR/"

STARTER_PACKAGE_RESOLUTION_JSON="$(
  php "$STARTER_PACKAGE_RESOLVER" \
    "$PRESET_TEMPLATE_DIR" \
    "$STARTER_PACKAGES_FILE" \
    "$CLIENT_STARTER_PACKAGE" \
    "$TEMP_CLIENT_DIR/config/modules.php"
)"

mapfile -t STARTER_PACKAGE_RESOLUTION < <(
  php -r '
$data = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

foreach (["starter_package", "starter_package_name", "runtime_preset"] as $key) {
    $value = $data[$key] ?? "";

    if ($value !== null && ! is_string($value)) {
        fwrite(STDERR, "Invalid starter-package resolver output for {$key}.\n");
        exit(1);
    }

    echo ($value ?? "")."\n";
}
' "$STARTER_PACKAGE_RESOLUTION_JSON"
)

CLIENT_STARTER_PACKAGE="${STARTER_PACKAGE_RESOLUTION[0]:-}"
CLIENT_STARTER_PACKAGE_NAME="${STARTER_PACKAGE_RESOLUTION[1]:-}"
CLIENT_RUNTIME_PRESET="${STARTER_PACKAGE_RESOLUTION[2]:-}"

if [[ -z "$CLIENT_RUNTIME_PRESET" ]]; then
  echo "Starter-package resolver did not return a runtime preset."
  exit 1
fi

CLIENT_RUNTIME_PRESET_PHP="$(php -r 'echo var_export($argv[1], true);' "$CLIENT_RUNTIME_PRESET")"

# Preset families are templates, not forced product bundles. A caller may
# explicitly replace the initial optional modules without changing the
# creation-time preset resolver or the runtime preset package.
if [[ -n "$CLIENT_MODULE_OVERRIDES" ]]; then
  php -r '
require dirname($argv[1], 2)."/vendor/autoload.php";
$definitions = require $argv[1];
$available = $definitions["modules"] ?? null;
if (! is_array($available)) {
    fwrite(STDERR, "Root module definitions are missing.\n");
    exit(1);
}
$requested = explode(",", $argv[2]);
$selected = [];
foreach ($requested as $value) {
    $key = trim($value);
    if ($key === "" || preg_match("/^[a-z][a-z0-9_]*$/D", $key) !== 1) {
        fwrite(STDERR, "Invalid optional module key: ".$value."\n");
        exit(1);
    }
    $definition = $available[$key] ?? null;
    if (! is_array($definition) || ! empty($definition["always_on"])) {
        fwrite(STDERR, "Module [{$key}] is unknown or always on; only optional built-in modules may be selected at client creation.\n");
        exit(1);
    }
    if (! in_array($key, $selected, true)) {
        $selected[] = $key;
    }
}
$lines = ["<?php", "", "return [", "    ".chr(39)."enabled".chr(39)." => ["];
foreach ($selected as $key) {
    $lines[] = "        ".var_export($key, true).",";
}
array_push($lines, "    ],", "];", "");
file_put_contents($argv[3], implode("\n", $lines), LOCK_EX);
' "$ROOT_DIR/config/modules.php" "$CLIENT_MODULE_OVERRIDES" "$TEMP_CLIENT_DIR/config/modules.php"
fi

cat > "$TEMP_CLIENT_DIR/.gitignore" <<'EOF_GITIGNORE'
.env
.env.*
!.env.example
EOF_GITIGNORE

cat > "$TEMP_CLIENT_DIR/config/client.php" <<EOF_CLIENT
<?php

return [
    'name' => $CLIENT_NAME_PHP,
    'key' => $CLIENT_KEY_PHP,

    'timezone' => $CLIENT_TIMEZONE_PHP,

    'preset' => $CLIENT_RUNTIME_PRESET_PHP,
];
EOF_CLIENT

cat > "$TEMP_CLIENT_DIR/resources/images/manifest.json" <<'EOF_MANIFEST'
{}
EOF_MANIFEST

ENV_TEMPLATE="$ROOT_DIR/docs/config-templates/client-environment.example"

if [[ ! -f "$ENV_TEMPLATE" ]]; then
  echo "Canonical client environment reference is missing: $ENV_TEMPLATE"
  exit 1
fi

cp "$ENV_TEMPLATE" "$TEMP_CLIENT_DIR/.env.example"

if [[ -n "$ONBOARDING_PACKAGE_PLAN" ]]; then
  PACKAGE_OPTIONS=()
  if [[ "$DRY_RUN" == true ]]; then
    PACKAGE_OPTIONS+=(--dry-run)
  fi
  python3 "$ROOT_DIR/scripts/operations/lib/onboarding_packages.py" \
    --owner "$GITHUB_OWNER" compose --selection "$ONBOARDING_PACKAGE_PLAN" \
    --scaffold "$TEMP_CLIENT_DIR" --client "$CLIENT_KEY" "${PACKAGE_OPTIONS[@]}"
fi

CLIENT_MODULES="$(
  php -r '
$config = require $argv[1];
$enabled = $config["enabled"] ?? null;

if (! is_array($enabled) || $enabled === []) {
    fwrite(STDERR, "Preset modules.php must contain a non-empty enabled array.\n");
    exit(1);
}

foreach ($enabled as $module) {
    if (! is_string($module) || trim($module) === "") {
        fwrite(STDERR, "Preset modules.php contains an invalid enabled module.\n");
        exit(1);
    }
}

echo implode(", ", $enabled);
' "$TEMP_CLIENT_DIR/config/modules.php"
)"

if [[ "$DRY_RUN" == true ]]; then
  cat <<EOF_DRY_RUN
Engage Core client creation preview (no client or GitHub repository created)
  Client key:       $CLIENT_KEY
  Client name:      $CLIENT_NAME
  Local repository: $CLIENT_DIR
  GitHub repository: $GITHUB_REPOSITORY (private)
  Preset family:    $CLIENT_PRESET
  Runtime preset:   $CLIENT_RUNTIME_PRESET
  Optional modules: $CLIENT_MODULES
  Bootstrap locally: $([[ "$SKIP_LOCAL_BOOTSTRAP" == true ]] && echo skipped || echo enabled)
EOF_DRY_RUN
  exit 0
fi

cat > "$TEMP_CLIENT_DIR/README.md" <<EOF_README
# $CLIENT_NAME

Engage Core client configuration, content, views, and deployment-reference environment documentation.

Repository: \`$GITHUB_REPOSITORY\`

## Client package

Client key: \`$CLIENT_KEY\`

Timezone: \`$CLIENT_TIMEZONE\`

Preset family: \`$CLIENT_PRESET\`

Runtime preset package: \`$CLIENT_RUNTIME_PRESET\`

Explicit modules: \`$CLIENT_MODULES\`

The client was generated from the canonical preset-family template at:

\`docs/config-templates/client-presets/$CLIENT_PRESET\`

$(if [[ -n "$CLIENT_STARTER_PACKAGE" ]]; then
  cat <<EOF_STARTER_PACKAGE
Starter package: \`$CLIENT_STARTER_PACKAGE\` ($CLIENT_STARTER_PACKAGE_NAME)

The starter package is creation-time composition only. Runtime module authority
remains \`config/modules.php\`, and the runtime preset package remains the
\`preset\` value in \`config/client.php\`. Add later capabilities through the
normal client-module workflow rather than changing the original starter-package
label.
EOF_STARTER_PACKAGE
fi)

Review client-specific business behavior before deployment, but do not replace the
selected client package with another client's configuration.

## Environment model

\`.env.example\` is an exhaustive selected-client reference. It is not a runtime
template and must not be copied wholesale to \`.env\`.

The committed client/module configuration determines the runtime requirement set.
Select this client in the root runtime environment first. If root \`.env\` already
contains another \`CLIENT_KEY\`, change that one runtime value deliberately before
continuing. When root \`.env\` does not exist yet, an explicit process value can
bootstrap the first sync:

\`\`\`bash
CLIENT_KEY=$CLIENT_KEY php artisan engage:environment:sync --write-missing
\`\`\`

That command adds only missing required variable names to the correct root/client
environment file. It never invents secret values or overwrites existing values. A
persisted \`CLIENT_KEY\` that disagrees with the selected client is reported as a
blocking mismatch instead of being silently changed.

Populate the reported blank values. If \`APP_KEY\` was added blank, generate it
first:

\`\`\`bash
php artisan key:generate
\`\`\`

Then run:

\`\`\`bash
php artisan optimize:clear
php artisan engage:deployment-plan
php artisan engage:install
php artisan modules:status
\`\`\`

\`engage:install\` already runs setup validation; a second standalone
\`setup:validate\` is only needed when diagnosing setup state separately.

## File permissions

The client scaffold uses:

\`\`\`text
directories: 2750
files:       0640
group:       $WEB_GROUP
\`\`\`

The setgid directory bit keeps newly created files in the PHP-FPM group. Runtime
\`.env\` files created by the environment synchronizer default to mode \`0640\`;
deployment must also ensure the deploy user and PHP-FPM identity can read them
without making secrets world-readable.

## Configuration ownership

\`config/**\`
: Stable client product behavior and version-controlled overrides authored in development.

Client \`.env\`
: Deployment-specific client values and secrets required by the committed build.
The generated \`.gitignore\` excludes runtime environment files while retaining
\`.env.example\`.

Root \`.env\`
: Application/process infrastructure and the active \`CLIENT_KEY\`.

Staging and production are deployment targets. Do not edit source/config there;
deploy committed development changes and reconcile only runtime environment/host
state.
EOF_README

php -l "$TEMP_CLIENT_DIR/config/client.php" >/dev/null

while IFS= read -r php_file; do
  php -l "$php_file" >/dev/null
done < <(
  find "$TEMP_CLIENT_DIR/config" \
    -type f \
    -name '*.php' \
    -print \
    | sort
)

php -r '
$json = file_get_contents($argv[1]);
json_decode($json, true, 512, JSON_THROW_ON_ERROR);
' "$TEMP_CLIENT_DIR/resources/images/manifest.json"

# mktemp creates the temporary client directory as 0700. Before publishing the
# client, make it traversable/readable by the PHP-FPM group while keeping it
# closed to all other users. The setgid bit preserves the web group on new files.
if ! chgrp -R "$WEB_GROUP" "$TEMP_CLIENT_DIR" 2>/dev/null; then
  if ! command -v sudo >/dev/null 2>&1; then
    echo "Unable to assign the client directory to group '$WEB_GROUP'."
    echo "Install sudo, run as root, or add the current user to that group."
    exit 1
  fi

  sudo chgrp -R "$WEB_GROUP" "$TEMP_CLIENT_DIR"
fi

find "$TEMP_CLIENT_DIR" -type d -exec chmod 2750 {} +
find "$TEMP_CLIENT_DIR" -type f -exec chmod 0640 {} +
# Apply the same client-config policy used by bootstrap and package install.
# The helper also repairs the config setgid bit when the developer does not
# belong to the web group, then verifies access as the actual PHP-FPM user.
# The Git checkout root is not normalized by this helper.
python3 "$ROOT_DIR/scripts/operations/lib/client_file_permissions.py" prepare-config "$TEMP_CLIENT_DIR"

# Initialize and commit while the complete selected preset is still in the
# temporary location. A failed GitHub repository create therefore does not
# publish a partial client under client/.
git -C "$TEMP_CLIENT_DIR" init -q
git -C "$TEMP_CLIENT_DIR" config user.name "$GIT_AUTHOR_NAME"
git -C "$TEMP_CLIENT_DIR" config user.email "$GIT_AUTHOR_EMAIL"
git -C "$TEMP_CLIENT_DIR" add .
git -C "$TEMP_CLIENT_DIR" commit -q -m "feat: initialize client"
git -C "$TEMP_CLIENT_DIR" branch -M main

echo
echo "Creating private GitHub repository: $GITHUB_REPOSITORY"
if ! gh repo create "$GITHUB_REPOSITORY" --private; then
  echo "GitHub repository creation failed. No client directory was published."
  exit 1
fi

git -C "$TEMP_CLIENT_DIR" remote add origin "$GITHUB_SSH_URL"

if ! git -C "$TEMP_CLIENT_DIR" push -u origin main; then
  echo
  echo "GitHub repository was created, but the initial push failed."
  echo "Preserving the complete client package locally so the push can be repaired without recreating it."

  mv "$TEMP_CLIENT_DIR" "$CLIENT_DIR"
  TEMP_CLIENT_DIR=""
  trap - EXIT

  echo "Client: $CLIENT_DIR"
  echo "Preset family: $CLIENT_PRESET"
  if [[ -n "$CLIENT_STARTER_PACKAGE" ]]; then
    echo "Starter package: $CLIENT_STARTER_PACKAGE ($CLIENT_STARTER_PACKAGE_NAME)"
  fi
  echo "Runtime preset package: $CLIENT_RUNTIME_PRESET"
  echo "Repository: $GITHUB_SSH_URL"
  echo "Retry after fixing Git authentication:"
  echo "  git -C client/$CLIENT_KEY push -u origin main"
  exit 1
fi

mv "$TEMP_CLIENT_DIR" "$CLIENT_DIR"
TEMP_CLIENT_DIR=""
trap - EXIT

if [[ "$SKIP_LOCAL_BOOTSTRAP" == true ]]; then
  echo "Client source and private GitHub repository created; local bootstrap was skipped."
  echo "  Client:     $CLIENT_DIR"
  echo "  Repository: $GITHUB_SSH_URL"
  echo "To select and initialize this client later:"
  echo "  ./scripts/bootstrap-client-local.sh $CLIENT_KEY"
  exit 0
fi

LOCAL_BOOTSTRAP="$ROOT_DIR/scripts/bootstrap-client-local.sh"

if [[ ! -x "$LOCAL_BOOTSTRAP" ]]; then
  echo
  echo "Client source and GitHub repository were created successfully, but the local bootstrap script is missing or not executable:"
  echo "  $LOCAL_BOOTSTRAP"
  echo "Repair the Core checkout, then run:"
  echo "  ./scripts/bootstrap-client-local.sh $CLIENT_KEY"
  exit 1
fi

echo
echo "Bootstrapping local runtime for $CLIENT_KEY..."
if ! "$LOCAL_BOOTSTRAP" "$CLIENT_KEY"; then
  echo
  echo "Client source and GitHub repository remain intact."
  echo "After fixing the reported local-runtime issue, retry:"
  echo "  ./scripts/bootstrap-client-local.sh $CLIENT_KEY"
  exit 1
fi

cat <<EOF_DONE
Created client: $CLIENT_DIR
Name: $CLIENT_NAME
Timezone: $CLIENT_TIMEZONE
Preset family: $CLIENT_PRESET
$(if [[ -n "$CLIENT_STARTER_PACKAGE" ]]; then echo "Starter package: $CLIENT_STARTER_PACKAGE ($CLIENT_STARTER_PACKAGE_NAME)"; fi)
Runtime preset package: $CLIENT_RUNTIME_PRESET
Modules: $CLIENT_MODULES
Repository: $GITHUB_SSH_URL
Branch: main
Visibility: private
Permissions: directories 2750; files 0640; group $WEB_GROUP
Local runtime: ready and selected

Next:
  # Review the client locally.
  # Then use the deployment launcher to create the first staging/production runtime.
EOF_DONE
# Local isolated Core Feature validation

For full Core Feature validation of a **clean committed development checkout**:

```bash
cd /var/www/engage-core
sudo -v
python3 scripts/test-feature-parallel.py
```

The default is four isolated workers. This is the schema-aware scheduling
strategy qualified on Raider at 3,043 Feature tests, 23,337 assertions and one
expected live Telnyx SMS skip. The test inventory is discovered on every run;
3,043 is historical evidence, not a fixed acceptance threshold. The optional
`--expected-tests N` argument pins an inventory for a deliberate comparison.
Use `--jobs N` (1–8) to choose a different worker count. More workers may be
slower: eight took 143.566s versus 112.099s for four in the qualification runs.
Those measurements used the optional `--previous-evidence PATH` timing hints.
Without a hint, classes are distributed by test count. With a hint, only
capped prior testcase durations and matching class counts influence allocation;
old results never substitute for current test execution. Omit a stale hint
when the inventory changes.

## Isolation and prerequisites

Run as the ordinary development user, not root. Requires installed PHP,
Composer dev dependencies, Python 3, Git, GNU tar/cp, and local MySQL on port
3306 with permitted socket administration through `sudo -n mysql`. Authenticate
with `sudo -v` before starting. No interactive elevation is performed by the
runner. On a host where this is unavailable, run the ordinary serial test
command (`php artisan test`) or explicitly select the serial publication gate.
Do not use this runner on production, staging, or shared application servers.

Each worker gets an independent Git export of the selected revision, copied
installed dependencies and compiled assets, private scratch space, synthetic
PHPUnit environment and unique database/user accounts granted access only to
that database. No actual client checkout, runtime environment file or provider
credentials are copied into the executed environment. Shared Redis and live SMS
are disabled; tests must provide their own transport fakes. The source must
remain unchanged during validation. The runner is not a sandbox for untrusted
PHP or test code, nor does it guarantee reproducible installed vendor/assets.

Whole classes remain together. Ordinary transactional classes reuse their
schema; explicit additional/isolated migration profiles and the known physical
schema-mutating uninstall/install/refresh classes run together at the end of a
separate lane (or last for one worker). This is a scheduling optimization,
not an exclusion list. Review scheduling when introducing a new physical
schema-changing test class or changing a migration-profile declaration.

Canonical discovery, each shard's rediscovery, worker exit statuses, JUnit
class/method coverage and the single expected live SMS skip must all agree.
Warnings, risky tests, empty suites, other skips, failures, incomplete reports
or cleanup failures block validation. Private worker logs and JUnit reports
remain under the printed temporary evidence directory. Remove them once no
longer needed. Worker accounts, schemas and workspaces are removed on normal
completion and handled interruption. A hard kill, host loss or expired sudo
authorization can leave resources behind; follow the exact cleanup statements
reported on cleanup failure, never delete a shared database. Do not start
another run until any interrupted run is accounted for.

## Scope

The standalone runner covers the configured Feature inventory, not Unit,
client-owned contracts, package compatibility or operations tests. The
Infrastructure publication gate runs those existing Core Unit, package matrix
and operations checks separately where required. The gate defaults to this
parallel Feature runner for full qualification and retains an explicit serial
option; a failed parallel run is never silently replaced by serial results.

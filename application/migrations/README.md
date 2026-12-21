# Database Migrations

Per-task PHP migrations applied to the live MongoDB. Each file in this
directory represents exactly one migration, identified by its JIRA reference
(or a synthetic code when no ticket is attached). Files are discovered and
executed by `DbmigrateModel`, which `DbinitAction` invokes after schema
creation; the same model is also runnable on its own via `--dbmigrate`.

## When migrations run

```
php public/index.php --env <env> --dbinit
   └── DbinitAction
         ├── DbinitModel::execute()
         │     ├── init config collection (capped) + seed base config
         │     ├── create missing collections + indexes
         │     ├── seed mongo/base/taxes.export   (if taxes was missing)
         │     ├── seed mongo/first_users.json    (if users was missing)
         │     └── ShardingModel::execute()       (no-op when not on mongos)
         └── DbmigrateModel::execute()
               ├── load latest config record
               ├── glob *.php in this directory (sorted), then in plugins/
               ├── for each: skip if task code is in past_migration_tasks
               ├── otherwise run it and record the task code
               └── insert mutated config as a new revision
```

You can also run only the data step directly:

```
php public/index.php --env <env> --dbmigrate
```

`CreatetenantAction` calls the same models when provisioning a new tenant
database, so migrations in this directory also apply to every newly
created tenant on its first init.

## Plugin migrations

Client plugins ship their own PHP migrations under
`<plugin root>/application/migrations/`.

In the docker setup, `enable_client_plugin.sh` symlinks them into
`application/migrations/plugins/`. A plain `--dbinit` / `--dbmigrate` runs
every core migration in this directory first, then the ones under
`plugins/` (same filename convention, sorted by filename). That
subdirectory is the only one that is scanned. Other subdirectories, such
as `samples/`, are ignored.

You can also run a plugin's migrations straight from its repo with `--path`:

```
php public/index.php --env <env> --dbmigrate --path=/path/to/plugin
```

- Only the plugin directory is applied - core migrations are not run in
  this mode (run plain `--dbmigrate` for those).
- The same filename convention and `Billrun_Migration_Base` contract apply.
- Task codes are recorded in the same `past_migration_tasks` list, so they
  must be unique across core and all plugins.
- If `<path>/application/migrations/` does not exist, the command prints an
  error and nothing is migrated.

## Filename convention

```
YYYYMMDD_NNN_<JIRA_REF>.php
```

- `YYYYMMDD` - the date the migration was authored. Lexicographic sort of
  filenames matches chronological order, so this dictates execution order.
- `NNN` - three-digit sequence number within the day. Use it to control
  ordering when two migrations share a date and one depends on the other.
- `<JIRA_REF>` - the JIRA ticket the migration belongs to. When no ticket
  exists, use a synthetic code that still ends in `-<digits>` (for example
  `BRDB-COUNTERS-1`); otherwise the runner will reject it.

Example: `20260514_006_BRCD-1443.php`.

## File contents

Every migration file `return`s a single anonymous class extending
`Billrun_Migration_Base`:

```php
<?php

return new class extends Billrun_Migration_Base {

    public function getTaskCode() {
        return 'BRCD-0000'; // JIRA reference (must end in -<digits>)
    }

    public function run() {
        // mutate $this->lastConfig and/or call collection ops via $this->db
    }

};
```

The loader does `$migration = require $file;` - the file's `return` value is
the migration instance. The loader then calls `setContext()` to inject
`$this->db`, `$this->lastConfig` (by reference), and `$this->controller`
before invoking `run()`.

## Helpers available on `$this`

| Member | Purpose |
|---|---|
| `$this->db` | `Billrun_Db` instance. Use `$this->db->ratesCollection()->...` etc. |
| `$this->lastConfig` | Current config revision as an array. Mutate freely - it is saved as a new revision after all migrations run. |
| `$this->log($msg)` | Print a status line to CLI output. |
| `$this->addFieldToConfig(&$conf, $entity, $fieldDef)` | Idempotent append-by-`field_name` into `$conf[$entity]['fields']`. |
| `$this->removeFieldFromConfig(&$conf, $entity, $names)` | Remove fields by `field_name` from `$conf[$entity]['fields']`. |
| `$this->skip($reason)` | Stop this migration without recording it; the next migration runs. See **Skip and abort**. |
| `$this->abort($reason)` | Stop this migration and the whole run with an error. See **Skip and abort**. |
| `$this->getEnv()` | Deployment environment, lower-cased (`dev`, `uat`, `preprod`, `prod`...). See **Environment**. |
| `$this->isEnv($envs)` | Whether `getEnv()` is one of `$envs` (string or array), ignoring case, `-`, `_` and spaces. |

## Skip and abort

Both throw out of `run()`, so nothing after the call runs. In both cases the
config changes the migration made to `$this->lastConfig` are discarded and
its task code is **not** recorded, so it runs again on the next invocation.
Writes already made to collections are not undone, so call them before
writing.

| | `skip($reason)` | `abort($reason)` |
|---|---|---|
| Meaning | Not now, nothing is wrong (not this environment, data not there yet) | Something is wrong, a person must look |
| Output | `<TASK>: skipped: <reason>` | `<TASK>: <reason>`, also written to the log as ALERT |
| Later migrations | Run | Do not run |
| Earlier migrations of this run | Saved | Saved |
| Command | Ends normally | Ends with an error (the `Billrun_Migration_Exception_Abort` is re-thrown), so a container start with `DB_INIT=1` fails |

```php
public function run() {
    if (!$this->isEnv('prod')) {
        $this->skip('runs only in prod, this is ' . $this->getEnv());
    }
    $type = $this->lastConfig['subscribers']['subscriber']['type'] ?? 'db';
    if ($type !== 'db') {
        $this->abort("subscribers are of type $type, expected db");
    }
    // ...
}
```

Any other exception thrown from `run()` still stops the run without saving
the config (earlier migrations of the same run are not recorded either).
Prefer `abort()` for expected failures.

## Environment

`getEnv()` returns the deployment environment, so a migration can act only
in some of them. `APPLICATION_ENV` cannot be used for this: it selects the
`conf/<env>.ini` file, and container deployments run every environment with
`--env container`. So the environment comes from the `BILLRUN_ENV`
environment variable, which the deployment sets, for example in the helm
values:

```yaml
extraEnv:
  - name: BILLRUN_ENV
    value: "prod"
```

or in docker compose (`environment: - BILLRUN_ENV=prod`). Without it,
`getEnv()` falls back to `APPLICATION_ENV` (e.g. `container`), so a
migration limited to `prod` is skipped where `BILLRUN_ENV` is not set.
Set it in the app, worker and cronjob containers alike, as any of them can
run `--dbmigrate`.

## Sharding

`DbinitModel::execute()` invokes `ShardingModel::execute()` at the end of
its run, which:

- calls `enableSharding` on the active database
- shards the default collections (`lines`, `archive`, `rates`, `billrun`,
  `balances`, `audit`, `queue`, plus `bills` on MongoDB >= 6 and
  `jobs_messages` on >= 8) with the keys ported from `mongo/sharding.js`
- self-gates on `$adminDb->isCluster()` - no-op on standalone or
  replica-set deployments, so nothing happens unless you're actually on a
  `mongos` router

The admin connection used for sharding commands comes from
`Billrun_Factory::admindb()` (driven by the `admindb` config block or
`BR_ADMDB_*` env vars).

Migrations can shard a new collection or re-shard an existing one by
calling `ShardingModel` directly from `run()`:

```php
public function run() {
    $dbName = $this->db->getName();
    (new ShardingModel())->shardOne($dbName, 'new_coll', ['shard_key' => 1], $this->controller);
    // or to re-shard with a new key (MongoDB >= 5):
    (new ShardingModel())->reshardOne($dbName, 'existing_coll', ['new_key' => 1], $this->controller);
}
```

Both `shardOne()` and `reshardOne()` also self-gate on `isCluster()`, so
they're safe to call from any migration regardless of deployment topology.

Sharding runs *before* the migration loop, so the post-init pass shards
only the default set. Migrations that introduce new sharded collections
are responsible for calling `shardOne()` themselves.

## Task code rules

- Must end with `-<digits>` (regex `.*-\d+$`); the runner rejects anything else.
- Must be unique across all migrations.
- Compared case-insensitively (codes are upper-cased before lookup).

## Idempotency

The loader wraps every `run()` in a `runOnce(taskCode, ...)` guard. On
success the task code is appended to `lastConfig.past_migration_tasks`,
which is persisted with the new config revision. Subsequent invocations
skip any migration whose code is already there, so `--dbmigrate` is safe to
re-run on every container boot.

If `run()` throws (including `skip()` and `abort()`), the task code is
**not** recorded - the migration will be retried on the next invocation.
Migrations that mutate documents piecewise should therefore be resumable,
or wrap their work in a way that either commits everything or nothing.

## Authoring a new migration

1. Decide a JIRA reference (or a synthetic `-<digits>` code).
2. Pick the next sequence number for today's date: `ls 20260514_*` shows
   what's used.
3. Create `YYYYMMDD_NNN_<JIRA_REF>.php` in this directory, following the
   skeleton in **File contents** above.
4. Run `php public/index.php --env <env> --dbmigrate` against a test DB
   and verify it does what you expect.
5. Run it a second time and verify it is a no-op - i.e. the task code is
   now recorded and the migration is skipped.

## Samples

The [`samples/`](samples/) subdirectory holds migrations ported from the
legacy `mongo/migration/script.js`, one per update pattern in that script
(add a config field, push to a config array, run an `updateMany`, drop and
recreate an index, etc.). The loader globs `*.php` non-recursively, so
nothing under `samples/` is executed - treat the directory as a cookbook of
working examples to copy from when authoring a new migration.

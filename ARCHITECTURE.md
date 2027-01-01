# K-iwi architecture

Quick map of how the framework is put together. For installation, settings,
themes, API keys and the generator from the user's side see `README.md`; for
a step-by-step guide and manual of 2.0 see [krsobjd/en_MANUAL.md](krsobjd/en_MANUAL.md)
(Italian: [krsobjd/it_MANUALE.md](krsobjd/it_MANUALE.md)).

## Directory layout

| Dir | Role | Web-reachable |
|---|---|---|
| `krsobjp/` | **Public folder = DocumentRoot.** Entry points, JS, CSS, themes, fonts | yes |
| `krsobjl/` | **Library**: engine, DB layer, system classes, misc libraries, generator templates | no (`.htaccess` deny) |
| `krsobjm/` | **Modules** (MVC code): `standard`, `admin`, `common`, `error`, `install` + application modules | no |
| `config/` | `config.ini` (defaults: DB, framework, setting, help; versioned, never written), `local.ini` (settings of the installation, written by the installer and Admin > Settings, gitignored, wins over config.ini), `installed.ini`, `admin.ini` | no |
| `tools/` | CLI only: `cli.php` (entry point), `api_key.php`, `upgrade.php`, `check_sql.php` (they refuse non-CLI SAPI) | no |
| `logs/`, `sessions/`, `backup/` | Runtime output (gitignored except `.gitkeep`/`.htaccess`) | no |
| `krsobjd/` | Docs: `en_MANUAL.md` / `it_MANUALE.md` (installation guide and manual); `krsobjd/privati/` is private and gitignored | no |

Naming: `krsobj` + `p`ublic / `l`ibrary / `m`odules / `d`ocs.

The `.htaccess` deny of the non-public folders is only a safety net (Apache with `AllowOverride AuthConfig`/`All`;
nginx, IIS and `php -S` ignore it). With the DocumentRoot on the project root everything works at `.../krsobjp/`
(the URLs come from `config/installed.ini`), but `config/local.ini` (database password) is then reachable wherever the `.htaccess` isn't
read.

## Entry points

All of them are plain front controllers that build a `Registry` by hand (no DI container).

- `krsobjp/index.php`: the **site** ("standard" area). Default route `standard/home`.
  Pre-action `standard/home/login`. Main language file `standard/<lang>.php`.
- `krsobjp/admin.php`: the **admin**. Default route `admin/common/home`. (`krsobjp/admin/index.php` is only
  a 302 to `admin.php`, for old links.)
  Pre-action `admin/common/home/login`. Uses `framework.theme_admin`.
  Can be restricted to its own host (`setting.admin_host`).
- `tools/cli.php`: the **command line**. `php tools/cli.php <route> --user=<name> [k=v ...]`. Same bootstrap as the
  site, but with `SessionMemory` (no PHP session), `User::loginForCli()` (existing, enabled user, no password)
  and the site's pre-action, so permissions apply as on the web. Defines `KIWI_CLI` (its own path).
  Output buffered; exit 1 if the final HTTP status is >= 400.
- `krsobjp/install/index.php`: the **installer** (`install/step_1`), a web form: requirements, database (connection tried, created if asked, refused if it has `krs_` tables), site, administrator. Writes `config/local.ini` then `config/installed.ini` last; a failure drops the `krs_` tables it made. Token in a cookie (double submit). Returns 403 once installed.

Each entry point defines `KIWI_AREA` (`site`, `admin`, `cli`, `install`) and requires the static
`krsobjl/system/globals.php`, which defines everything:
- paths from its own location: `DIR_BASE`, `DIR_LIBRARY`, `DIR_MODULE`, `DIR_PUBLIC`, `DIR_LOGS`, `DIR_CONFIG`, ...;
  per area `DIR_TEMPLATE`, `DIR_THEMES` (admin: `krsobjp/themes/admin/`), `INDEX` (`index.php` / `admin.php`);
- URLs `HTTP(S)_SERVER`, `HTTP(S)_PUBLIC` (same: `krsobjp/` is the DocumentRoot), `HTTP(S)_THEMES` from
  `config/installed.ini` (`installation.url_http/url_https`, written by the installer, gitignored).
  Fallback until `tools/upgrade.php` writes it: the old `krsobjp/globals.php`, read as text.
  **The Host header is never used for URLs** (only by the installer, once, validated).
- `VERSION` (shown in the admin's footer): the only place to change at each release;
- `KIWI_INSTALLED`: false → the entry points redirect to `install/index.php`.

### Bootstrap order (site; admin is the same minus API key and direct programs)

1. `krsobjl/common/application_management.php`: global helper functions (`esc()`,
   `csrf_token()`/`csrf_valid()`, `makePath()` theme URLs with `?v=mtime`, `publicPath()`,
   `audit_log()`, trusted-proxy handling, `is_admin_host()`, fatal error handlers).
2. `krsobjl/common/bootstrap.php`: `load_library()` requires **every** library listed in
   `krsobjl/common/all_libraries.php`. There is no autoloader.
3. Registry services, in this order: `load`, `config` (loads `config/config.ini`, then `config/local.ini` over it; a file missing, unreadable or malformed stops with exit 1 on CLI, HTTP 500 on the web), `db` (KPDO,
   from `[database]`), `url`, `log`, `request`, `response` (+ security headers: CSP, XFO, HSTS),
   `session` (`SessionDB` if `setting.use_session_db`, otherwise `SessionCookie`), `auth`, `document`, `user`.
   `schema` (`SchemaRepository`) right after `db` (site, admin, CLI): lazy, no query until used.
4. API key: the `X-API-KEY` header or the `api_key` POST field calls `$user->loginByApiKey()` for this
   request only. A GET `api_key` is deliberately treated as invalid.
5. Language: `krs_users.LANGUAGE` if set, otherwise `setting.language`. The default language is always loaded
   first as a fallback.
6. `Front` + pre-action, then routing from `?route=`, then `dispatch($action, error/not_found)`, then `$response->output()`.
   Session timeout: the request goes to `error/timeout` (or `error/timeout/kajax` for XHR).
   Requests with `?route=...&pattern=direct` are **direct programs**: a PHP file under `DIR_MODULE`
   included as-is, but only if it is registered in `krs_progs` and the user has permission on it.

## Engine (`krsobjl/engine/`)

Derived in spirit from a classic PHP MVC registry pattern, rewritten from scratch:

- `Registry`: a key/value bag. `Controller`, `Model`, `Loader` and `Install` expose it through
  `__get`, so code writes `$this->db`, `$this->user`, `$this->model_x_y`, and so on.
- `PathResolver::resolve($route, 'controller'|'model')` is the **only** route→file mapping.
  Route `area/seg1/seg2/.../method`: it walks `DIR_MODULE/<area>/<kind>/` while the segments are
  directories and stops at the first `<seg>.php`. The remaining segment becomes the method (default `index`).
  Class name = `Controller`|`Model` + the ucfirst of each consumed segment with non-alphanumerics stripped.
  - `admin/user/user/update` → `krsobjm/admin/controller/user/user.php`, `ControllerAdminUserUser::update()`
  - `standard/home/login` → `krsobjm/standard/controller/home.php`, `ControllerStandardHome::login()`
  - Model `standard/menu` → `krsobjm/standard/model/menu.php`, `ModelStandardMenu`, registered as `model_standard_menu`
  - `..`, empty and `.` segments are dropped. `PathResolver::area()` gives the first segment.
- `Action`: a resolved route (file, class, method, args).
- `Front::dispatch()`: runs the pre-actions; the first one that returns an `Action` replaces the request.
  It then loops while controllers `return $this->forward(...)`. A missing file or method goes once to the
  not-found action.
- `Controller`: `forward()`, `redirect()` (exits), `render()`. `render()` runs each `$this->children`
  route (header, footer…) into `$data[basename(route)]`, extracts `$this->data` and includes
  `DIR_MODULE . $this->template` (a `.tpl` that is plain PHP). The output is usually passed to
  `$this->response->setOutput()`.
- `ApiController extends Controller`: `authorize('POST')` (method + `isApiAuthenticated()`),
  `respond()`/`fail()` with standard JSON `{result, stato, id, msg}`.
- `Model`: just registry access.
- `Loader` (`$this->load`): `model()`, `library()`, `language()`, `config()`,
  `database($name, ...)` (registers `database_<name>`), `ext()`.

## Modules (`krsobjm/<module>/`)

The standard layout, which the generator also produces:

```
<module>/
  controller/<name>.php        ControllerModuleName
  model/<name>.php             ModelModuleName
  view/<name>.tpl              (or view/themes/<theme>/<name>.tpl)
  language/<english|italian|bulgarian>/<name>.php   fills $_['key'] = '...'
  installation/install.php     class <Module>Install extends Install
  installation/menu_<table>.php  generator menu items: [item title, prog title, prog, parent, pattern]
```

- Framework areas: `standard` (site shell: home, header, footer, menu, login/logout),
  `admin` (admin controllers under `common/ design/ extension/ localisation/ setting/ tool/ user/`),
  `common` (scheduler, language model), `error` (not_found, timeout), `install`.
- **Install/uninstall** from Admin > Extensions > Modules (`admin/extension/module`), which scans
  `DIR_MODULE/*/installation/install.php`. The `Install` base class (`krsobjl/system/install.php`) provides
  `createModule`, `createDB`, `createTable`, `createProg`, `createMenu`, `insertGroups`,
  `insertprogsgroups`, `insertUser`, `startInstall()`/`startUninstall()` and `definitions()`
  (a dry run used by `tools/upgrade.php --sync-programs`). Module names are unique.
- A module that has an installer but is not installed (not in `krs_modules`) is unreachable even
  if its files exist (`ModelStandardMenu::is_route_module_available`).
- Themes: a controller picks `.../view/themes/<framework.theme>/x.tpl` if it exists, otherwise `default`.
  Static theme assets are in `krsobjp/themes/<theme>/` (admin: `krsobjp/themes/admin/<theme>/`), with
  URLs built by `makePath()`. Site themes: `kiwi` (current), `dashboard`, `dashboard_2.0`, `default`.
- Front-end: the site is a single-page shell. Menu links call `actionKAJAX(url, ...)`
  (`krsobjp/js/ajax/kajax.js`), which loads controller output into the body via XHR and
  sends the CSRF token. jQuery, Bootstrap and plugins are in `krsobjp/js`.

## Database layer (`krsobjl/database/`)

- `KPDO`: its own PDO-like abstraction with drivers in `kpdo/imp/` (`MysqlDriver` on mysqli, `ODBCDriver`).
  It is **not** PHP's PDO. Errors throw `KPDOException`.
- **Table placeholders**: SQL uses `t:<name>` and every table must be bound:
  ```php
  $stmt = $db->prepare("SELECT * FROM t:krs_users WHERE ID = :id");
  $stmt->bindTable("krs_users", "krs_users" /*, alias */);
  $stmt->bindParam(":id", $id, KPDO::TYPE_INTEGER);
  $stmt->execute();  $row = $stmt->fetch(KPDO::FETCH_ASSOC);
  ```
  Parameters are escaped and inlined by the driver (text types go through `real_escape_string`, numerics are validated).
  A missing `t:` binding throws.
- **Multi-database**: every table is registered in `krs_tables` → `krs_databases` (driver, host, credentials).
  `UtilityDB::getDBfromTable('krs_x' [, module])` returns the KPDO connection that owns that table.
  Framework code always gets its connection this way, never assuming the main `$db`.
  `UtilityDB::getDBfromModule()` and `UtilityDB::ensureTable()` (create-if-missing) also exist.
- **Connection passwords (2.0)**: every connection opened from a `krs_databases` row (SchemaRepository::connection,
  UtilityDB::get_connection_DB, Install::createTable, upgrade.php's check) takes its password from
  `UtilityDB::connectionPassword($row)`: optional resolver (`setPasswordResolver(callable)`, null = next rule), then
  `env:NAME` (getenv, then `$_SERVER`), `file:/abs/path` (first line; relative or `..` refused), else the value
  itself. Unresolvable reference → KPDOException naming the variable/file. `PASSWORD` is varchar(255) (was 45).
- `createTable()` columns: `array(name, array(type, len[, scale]), attributes[, default])`; the default (2.0) goes
  through `KPDO::defaultClause()` (shared by both drivers: NULL only if nullable, numbers validated, text quoted by
  the driver, `CURRENT_TIMESTAMP` for TIMESTAMP/DATETIME, ignored on auto-increment; bad default → KPDOException).
  `ensureTable()`/`registerTable()` take it as a 5th element; krs_fields doesn't store defaults.
- `Response` compression: skipped if a `Content-Encoding` is already set (own headers or `headers_list()`), adds
  `Vary: Accept-Encoding`, gzip preferred over x-gzip, `q=0` honoured, level clamped 1-9.
- `database.sql_mode` in config is applied to every MySQL connection (`KPDO::setSqlMode`).
- **Schema** (`krsobjl/database/schema/`): `$this->schema->table($name [, $module])` → `TableSchema`
  (module, `getConnection()`, `getFields()`, `getField()` case-insensitive, `getPrimaryKey()`,
  `getSinglePrimaryKey()`, `getAutoIncrementField()`, `exists()`) of `FieldSchema` (KPDO `getType()`, `getDbType()`,
  length/scale/unsigned, nullable, PK/unique/index/auto-increment, `getDefault()` null = none, `isRequired()`,
  `getMetadata()` = krs_fields row). Structure from the table's own connection (`describeTable`, MySQL `DESCRIBE`);
  krs_fields metadata attached by column name; if the DB can't describe it (ODBC, missing table) fields come from
  krs_fields (`ATTRIBUTE` bitmask). Tables, described tables and connections cached per request; the connection
  equal to the settings' reuses `$db`. Only plain identifiers are described. Phase 1 of the K-iwi 2 schema/ORM work.
- **Schema metadata (2.0, phase 2)**: nullable columns `krs_fields.REF_TABLE/REF_FIELD/VALIDATION`,
  `krs_tables.IS_READ_ONLY`, `krs_databases.IS_READ_ONLY` (installer + `tools/upgrade.php`; code reads them via
  `SELECT *`, so non-upgraded installs work without them). `FieldSchema::getReference()/getRules()/validate($v)`
  (first error `array(rule, param)` or null), `TableSchema::validate($row, $insert)`/`getReferences()`/`isReadOnly()`,
  `SchemaRepository::setFieldMetadata()` (checks everything, creates a TYPE_ID 0 krs_fields row for imported tables;
  writes via `UtilityDB::setFieldMetadata`) and `referencesTo()`. Framework FKs: `UtilityDB::frameworkReferences()`,
  applied by `applyFrameworkReferences()` only where REF_TABLE is empty. String length via `iconv_strlen` (no mbstring).
- **Aliases, IS_ACTIVE, type rules (2.0)**: `krs_tables/krs_databases.ALIAS` (nullable) and `IS_ACTIVE` (NOT NULL
  DEFAULT 1; missing column or NULL = active), `krs_types.BASE_VALIDATION`. `findRow()`: name exact, name ci, alias
  exact, alias ci. `TableSchema::getAlias()/isActive()` (table and its db active; `krs_*` tables and the settings'
  db always active). `connection()` returns null for an inactive db; `Orm::table()` throws on an inactive table.
  `databaseId($name)` (alias, then NAME). Setters `setTableOptions()`/`setDatabaseOptions()` (alias/active/read_only,
  alias unique among names and aliases, plain identifier) and `setTypeValidation($type, $rules[, $param])`; they
  throw RuntimeException pointing to upgrade.php if the columns are missing. Type rules of a column: its krs_fields
  TYPE_ID row, else krs_types row with same NAME and PARAM = length, else same NAME and empty PARAM;
  `FieldSchema::getTypeRules()`, `getRules()` = type rules merged with the column's (column wins).
- **ORM (2.0, phase 3)** (`krsobjl/database/orm/`): registry `orm` (after `schema`). `$this->orm->table($n [, $module])`
  → `OrmTable`: `find($key)`, `exists`, `findOne/findBy($where, $order, $limit, $offset)`, `findAll`, `count`,
  `insert` (returns key: auto-inc id / given PK / array for composite / null), `update($key,$row)` and `delete($key)`
  (rowCount), `parent($row,$col)` via REF_TABLE. Rows = assoc arrays. `$where`: `'COL [op]' => value` (ops whitelist;
  null → IS [NOT] NULL; array → IN; empty IN → 1=0); identifiers validated against the schema and quoted by the
  connection's `OrmDialect` (MySQL backticks, DB2 double quotes; `KPDO::quoteIdentifier()` remains in the drivers);
  values bound (numeric columns as numbers, everything else as escaped strings, null inlined as NULL); non-numeric
  value `=` numeric column → no match. Writes validated (`OrmValidationException::getErrors()`, `getMessages($language)`,
  `getRow()` for `insertMany`) and refused on read-only tables (`OrmException`). No permission checks.
  `OrmTable` now runs on `OrmQuery` (reads, update/delete by key) and writes inserts itself (`write()`, dialect quoting,
  `OrmDialect::lastInsertId()`); `query($alias)`, `insertMany($rows)` (validate all, then `Orm::transaction`).
- **Query builder (2.0)** (`orm/OrmQuery.php`, `OrmConditions.php`, `OrmParser.php`, `OrmCompiler.php`, `OrmDialect.php`):
  `$this->orm->query('t [alias]' [, $module])` (module tables first, then all; `Orm::schemaOf()`). Chain: `select(...)`
  (adds; `expr AS NAME`, `*`, `a.*`), `distinct`, `join/leftJoin($t, $l, $r | array l=>r | none = the one REF_TABLE
  reference either way)`, `where($cond, $value)`/`where(array)`, `whereColumn`, `whereAny/whereAll/whereNot(fn)`,
  `whereExists/whereNotExists($subquery)`, `groupBy`, `having`, `orderBy`, `limit`, `offset`, `forPage`, `allRows`.
  Terminals: `get`, `first`, `value`, `pluck`, `count` (wraps when distinct/group), `exists`, `sum/avg/min/max`, `toSql`,
  `update(array)` (validated), `increment/decrement`, `delete` (one table, no join/order/limit; refuse without
  conditions unless `allRows()`). Compiled lazily at each terminal (query reusable, clone for count/value...).
  `OrmParser`: tokenizer + recursive descent → node arrays (`col`, `star`, `num` inlined, `str` bound, `fn`, `op`, `neg`);
  only `[A-Za-z_$#@]` identifiers, no quotes/comments/keywords. `OrmCompiler`: per query level (child for subqueries,
  shared params `:pN` + dialect + db id), resolves `alias.COL` / unique `COL` (then outer scopes), select aliases in
  order/group/having, whitelisted functions (`$functions`), aggregates only in select/having/order, select items must be
  grouped (checked via column refs), output names unique (bare `*` dedups: first table wins), every table on the same
  server (`TableSchema::getServer()`: type|ip|port|user|dialect; `OrmException` naming both); `tableSql()` qualifies a
  table with its database (`getSchemaName()`) when it isn't the main table's (query runs on the main table's connection). Conditions: = <> < <= > >= LIKE/NOT LIKE (+ dialect ESCAPE '\'), IN/NOT
  IN, BETWEEN, CONTAINS/STARTS WITH/ENDS WITH (value escaped), null → IS [NOT] NULL, subquery value (one column, no
  order/limit). Update/delete qualify columns with the table name (no alias in UPDATE/DELETE).
  `OrmDialect::get('mysql'|'db2i')`: `quote`, `call` (function translation), `arithmetic`, `likeEscape`, `select($parts,
  $limit, $offset)` → sql + hidden output columns, `lastInsertId`, `fetched` (db2i rtrims CHAR). MySQL: `LIMIT o, n`,
  `CHAR_LENGTH`, `CURRENT_DATE`. DB2 for i (7.1+): `FETCH FIRST n ROWS ONLY`; with offset `SELECT * FROM (SELECT K.*,
  ROW_NUMBER() OVER (ORDER BY K.<output cols>) AS KIWI_RN FROM (<query>) AS K) AS P WHERE KIWI_RN > o AND <= o+n` (order
  on unselected expressions → hidden `KIWI_O<n>` columns, stripped from rows); `||`, `CURRENT DATE`, `ROUND(x, 0)`,
  `CHARACTER_LENGTH(RTRIM(char))`, AVG/integer division cast to DECIMAL(31, 4), `IDENTITY_VAL_LOCAL()`. Dialect of a
  connection: `SchemaRepository::dialect($id)` = `krs_databases.DIALECT` (installer + upgrade.php; `setDatabaseOptions`
  `'dialect'`; Import Tables form) or `mysql` for TYPE mysql, else null → `Orm::dialect()` throws.
  `Orm::transaction($table, fn($orm))`: begin/commit/rollback+rethrow on the table's connection; nested = just runs.
  ODBC transactions are still no-ops in `ODBCDriver` (left as is: IBM i commitment control needs journaling).
  `ODBCStatement::limit($n, $m)` now skips/stops in PHP (raw KPDO users); `ODBCDriver::query()` fixed (`$this->result`).

### Core tables (`krs_*`, created by `krsobjm/install/controller/step_1.php`)

- Metadata: `krs_databases`, `krs_tables`, `krs_fields`, `krs_types`, `krs_modules` (tree via `PARENT_ID`).
- Users/ACL: `krs_users`, `krs_usergroups`, `krs_user_usergroup_map`, `krs_users_modules_map`,
  `krs_usergroups_modules_map`, `krs_progs`, `krs_progs_modules_map`, `krs_progs_usergroups_map`,
  `krs_users_auth` (PIN/RFID hashes), `krs_api_keys` (SHA-256 only), `krs_login_attempts`,
  `krs_users_ip_rules` (2.0, IP access per user; registered by the installer via `UtilityDB::registerTable`).
- Menu: `krs_menu_type`, `krs_menuitems`, `krs_progs_menuitems_map`, `krs_menutype_modules_map`.
- Other: `krs_session`, `krs_languages`, `krs_scheduler`.

## Security model

- **Query language, point 2 (2.0)**: `OrmParser` adds `NULL`, `?` (values of an `OrmExpr`, node `val`), `CASE` (searched
  and simple, node `case`), `IF(c, a, b)` (→ case), `CAST(x AS INTEGER|BIGINT|DECIMAL(p,s)|VARCHAR(n)|CHAR(n)|DATE|TIME|
  TIMESTAMP)` (node `cast`, `OrmDialect::cast()`; MySQL SIGNED/CHAR/DATETIME), and conditions (`OrmParser::boolean()`:
  cmp, isnull, like, in, between, and/or/not; `(` tried as an expression first, then as a group). Keywords (AND OR NOT IS
  IN LIKE BETWEEN CASE WHEN THEN ELSE END AS DISTINCT) are never columns. `OrmCompiler::boolean()` compiles them (LIKE
  with dialect ESCAPE; number vs non-numeric text literal refused). `OrmConditions::where($text|OrmExpr)` one-arg = whole
  condition (`t` = 'bool'); value may be an `OrmExpr` (= <> < <= > >= only). `join($t, Closure)` = ON from an
  `OrmConditions`. `Orm::expr($text, ...$values)` → `OrmExpr` (scalars/null; count of `?` checked), accepted wherever a
  text is (select/order/group/where/having/value/pluck) and as `update()` value (not validated). New functions:
  IFNULL (→ COALESCE), NULLIF, GREATEST/LEAST (db2i scalar MAX/MIN), FLOOR, CEIL (db2i CEILING), MOD, HOUR, MINUTE,
  SECOND, DATE, ADD_DAYS/ADD_MONTHS/ADD_SECONDS (MySQL DATE_ADD INTERVAL; db2i `(d + (n) DAYS)`), DAYS_BETWEEN (DATEDIFF;
  DAYS() difference), SECONDS_BETWEEN (TIMESTAMPDIFF(SECOND); DAYS*86400 + MIDNIGHT_SECONDS difference).
- **Queries on queries, point 3 (2.0)**: `OrmQuery` table may be an `OrmQuery` (`Orm::fromSub($q, $alias)`,
  `joinSub`/`leftJoinSub($q, $alias, cols|Closure)`): compiled by `derivedTable()` with `OrmCompiler::sibling()` (shares
  values and server, not names: no LATERAL), its columns a `TableSchema::derived()` (id 0, read-only, fields from the
  select items' types); order only with limit. `selectSub($q, $alias)` = node `sub` (correlated, via `child()`;
  `compileSubquery()` now returns sql + type). `union()`/`unionAll()` compiled into `parts['union']` (appended by
  `OrmDialect::body()`); order by item names only; count() wraps; value(expr)/pluck(expr)/aggregates refused.
  `lockForUpdate()` → `OrmDialect::lockClause()` (MySQL FOR UPDATE, db2i WITH RS USE AND KEEP EXCLUSIVE LOCKS),
  refused with distinct/groups/aggregates/union/derived. `insertInto($table, $cols)` = INSERT ... SELECT on the target's
  connection (root compiler on the target, query compiled as sibling). `OrmTable::upsert($row, $update)` →
  `OrmDialect::upsert()`: MySQL ON DUPLICATE KEY UPDATE (values bound again), db2i MERGE with CAST-typed VALUES.
- **SQL policy, point 4 (2.0)**: `SqlGuard` (`krsobjl/database/kpdo/SqlGuard.php`), called by `KPDO::prepare/exec/
  query/createTable/createSchema/deleteTable` with the caller's file (`debug_backtrace`, frame above KPDO): a file
  under `krsobjm/<module>/` follows `sql.policy.<module>` / `sql.policy` of the settings (legacy | warn, the default: logged once
  per place and request | strict: `SqlGuardException extends KPDOException`); framework files and the `install` module always
  pass; `admin`, `common`, `standard`, `error` are always strict. Configured in index.php/admin.php/tools/cli.php
  (`SqlGuard::fromConfig()`, `Config::keys()`). Named queries: `Orm::named('module/name', $params)` →
  `OrmNamedQuery` loads `krsobjm/<module>/sql/<name>.php` (table, params name => KPDO type or TYPE[], one text per
  dialect; `{{table}}` → `OrmCompiler::tableSql()`, `:name` → bound; no comments; checked when loaded and by
  `OrmNamedQuery::problems()`). `tools/check_sql.php`: token scan of the modules (statements, mysqli/PDO/odbc_*,
  UtilityDB::getDBfromTable/getDBfromModule/get_connection_DB) plus named-query check; exit 1 on strict findings.
  The admin, common and standard models are on the ORM (users, groups, languages, programs: GROUP_CONCAT done in PHP,
  menu, scheduler); `DatabaseBackup` (was the admin backup model) and `KPDO::testConnection()` are framework.
- **Tables per tenant (2.0)**: `{tenant}` (`SchemaRepository::TENANT`) in `krs_tables.NAME` (`app_{tenant}_items`) or in
  `krs_databases.NAME` (`shop_{tenant}`, one db/library per tenant). `SchemaRepository::table($n, $module, $tenant)`:
  TableSchema per (ID, tenant), `getName()` = physical name, `getRegisteredName()` = with {tenant}, `isPerTenant()`,
  `getTenant()` (null = template: no connection, columns from krs_fields only), `getSchemaName()`, `getServer()`.
  `connection($id, $tenant)` opens the tenant db (cached per id|tenant); `isTenant()` = `[A-Za-z0-9_]{1,32}`.
  `Orm::forTenant($t)` → cloned Orm; `schemaOf()` refuses a per-tenant table without tenant. `OrmQuery::tableSpec()`
  accepts `{tenant}` names only with an alias; `OrmTable::query()` uses the registered name (alias or `t`).
  Import Tables accepts `{tenant}` once in table/db names; the generator refuses per-tenant tables (`error_table_tenant`).
- **Authentication** (`krsobjl/authentication/auth.php`, `krsobjl/system/user.php`): bcrypt passwords
  (old salted sha1 hashes are upgraded on login), login lockout via `krs_login_attempts`, PIN/RFID login,
  API keys. `User` holds details + groups.
- **IP access per user (2.0)**: `Auth::auth_ip_allowed($userId, $context)` on `REMOTE_ADDR` (already the client's
  behind `setting.trusted_proxies`), checked in `User::login()` (refused like wrong credentials), in
  `User::__construct()` for the session user (dropped) and in `loginByApiKey()`; not on the CLI or for PIN/RFID
  lookups. Rules `krs_users_ip_rules` (`TYPE` all/single/cidr, `VALUE`, `ENABLED`; same table as K-iwi 2):
  no enabled rules or an `all` rule = any address (K-iwi 2 denied users without rules). Matching
  `Auth::ip_rules_allow()` (reuses `is_ip_network`/`ip_in_networks`, IPv4-mapped IPv6 as IPv4). Unregistered
  table = no rules (non-upgraded installs); unreadable = deny + log. Admin: user form tab "IP access"
  (`getIpAccess`/`setIpAccess`; 'all' is saved as an `all` row; self-lockout refused). Refusals in `logs/error.txt`.
- **Permissions = programs**: a `krs_progs` row (`PROG` + module via `krs_progs_modules_map`, `PATTERN`
  `mvc` or `''`/`direct`) is granted to groups with READ/WRITE/EXECUTION(=delete) flags
  (`Auth::PERM_READ=4, PERM_WRITE=2, PERM_DELETE=1`; `hasPermission($progId, $mode)` = at least those bits).
- **Site pre-action** (`ControllerStandardHome::login`), deny by default:
  1. `admin`/`install` routes → not_found.
  2. POST without an API key needs a valid CSRF token (otherwise `expired`).
  3. Whitelisted public routes (compared on the resolved file + method, not on strings).
  4. Logged in → `ModelStandardMenu::can_run($user, $route)`: the module must be installed; **all progs
     registered on the same controller file** count; the required level comes from the method:
     `const ACCESS = ['method' => 'read'|'write'|'delete'|'login']` on the controller, otherwise
     `index|autocomplete*|get*|search*|list*|view*` = read, `delete*` = delete, anything else = write.
     A controller with no prog runs only if the method is `login` or the area is `standard|common|error`.
  5. Not logged in → redirect to login (JSON 401 / KAJAX timeout as appropriate).
- **Admin pre-action** (`ControllerAdminCommonHome::login`): only `admin`/`error` routes; the user must be in
  a group of the module `admin` (`canAccessModule('admin')`, checked on every request); a session `token`
  is required in the URL; a forced password change is applied; `logs/audit.txt` gets every POST and
  install/uninstall/delete/download.
- **Output**: `Request` HTML-escapes all superglobals on input; templates must still use `esc()` for DB values,
  and `json_encode()` inside JS.
- Admin and site share the same session; `setting.admin_host` separates their origins.

## Other subsystems

- **Scheduler**: cron runs `php tools/cli.php common/scheduler --user=<system user>` (jobs start as separate CLI runs
  via `exec`/`popen`), or calls `index.php?route=common/scheduler` with `X-API-KEY`. One run at a time
  (`flock` on `logs/scheduler.lock`). Over HTTP, jobs in `krs_scheduler` are
  routes, fired asynchronously over a socket with the same key.
- **Code generator**: Admin > Tools > Generator (`admin/tool/generator`) reads a registered table and writes a
  full module from the `krsobjl/generator/*.dat` templates (CRUD list/form, pagination, autocomplete,
  installer, menu, languages). 2.0: columns from `$this->schema` (`getDescribeTable()` keeps describeTable's
  JSON shape + `primary`/`auto`); `normalize()` checks the posted form against the schema (real columns with
  plain names only, as they go into the generated code; key = primary key when insert/delete; relationships
  to registered tables, one per table). Generated model = `$this->orm` (`findBy` with `'COL LIKE'` filters
  ordered by the key, `count`, `find`/`insert`/`update`/`delete` by primary key, `model_key.dat`); controller
  catches `OrmValidationException` → `getMessages($this->language)` under each field (`error_rule_*` in the
  site's main language files); autocomplete reads the related table via the ORM (id + label only).
- **Misc libraries** (`krsobjl/misc/`, plain PHP, no Composer): `KReader` (csv/xls/xlsx/xml/SpreadsheetML),
  `KWriter`, `KPdf`, `KZip`, `KImport`, `KDownload`, `KParser`, `kout`, `utf8_*`, `Pagination`.
- **Mail**: `krsobjl/system/mail.php`. **Log**: `Log` writes to `DIR_LOGS` (`setting.file_log`).
- **Admin tools**: settings editor (merged view, writes `config/local.ini`, backs it up to `config/backup/`), backup/restore to `backup/`,
  error log viewer, import tables, languages, themes, users/groups.
- **CLI**: `php tools/cli.php <route> --user=<name>`, `php tools/api_key.php create|list|revoke`, `php tools/upgrade.php --database=X [--apply]`
  (pre-1.0 → 1.0 schema, `--sync-programs=<modules>`).

## Conventions

- PHP 8, no Composer, no namespaces, no autoload: new library files must be required from the matching
  `krsobjl/<lib>/<lib>.php` aggregator.
- Code comments and commit messages are in English. Languages shipped: english, italian, bulgarian.
- Keep the generated-module conventions (route = `module/table[/method]`, prog per controller) so the
  permission checks keep working without extra code.

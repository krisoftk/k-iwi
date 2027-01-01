# K-iwi

K-iwi is a PHP MVC framework for building business applications, developed by
[Krisoft s.r.l.](https://www.krisoft.it) and released under the GNU GPL 3.0.

Copyright (C) 2014 Krisoft s.r.l.

New to K-iwi 2.0? Start from the step-by-step installation guide and
manual: [krsobjd/en_MANUAL.md](krsobjd/en_MANUAL.md) (in Italian:
[krsobjd/it_MANUALE.md](krsobjd/it_MANUALE.md)). This README is the full
reference.

## Project status

K-iwi 1.x is a stable, mature release that already powers several
production applications built by Krisoft over the years. We're publishing it
as open source to share the framework with the community that has supported
our projects so far.

This repository holds every version of K-iwi:

- `main`: K-iwi 2.0, built on 1.x (schema, ORM, tables per tenant, SQL
  policy; see the [Release log](#release-log)), the direction of the
  framework; its versions are tagged `v2.0.0-…`;
- `1.x`: the stable 1.x releases, one tag each (`v1.0.0` ... `v1.1.1`).

1.x isn't going away in the meantime: it's a solid foundation with
real-world mileage, and it will keep being useful for anyone building on it
today.

## License

K-iwi is free software distributed under the GNU GPL 3.0: see
[license.txt](license.txt). The third-party components bundled with it and
their licenses are listed in [NOTICE.txt](NOTICE.txt).

### Disclaimer of warranty

K-iwi is provided "as is", without warranty of any kind, express or
implied, including, without limitation, the implied warranties of
merchantability and fitness for a particular purpose, as set out in
sections 15 and 16 of the GNU GPL 3.0. The entire risk as to the quality
and performance of the software is with the user.

In particular, the following have been developed but not tested for use in
production:

- PHP 8.0 and 8.1 (K-iwi 2.0 is developed and tested on PHP 8.4);
- MySQL 8 (tested on MariaDB 11.8);
- web servers other than Apache 2.4 (nginx, IIS), and HTTPS ended on a
  proxy or a load balancer in front of the server;
- Db2 for i and the ODBC driver, installer included (the SQL the ORM writes
  for Db2 has only been tested on an emulation, not on a real IBM i);
- the installer's option that creates the database.

Whoever uses these features, or any other part of K-iwi, in production
does so at their own risk, and is responsible for testing them in their
own environment beforehand and for keeping backups of their data. To the
extent permitted by applicable law, in no event shall Krisoft s.r.l. or
the contributors be liable for any damages, whether direct, indirect,
incidental or consequential, including loss or corruption of data or loss
of business, arising out of the use of or the inability to use K-iwi,
even if advised of the possibility of such damages.

## Requirements

- Apache web server 2.4 or higher, with PHP as a module (mod_php) or PHP-FPM.
- PHP 8.0 or higher (developed and tested on PHP 8.4), with these extensions:
  - `mysqli` for MySQL/MariaDB, or `pdo_odbc` for any other ODBC compliant
    database (Oracle, PostgreSQL, SQL Server...);
  - `zlib` and `iconv` (both in standard PHP builds) for ZIP archives,
    spreadsheets and PDF files, and for output compression
    (`setting.compression`).
- Database server: MySQL or MariaDB (tested on MariaDB 11.8), or any other
  ODBC compliant database.

## Release log

- **2.0** (release candidate 2.0.0-rc.1, 2027-01-01) — features from the K-iwi 2 line.
  - One `krsobjl/system/globals.php` for every entry point, nothing written
    by the installer but `config/installed.ini` with the address of the
    installation; paths from where the files are. The URLs never come from
    the request's Host header.
  - The admin's entry point is `krsobjp/admin.php` (`admin/` sends there).
    See [Upgrading](#from-1x-to-20).
  - `$this->schema`: the registered tables and their columns (type, length,
    primary key, null, default, auto-increment) as objects, read from the
    database each table lives on, with the metadata of `krs_fields` attached
    (see [Tables and columns](#tables-and-columns-schema)).
  - Metadata the database doesn't know, optional: the table a column refers
    to, validation rules (`required|email|maxlength:100`...) checked by
    `validate()`, read-only tables and connections. New nullable columns of
    `krs_fields`, `krs_tables` and `krs_databases`, added by
    `tools/upgrade.php` (see [Upgrading](#from-1x-to-20)).
  - `$this->orm`: reads and writes the rows of the registered tables without
    writing SQL (`find`, `findBy`, `count`, `insert`, `update`, `delete`,
    `parent`); names checked against the table, values bound, rows validated
    before they're written (see [Rows of the tables](#rows-of-the-tables-orm)).
  - `tools/cli.php`: runs a route of the user side from the command line, as
    a user and with that user's permissions (see
    [Command line](#command-line)).
  - The scheduler runs from cron on the command line, each job as a separate
    command line run without HTTP; only one scheduler run at a time
    (`logs/scheduler.lock`), over HTTP too.
  - The "page not found" answers with HTTP 404 (still 200 to KAJAX calls,
    like "forbidden").
  - Default values of the columns in `createTable()` (also from the module
    installers): a 4th element of the column, e.g.
    `array('STATE', array(KPDO::TYPE_VARCHAR, 20), KPDO::NOT_NULL, 'new')`;
    `null`, numbers, text and `'CURRENT_TIMESTAMP'` (TIMESTAMP and
    DATETIME). A default the column can't have is refused, the table isn't
    created.
  - Output compression (`setting.compression`): never on a response that
    already has a `Content-Encoding`, `Vary: Accept-Encoding` for caches,
    `q=0` respected; a page whose whole content is `0` is sent too.
  - Aliases, tables and connections turned off, rules per type: a table or
    a connection can have a second name to be found by (`ALIAS`), can be
    turned off (`IS_ACTIVE` = 0: the ORM refuses its tables, nothing is
    opened to a connection turned off; never the framework's own), and the
    rules of `krs_types.BASE_VALIDATION` apply to every column of that type
    (see [Tables and columns](#tables-and-columns-schema)).
  - Passwords of the other connections out of the database: the password
    of a connection (`krs_databases.PASSWORD`, Admin > Tools > Import
    Tables) can be `env:NAME` or `file:/absolute/path` instead of the
    password itself, or come from a function of yours
    (`UtilityDB::setPasswordResolver()`); the column is now 255 characters
    long (see [Security](#security)).
  - IP access per user (Admin > Users > IP access): a user can be limited
    to some IP addresses and networks, IPv4 or IPv6, for the login, the
    session and their API keys (see [Security](#security)). Users without
    rules work from anywhere, as before.
  - The code generator works on the schema and the ORM: the columns come
    from `$this->schema`, the generated model reads and writes through
    `$this->orm`, and the form shows under each field why the value was
    refused (type, length, required, validation rules). The key must be
    the table's primary key. Modules generated before keep working as
    they are (see [Code generator](#code-generator)).
  - Queries without SQL: `$this->orm->query('orders o')` with `select`,
    `join`/`leftJoin` (also by the reference between the tables), `where`
    with `OR` groups, `BETWEEN`, `IN`, `CONTAINS`, `STARTS WITH`, subqueries
    and `EXISTS`, `groupBy`/`having`, `orderBy`, `limit`/`offset`,
    aggregates (`count`, `sum`, `avg`, `min`, `max`), a short list of
    functions, `update`/`delete` by condition, `increment`;
    `OrmTable::insertMany()` and `$this->orm->transaction()`. The SQL is
    written for the database the tables are on: MySQL/MariaDB, or Db2 for i
    (IBM i 7.1 and later) through ODBC, declared on the connection
    (`krs_databases.DIALECT`, Admin > Tools > Import Tables, or
    `setDatabaseOptions()`). All the tables of a query must be on the same
    server (see [Queries](#queries)). Db2 for i and the ODBC driver
    are supported on paper, not yet tested on a real IBM i (the SQL of Db2
    only on an emulation).
  - Queries: joins on any conditions (`join('types t', function ($on) {
    ... })`), whole conditions (`where("o.TOTAL > o.PAID OR o.NOTE IS
    NULL")`), `CASE`, `IF()`, `CAST()`, more functions (`IFNULL`, `NULLIF`,
    `GREATEST`, `LEAST`, `FLOOR`, `CEIL`, `MOD`, `DATE`, `HOUR`, `MINUTE`,
    `SECOND`, `ADD_DAYS`, `ADD_MONTHS`, `ADD_SECONDS`, `DAYS_BETWEEN`,
    `SECONDS_BETWEEN`), values from PHP in an expression
    (`$this->orm->expr('QTY + ?', $qty)`), `update()` with expressions.
  - Queries on queries: a query read as a table (`$this->orm->fromSub()`,
    `joinSub()`, `leftJoinSub()`), a subquery as a column (`selectSub()`),
    `union()` and `unionAll()`, `lockForUpdate()`, `insertInto()` (INSERT
    ... SELECT) and `OrmTable::upsert()` (insert or change by primary key;
    MERGE on Db2 for i).
  - SQL policy: a module can be kept from writing SQL by hand
    (`sql.policy.<module> = "strict"` in `config/local.ini`; `warn`, the
    default, logs it, `legacy` allows it silently). Its SQL then goes through the ORM, or through
    named queries written once per database in `krsobjm/<module>/sql/`
    (`$this->orm->named()`). `tools/check_sql.php` lists the SQL written by
    hand in each module. The admin, `common` and `standard` run on the ORM
    and are always strict; the database backup is now part of the framework
    (`DatabaseBackup`).
  - Tables per tenant: the same tables once for each company or customer,
    side by side (`app_{tenant}_items`) or one database per tenant
    (`shop_{tenant}`), registered once; `$this->orm->forTenant($id)` reads
    and writes the tenant's tables, joined to the common ones (see
    [Tables per tenant](#tables-per-tenant)).
  - ODBC: `limit()` of the statements works (it did nothing), `query()` of
    the connection works (it always failed), `fetchAll()` gives the rows in
    the style asked.
  - Web installer: the first visit opens it, and it asks everything in the
    browser (database, title, language, HTTPS, the administrator); nothing
    is edited by hand. It can create the database, refuses one that already
    holds K-iwi, and removes the tables it made if something fails (MySQL).
  - Settings of the installation in `config/local.ini` (ignored by git),
    read after `config/config.ini` with its keys winning: the installer and
    Admin > Settings write there, `config.ini` only holds the defaults (no
    database credentials). `local.ini`, its copies and the database backups
    are written without access for the other users of the server, so the
    tools in `tools/` run as the web server's user (`sudo -u www-data …`);
    a settings file missing or unreadable stops them with exit code 1 (HTTP
    500 on the web) and says which file and user. See
    [Upgrading](#from-1x-to-20).
  - The version is defined once (`krsobjl/system/globals.php`), shown in
    the admin's footer. Dates of registration and last visit as
    `yyyy-mm-dd` (`tools/upgrade.php` converts the old ones).
  - The installer requires a database driver (`mysqli` or `pdo_odbc`) and
    takes the address of the site from the script, not from the path after
    it.
  - PHP deprecations are written to the log as "PHP Deprecated" (they were
    "PHP Unknown").
  - Guides: installation from scratch on Debian/Ubuntu and the upgrade from
    1.x step by step, in `krsobjd/` (English and Italian); a disclaimer of
    warranty lists what hasn't been tested for production (see
    [Disclaimer of warranty](#disclaimer-of-warranty)).
- **1.1.1** (2026-12-07) — fixes.
  - MySQL: after `commit()` or `rollBack()` the connection goes back to
    autocommit. Before, the writes made after a transaction were left
    uncommitted: lost at the end of the request (including the session
    saved in `krs_session` with `setting.use_session_db`), or undone by
    the `rollBack()` of a later transaction.
- **1.1.0** (2026-12-06) — libraries in plain PHP, upgrades from older
  versions.
  - New libraries, needing only zlib and iconv (see
    [ZIP, spreadsheets and PDF](#zip-spreadsheets-and-pdf)): `KZip` reads
    and writes ZIP archives with the methods of `ZipArchive`; `KReader`,
    rewritten without PHPExcel, reads XLSX, XLS 97-2003, XML Spreadsheet
    2003 and CSV with the same methods and callback as before; `KPdf`
    places text in millimetres over a background image, with the methods
    of the earlier mPDF-based `KPdf`.
  - `database.sql_mode` in the settings (also in Admin > Settings): the SQL
    mode of every MySQL connection, e.g. `NO_ENGINE_SUBSTITUTION` for
    applications written for servers without the strict mode. Empty or
    missing keeps the server's mode.
  - `tools/upgrade.php` upgrades a database made before 1.0 in place: a
    report first, changes only with `--apply`; `--repoint` for a copy of a
    database, `--sync-programs` registers the programs listed by the
    module installers (see
    [Upgrading from an older version](#upgrading-from-an-older-version)).
  - Removed the unused third-party `Spreadsheet_Excel_Reader`.
  - Removed the report pages (Admin > Extensions > Reports) and the
    `[report]` settings.
- **1.0.1** (2026-11-13) — fixes.
  - Plain HTML forms posted to the site (a print in a new tab, an export, an
    upload through an iframe) get the CSRF token too, so they are no longer
    refused as expired.
  - The shared scripts (`kajax.js`, `gui_control.js`,
    `bootstrap-security.js`) are loaded with `?v=` and their modification
    time, so after an update the browsers don't keep the old copy;
    `publicPath()` does it in the templates, like `makePath()` for the
    theme files.
  - Programs whose PROG carries parameters (`list&type=x`) are matched to
    their controller for the permissions.
  - A program tied to no module (used only as a permission flag) no longer
    fills the error log with warnings on every page.
- **1.0.0** (2026-11-09) — first public release.
  - MVC framework for business software: a user side (site) and an admin,
    MySQL/MariaDB or ODBC databases through KPDO (bound parameters, utf8mb4),
    sessions in the database or in files, API keys and a scheduler.
  - Admin: users and user groups with Read / Write / Delete levels per
    program, modules, languages with downloadable/uploadable
    language packs, Settings (config.ini through forms or a text editor,
    with backups), site and admin themes, database Backup / Restore, error
    log, audit trail, and a code generator for CRUD modules.
  - Site themes: kiwi (the look of the admin, light and dark), dashboard,
    dashboard_2.0 and default. Languages: English, Italian, Bulgarian.
  - Security: see [Security](#security) — CSRF protection, output escaping,
    login limits, a forced change of the default password, admin on its own
    host, trusted reverse proxies, security headers, updated JavaScript
    libraries.

## How to install

A step-by-step guide, with the commands for a Debian or Ubuntu server, is in
the manual: [Installing from scratch](krsobjd/en_MANUAL.md#installing-from-scratch)
([in Italian](krsobjd/it_MANUALE.md#installazione-da-zero)).

1. **Copy K-iwi to your server**, outside the public web folder: the
   **Source code (zip)** of a version on the
   [Releases](https://github.com/krisoftk/k-iwi/releases) page, or
   `git clone -b <version> https://github.com/krisoftk/k-iwi.git` (e.g.
   `-b v2.0.0-rc.1`; without `-b` you get `main`, the development of 2.0). Then
   point the web server's DocumentRoot to the `krsobjp` folder (the only
   public one). Everything else —
   configuration, libraries, modules, logs, sessions — stays outside the web
   root. Apache example:

   ```apache
   DocumentRoot /path/to/k-iwi/krsobjp
   <Directory /path/to/k-iwi/krsobjp>
       Options FollowSymLinks
       AllowOverride All
       Require all granted
   </Directory>
   ```

   Put nothing else in `krsobjp` (backups, exports, copies of the
   configuration): everything in it is served to anyone who asks.

   The folders outside `krsobjp` also ship an `.htaccess` that denies any
   access, as a safety net if the DocumentRoot points to the project root by
   mistake. Only Apache reads it, and only where `AllowOverride` allows it
   (`AuthConfig` or `All`) on the project root's folders: nginx, IIS and
   PHP's built-in server ignore it and serve `config/local.ini`, with the
   database password, to anyone who asks. If the DocumentRoot really can't
   be `krsobjp`, K-iwi still works with the address ending in `/krsobjp/`
   (e.g. `https://example.com/krsobjp/`), but then the protection of
   everything else is up to that `.htaccess` or the web server's rules.

2. **Make `config/`, `logs/`, `sessions/` and `backup/` writable** by the
   web server's user (and `krsobjm/` too, during development, to use the
   code generator), e.g. on Debian/Ubuntu
   `sudo chown -R www-data:www-data config logs sessions backup`.

3. **Have an empty database** and a user that can use it. With MySQL/MariaDB
   use the `utf8mb4` charset. If the user may create databases, the
   installer can create it. For instance (put your own password in place of
   `a-strong-password`):

   ```sql
   CREATE DATABASE kiwi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'kiwi'@'localhost' IDENTIFIED BY 'a-strong-password';
   GRANT ALL PRIVILEGES ON kiwi.* TO 'kiwi'@'localhost';
   ```

4. **Open the site** in the browser (`https://yourserver/`), with the host
   name it will keep: until K-iwi is installed every page leads to the
   installer (`install/index.php`). No file has to be edited by hand. The
   installer:
   - checks the server (PHP version, extensions, writable folders);
   - asks for the database (driver `mysql` for MySQL/MariaDB or `odbc`,
     server, port, name, user, password, whether to create it), the name of
     the application, the default language, whether the links use HTTPS, and
     the administrator (user name, name, email, password);
   - tries the connection and refuses a database that already holds K-iwi
     tables (an existing installation is updated with `tools/upgrade.php`);
   - creates the tables, writes `config/local.ini` (the settings, database
     password included) and `config/installed.ini` (the address of the site).
     If something fails halfway, the tables it created are removed and
     nothing is kept.

   At the end it shows **Installation complete** with the links to the home
   page and to the admin (`admin.php`), where you log in with the
   administrator you have just created. From then on the installer answers
   403. Until then whoever opens the site installs K-iwi and chooses the
   administrator: run it as soon as the files are on the server, or keep the
   server unreachable until you have done so.

**Where the settings are.** `config/config.ini` holds the defaults and is
versioned; it's never written to. `config/local.ini` holds the values of the
installation and is ignored by git: it's read after `config.ini`, and its keys
win. So `git pull` updates the defaults without touching your settings. Any
key of `config.ini` can go in `local.ini` too, also by hand.

## Upgrading from an older version

### From 1.x to 2.0

In this order (an installation made with git):

1. Back up the database and the folder.
2. Move into `config/local.ini` the values you changed in `config/config.ini`
   (at least `[database]`: user, password, name), then restore the shipped
   file: `git checkout config/config.ini`.
3. `git fetch origin` and `git checkout v2.0.0-…` (or `main`). From a zip,
   unpack 2.0 in a new folder and copy `config/local.ini`, the old
   `krsobjp/globals.php` and `krsobjp/admin/globals.php`, and your modules.
4. `php tools/upgrade.php --database=<name>` (report), then with `--apply`,
   as the web server's user.
5. Delete the two old `globals.php`; move any Apache rule on `/admin/` to
   `admin.php`.

The details:

- The admin's address is `admin.php` (e.g. `https://yourserver/admin.php`).
  The old `admin/` address still works: it sends to `admin.php`. **If the
  web server protects the admin by its folder** (a password or the allowed IPs
  on `/admin/` in the Apache configuration), move that rule to `admin.php`.
- The settings of the installation can go in `config/local.ini` (ignored by
  git), read after `config/config.ini` with its keys winning; Admin > Settings
  writes there from now on. An installation whose values are in `config.ini`
  keeps working as it is; moving them to `local.ini` (and restoring the
  shipped `config.ini`) avoids conflicts at the next `git pull`. The
  `config.ini` of 2.0 has no database user, password and name (1.x shipped
  example values) and its `framework.title_page` is `K-iwi`: put the values
  your installation uses in `local.ini` before updating.
- The address of the installation is in `config/installed.ini` and no
  longer in the `krsobjp/globals.php` and `krsobjp/admin/globals.php` written
  by the old installer; the paths come from where the files are, so the
  installation can be moved. `php tools/upgrade.php --database=<name> --apply`
  writes `installed.ini` from the old `krsobjp/globals.php` (until then the
  old file is still read, so the site keeps working). Afterwards the two old
  files can be deleted. If the site moves to another address, change
  `config/installed.ini`:

  ```ini
  [installation]
  installation.url_http = "http://www.example.com/"
  installation.url_https = "https://www.example.com/"
  ```
- It makes `krs_databases.PASSWORD` 255 characters long (it was 45), and
  says which connections give their password as `env:` or `file:` that the
  shell running it can't resolve (it checks the credentials of the others).
- The same command adds the metadata columns of 2.0 (`krs_fields.REF_TABLE`,
  `REF_FIELD`, `VALIDATION`; `IS_READ_ONLY`, `ALIAS` and `IS_ACTIVE` of
  `krs_tables` and `krs_databases`; `krs_types.BASE_VALIDATION`: nullable,
  `IS_ACTIVE` 1 for every row already there) and the references between the
  framework's tables. Until then the framework works without them.
- It also adds the table of the IP access per user, `krs_users_ip_rules`.
  A database used by K-iwi 2 already has it: it's only registered, and from
  then on its rules are applied (the report says how many users are limited
  to some addresses). Unlike K-iwi 2, a user without rules isn't refused:
  they work from any address.
- The modules written for 1.x run unchanged. Their SQL written by hand is
  allowed and written to `logs/error.txt` once per place and request (the
  default policy `warn`, see [SQL written by hand](#sql-written-by-hand-policy-and-named-queries));
  `sql.policy.<module> = "legacy"` in `config/local.ini` keeps it out of the
  log until the module is moved to the ORM.

### From before 1.0

A database of an installation made before 1.0 (0.6 and the versions with the
same `krs_` tables) is upgraded in place, without the installer:

```
php tools/upgrade.php --database=<name>            # report only
php tools/upgrade.php --database=<name> --apply    # report and upgrade
```

The report lists what would change and what needs a decision; nothing is
written without `--apply`. The upgrade adds the new columns, keys and tables
of 1.0, converts the `krs_` tables to `utf8mb4` (`--all-tables` converts the
tables of the modules too), and removes the old sessions. The IDs of users,
groups, programs and menus don't change, so the tables of the modules that
refer to them keep working, and the users keep their passwords: the old
salted sha1 hashes become bcrypt at the first login.

Before converting a `latin1` table it checks whether the text in it is really
latin1 or UTF-8 saved into latin1 columns (common with old programs): the
latter is kept byte for byte, so accented letters don't turn into `Ã¨`; a
table with both is left alone and reported.

It also reports the controllers that no program points to (1.0 refuses them,
see [Security](#security)), the programs pointing to missing controllers,
the users without a group, and the permissions with only some levels, since
in 1.0 `EXECUTION_ENABLED` means "delete".
`--sync-programs=<module>` registers the programs that the module's installer
lists and the database lacks (they are given to no group: assign them in
Admin > User Groups); the installer is only read, through
`Install::definitions()`, not run.

Host, user and password come from `config/config.ini` and `config/local.ini`,
the database is the
one given. Try it on a copy first, and take a backup before running it on the
real database. A copy keeps the name of the original in `krs_databases`, so
the framework running on it would still use the original:
`--repoint=<original>` makes those rows name the copy, and without it
`--apply` refuses to start.

Each row of `krs_databases` also carries the user and password the framework
opens those tables with (not the ones of the settings): the report tries
them, without printing them, and tells if they can't open the database.

## Command line

`tools/cli.php` runs a route of the user side from the command line, without
a web server and without HTTP, as an existing user and with that user's
permissions (the same checks as on the site; the admin's routes don't exist
there):

```sh
php tools/cli.php <route> --user=<username> [name=value ...]
php tools/cli.php mymodule/export/run --user=system year=2026
```

Every `name=value` becomes a GET parameter of the request. The page goes to
standard output, errors to standard error and to the error log. The exit code
is 1 when the route answers with an HTTP error (403 without permission, 404
for a route that doesn't exist). No password is asked: whoever can run PHP on
the server can already read `config/local.ini`. No session is started.
Run it as the web server's user (e.g. `crontab -u www-data -e`), so the files
it writes stay usable by the site.

## API keys and the scheduler

Every route of the user side requires a login. Machine-to-machine callers
(external systems, the scheduler when cron calls it over HTTP) authenticate
with an API key instead of a session. A key belongs to a user and grants exactly that
user's permissions; only its SHA-256 hash is stored in the database.

Manage keys from the command line:

```sh
php tools/api_key.php create <username> [description]
php tools/api_key.php list
php tools/api_key.php revoke <id>
```

The key is printed only once, when it's created. On installations made before
API keys existed, the first run also creates the `krs_api_keys` table.

Send the key in the `X-API-KEY` header (preferred) or as an `api_key` POST
field. A key in the URL (`?api_key=`) is refused with a 401: it would end up
in the web server's access logs, in proxies and in the browser history. To expose an API from a module, extend `ApiController`: it checks
the HTTP method and that the request really came with a key (not with a
browser session cookie), and answers with a standard JSON
`{ "result", "stato", "id", "msg" }`:

```php
class ControllerMymoduleApiOrders extends ApiController {
	public function insert() {
		if (!$this->authorize('POST')) {
			return;
		}

		$this->load->model('mymodule/orders');
		$this->respond($this->model_mymodule_orders->insert($this->user->getId(), $this->request->post));
	}
}
```

```
POST https://yourserver/index.php?route=mymodule/api/orders/insert
X-API-KEY: <key>
```

The scheduler runs the jobs listed in `krs_scheduler`, typically from cron
with a dedicated "system" user. The recommended way is the command line:

```cron
*/5 * * * * php /path/to/k-iwi/tools/cli.php common/scheduler --user=system > /dev/null 2>&1
```

Each job then starts as a separate command line run, as the same user, without
going through the web server (no certificate, no timeouts of the web server).
It needs PHP's `exec()` (`popen()` on Windows) to be enabled.

Only one scheduler run at a time: a run that finds another one still going
(lock on `logs/scheduler.lock`) does nothing, so the same jobs never start
twice.

The scheduler can also be called over HTTP with a key; it passes the same key
on to every job it starts:

```cron
*/5 * * * * curl -s -H "X-API-KEY: <key>" "https://yourserver/index.php?route=common/scheduler" > /dev/null
```

Over HTTP the scheduler starts each job with a request to this same installation,
sending the key in the `X-API-KEY` header (so it never shows up in the web
server's access logs). With `setting.use_ssl = "1"` the request goes over
https and the server certificate is verified; on a server with a self-signed
certificate add this line to `config/local.ini` (or set it from
Admin > System > Settings), otherwise the jobs won't start (the reason is
written in the error log):

```ini
setting.scheduler_ssl_verify = "0"
```

## Code generator

**Admin > Tools > Generator** writes a working CRUD module (list with search
and pagination, insert/update form, delete) for a database table:

1. Register the table with **Admin > Tools > Import Tables**.
2. Generate the module: pick the table, the fields and the features. Several
   tables can be generated into the same module.
3. Install it from **Admin > Extensions > Modules**: this creates the menu
   items and the programs (list, and "New ..." for the insert form).
4. Give the user groups access to the new program
   (**Admin > Users > User Groups**), with one or more levels: **Read**
   (list, search), **Write** (new records and changes, the "New ..." menu
   item included) and **Delete**. Each user sees and can open only what their
   groups allow, also when typing the address by hand.

The module gets a language file for every active language (labels of the
page, the list and the fields, plus `menu.php` for the menu items): they start
out with the field names in every language and are translated from
**Admin > System > Languages**. The common messages (added, updated, deleted)
come from the user side's main language file.

The generated model goes through the ORM (see
[Rows of the tables](#rows-of-the-tables-orm)): every value is checked
against the column and the validation rules of `krs_fields` and
`krs_types` before it's written, and the form shows the reason under the
field (texts `error_rule_*` of the user side's main language file). An
empty field is NULL for a column that can be NULL and isn't text, and
"required" for a NOT NULL column without a default. The list is ordered by
the key, the search is "starts with", ENUM columns get a list of their
values and text columns the length of the column as limit. Rows are found by
the primary key, so insert, update and delete need a table that has one,
and the key fields must be that key (ticked on their own when the table is
picked); updating or deleting a row that is no longer there says so instead
of reporting success. The relationships' autocomplete reads the related table through
the ORM too and returns only its id and label.

The generator writes PHP files into `krsobjm/<module>/`, so the web server
needs write access there while you use it. It's a development tool: on a
production server keep `krsobjm/` read-only and copy the generated module in
with the rest of the code.

### Permissions in your own modules

Access belongs to the controller: any program registered on it counts, and
the method decides the level it needs. By default `index` and the methods
starting with `autocomplete`, `get`, `search`, `list` or `view` need Read,
those starting with `delete` need Delete, and every other method needs Write.
A controller can state it explicitly:

```php
class ControllerMymoduleOrders extends Controller {
	const ACCESS = array('export' => 'read', 'ping' => 'login');
	...
}
```

`'login'` opens a method to any logged-in user. A route of a module whose
controller has no program registered at all is refused, unless the method is
declared `'login'`: register the programs in the module's installer.

### Printing data

Print every value that comes from the database with `esc()`, e.g.
`<?php echo esc($row['NAME']); ?>`, and use `json_encode()` for a value inside
JavaScript. The input escaping of `Request` only covers what comes from
K-iwi's own forms: data written by other programs, imports or APIs would
otherwise run as HTML in the page (XSS). `esc()` doesn't escape twice the
values Request already escaped. The generator does this for you; modules
generated before this version should be generated again, or changed by hand.

### Tables and columns (schema)

`$this->schema`, in controllers and models, describes every table registered
in `krs_tables` (the framework's and the ones added with **Admin > Tools >
Import Tables**), with the structure read from the database the table lives
on:

```php
$table = $this->schema->table('orders');          // null if not registered
$id = $table->getSinglePrimaryKey();               // FieldSchema, null if none or composite

foreach ($table->getFields() as $name => $field) {
	$field->getType();       // KPDO type, for bindParam()
	$field->getLength();     // e.g. 45 for varchar(45)
	$field->isNullable();
	$field->isRequired();    // not null, no default, not auto-increment
	$field->getDefault();    // null if the column has none
}

$table->getConnection();   // the KPDO the table lives on (krs_databases)
```

Each table is read once per request, the first time it's asked for.

What the database doesn't know can be added to a column with
`setFieldMetadata()`, also for the tables added with Import Tables: the
table it refers to and validation rules.

```php
$this->schema->setFieldMetadata('orders', 'USER_ID', array('ref_table' => 'krs_users'));
$this->schema->setFieldMetadata('orders', 'EMAIL', array('validation' => 'required|email|maxlength:100'));

$errors = $this->schema->table('orders')->validate($row, true);   // $row: column => value; true: insert
// array('EMAIL' => array('rule' => 'email', 'param' => null), ...), empty if valid
```

`validate()` checks the type, length and range of each column and its
rules: `required`, `email`, `url`, `integer`, `numeric`, `date`,
`datetime`, `time`, `min:N`, `max:N`, `minlength:N`, `maxlength:N`,
`in:a,b,c`. An empty value passes every rule but `required`. A column the
table doesn't have is an error too (`unknown`). `getReferences()` lists the
columns that refer to another table, `$this->schema->referencesTo('krs_users')`
the columns that refer to a table; `isReadOnly()` tells whether the table
or its connection is marked `IS_READ_ONLY`.

Tables and connections have options too, and the types of `krs_types`
rules every column of the type must follow:

```php
$this->schema->setTableOptions('t_orders', array('alias' => 'orders'));  // table('orders') finds it
$this->schema->setTableOptions('orders', array('active' => false));      // the ORM refuses it
$this->schema->setTableOptions('orders', array('read_only' => true));    // the ORM doesn't write to it

$erp = $this->schema->databaseId('erp');            // krs_databases by alias, then by database name
$this->schema->setDatabaseOptions($erp, array('alias' => 'erp', 'active' => false));
$this->schema->connection($erp);                    // null: turned off

$this->schema->setTypeValidation(KPDO::TYPE_INTEGER, 'min:0');           // every INTEGER column
$this->schema->setTypeValidation(KPDO::TYPE_VARCHAR, 'maxlength:200', '255');
```

A name always wins over an alias; an alias is a plain name and doesn't name
another table (or connection). A table is inactive when it or its
connection is turned off: `table()` still describes it (`isActive()` is
false) but `$this->orm->table()` throws `OrmException`. The framework's
tables (`krs_*`) and its own connection are always active. The rules of a
column's own `VALIDATION` are added to those of its type and win over a
rule of the same name. A column's type is the one of its `krs_fields` row;
for a table without one, the `krs_types` row with the same type and length,
or else the one with the same type and no `PARAM`.

### Rows of the tables (ORM)

`$this->orm`, in controllers and models, reads and writes the rows of the
registered tables without SQL. Rows are plain arrays, as everywhere else:

```php
$orders = $this->orm->table('orders');

$order = $orders->find($id);                                 // null if not there
$open  = $orders->findBy(array('STATUS' => 'open', 'TOTAL >=' => 100), 'DATE DESC', 20, 40);
$n     = $orders->count(array('USER_ID' => $user_id));
$user  = $orders->parent($order, 'USER_ID');                 // the krs_users row (metadata REF_TABLE)

try {
	$id = $orders->insert(array('USER_ID' => $user_id, 'TOTAL' => '99.90'));   // the new ID
	$orders->update($id, array('STATUS' => 'paid'));                          // rows changed
	$orders->delete($id);                                                     // rows deleted
} catch (OrmValidationException $e) {
	$errors = $e->getErrors();     // column => array('rule' => ..., 'param' => ...)
	$texts = $e->getMessages($this->language);   // column => message for the user
}
```

Conditions are column => value, all of them must hold: `null` is `IS NULL`,
a list is `IN`, and an operator can follow the name (`'TOTAL >='`, `'NAME
LIKE'`, `'ID NOT IN'`, `'NOTE <>' => null`). A key is the value of the
primary key, or column => value when it has more columns.

- Every table and column name is checked against the table before it goes
  into SQL, and every value is bound: a name, operator or order that isn't
  allowed throws `OrmException`. A non-numeric value compared with `=` to a
  numeric column (an ID from the URL) just finds nothing.
- Every row is validated (`validate()`, see above) before `insert()` and
  `update()`; tables marked read-only can't be written.
- Each table is read and written on its own connection (`krs_databases`).
- It doesn't check permissions: the controller does (see
  [Permissions in your own modules](#permissions-in-your-own-modules)).
- The values are written as given: those of `$this->request` are escaped
  for HTML (see [Printing data](#printing-data)).

#### Queries

`$this->orm->query()` reads any number of tables, of the same server,
with joins, groups and aggregates, still without SQL. The model asks for
what it needs; the ORM writes the SQL of the database the tables are on, so
the same model works on MySQL/MariaDB and on Db2 for i:

```php
$rows = $this->orm->query('orders o')                 // table and the name the query calls it
	->select('o.ID', 'o.DATE', 'c.NAME AS CUSTOMER')
	->join('customers c', 'c.ID', 'o.CUSTOMER_ID')     // or ->join('customers c'): the reference
	->where('o.STATUS', 'open')
	->where('o.DATE BETWEEN', array($from, $to))
	->whereAny(function ($q) {                         // ( ... OR ... )
		$q->where('c.COUNTRY', 'IT')->where('o.TOTAL >=', 1000);
	})
	->orderBy('o.DATE DESC')
	->limit(20)->offset(40)                            // or ->forPage($page, 20)
	->get();                                           // rows; also first(), value(), pluck(), exists()

$n     = $this->orm->query('orders')->where('STATUS', 'paid')->count();
$total = $this->orm->query('orders')->where('STATUS', 'paid')->sum('TOTAL * QTY');

$months = $this->orm->query('orders')
	->select('YEAR(DATE) AS Y', 'MONTH(DATE) AS M', 'COUNT(*) AS N', 'SUM(TOTAL) AS T')
	->groupBy('Y', 'M')->having('T >', 1000)->orderBy('Y', 'M')
	->get();

$vip = $this->orm->query('customers')->select('ID')->where('VIP', 1);
$this->orm->query('orders')->where('CUSTOMER_ID IN', $vip)->get();
$this->orm->query('orders o')->whereNotExists($this->orm->query('lines l')->whereColumn('l.ORDER_ID', 'o.ID'))->get();

$this->orm->query('items i')
	->leftJoin('types t', function ($on) {             // any conditions
		$on->whereColumn('t.CODE', 'i.TYPE')->where('t.TABLE_NAME', 'ITEMS');
	})
	->select("i.CODE", "CASE WHEN i.QTY > 0 THEN 'yes' ELSE 'no' END AS AVAILABLE", 'IFNULL(t.LABEL, i.TYPE) AS TYPE')
	->where("i.QTY < i.MIN_QTY OR i.NOTE IS NOT NULL")  // a whole condition
	->where($this->orm->expr('i.PRICE * ? > i.MAX_PRICE', $rate))   // values from PHP: ?
	->get();

$this->orm->query('orders')->where('STATUS', 'draft')->where('DATE <', $limit)->delete();   // rows deleted
$this->orm->query('orders')->where('ID', $id)->update(array('STATUS' => 'paid'));           // validated
$this->orm->query('stock')->where('ITEM_ID', $item)->decrement('QTY', 2);
$this->orm->query('lines')->where('ID', $id)->update(array(
	'RECEIVED' => $this->orm->expr('RECEIVED + ?', $qty),  // an expression: not validated
	'CLOSED'   => 1,
));

$ids = $this->orm->table('lines')->insertMany($rows);          // all validated first, then all or none
$this->orm->table('stock')->upsert(array('WH' => 'MI', 'ITEM_ID' => $item, 'QTY' => $qty));   // added, or changed

// a query read as a table, a subquery as a column
$totals = $this->orm->query('lines')->select('ORDER_ID', 'SUM(AMOUNT) AS TOTAL')->groupBy('ORDER_ID');
$this->orm->query('orders o')
	->joinSub($totals, 't', 't.ORDER_ID', 'o.ID')
	->selectSub($this->orm->query('notes n')->select('COUNT(*) AS N')->whereColumn('n.ORDER_ID', 'o.ID'), 'NOTES')
	->select('o.ID', 't.TOTAL')
	->get();
$big = $this->orm->fromSub($totals, 't')->where('t.TOTAL >', 1000)->count();

$this->orm->query('customers c')->select('c.NAME AS NAME')
	->unionAll($this->orm->query('suppliers s')->select('s.NAME'))
	->orderBy('NAME')->get();
$this->orm->query('orders o')->select('o.ID', 'o.TOTAL')->where('o.YEAR', 2020)->insertInto('orders_archive');

$this->orm->transaction('orders', function ($orm) use ($order, $lines) {
	$id = $orm->table('orders')->insert($order);
	// ... an exception here undoes the insert
});

$this->orm->transaction('stock', function ($orm) use ($item) {
	$row = $orm->query('stock')->where('ITEM_ID', $item)->lockForUpdate()->first();   // nobody else changes it now
	// ...
});
```

- **Conditions**: `'COLUMN'` or any expression, optionally followed by
  an operator: `=`, `<>`, `<`, `<=`, `>`, `>=`, `LIKE`, `NOT LIKE`, `IN`,
  `NOT IN`, `BETWEEN`, `NOT BETWEEN`, `CONTAINS`, `STARTS WITH`, `ENDS WITH`
  (with these three, `%` and `_` in the value are plain characters).
  `whereAny()`, `whereAll()`, `whereNot()` group them; `whereColumn()`
  compares two columns; a value can be a subquery selecting one column, or
  an expression (`$this->orm->expr(...)`). `where()` with only a text takes
  a whole condition: comparisons, `IS [NOT] NULL`, `[NOT] LIKE`,
  `[NOT] IN (...)`, `[NOT] BETWEEN ... AND ...`, joined with `AND`, `OR`,
  `NOT` and parentheses; so does `having()`, with aggregates. The texts
  written in it are bound like the other values.
- **Joins**: `join('t x', 'x.ID', 'o.X_ID')`, a list of column pairs,
  nothing (the registered reference), or a function receiving the
  conditions of the `ON`, written as those of `where()`.
- **Expressions**: columns (`alias.NAME`, or `NAME` when only one table
  has it), numbers, texts in single quotes, `NULL`, `+ - * /`,
  `CASE WHEN ... THEN ... [ELSE ...] END` (also `CASE x WHEN ...`),
  `IF(condition, a, b)`, `CAST(x AS INTEGER | BIGINT | DECIMAL(p, s) |
  VARCHAR(n) | CHAR(n) | DATE | TIME | TIMESTAMP)` and these functions, each
  written in the SQL of the database: `UPPER`, `LOWER`, `TRIM`, `CONCAT`,
  `LENGTH` (characters), `SUBSTR`, `COALESCE`, `IFNULL`, `NULLIF`,
  `GREATEST`, `LEAST`, `ABS`, `ROUND`, `FLOOR`, `CEIL`, `MOD`, `YEAR`,
  `MONTH`, `DAY`, `HOUR`, `MINUTE`, `SECOND`, `DATE`, `TODAY()`, `NOW()`,
  `ADD_DAYS(d, n)`, `ADD_MONTHS(d, n)`, `ADD_SECONDS(t, n)`,
  `DAYS_BETWEEN(from, to)`, `SECONDS_BETWEEN(from, to)`, and `COUNT(*)`,
  `COUNT([DISTINCT] x)`, `SUM`, `AVG`, `MIN`, `MAX`. Nothing else: no SQL
  of one database written by hand, and nothing the caller writes reaches
  the SQL without being checked. The words of the language (`AND`, `OR`,
  `NOT`, `IS`, `IN`, `LIKE`, `BETWEEN`, `CASE`, `WHEN`, `THEN`, `ELSE`,
  `END`, `AS`, `DISTINCT`, `NULL`) can't be column names in an expression.
  A number compared with a text that isn't one throws `OrmException` (Db2
  refuses it).
- **Values from PHP**: `$this->orm->expr($text, ...$values)` puts each
  value in place of a `?` of the expression, bound: in `select()` (with
  `AS`), `where()`, `having()`, `orderBy()`, `groupBy()` and as a value of
  `update()`. As many values as `?`, or `OrmException`.
- **Rows**: output name => value. What isn't a column needs a name (`AS`);
  two items with the same name throw `OrmException`. Without `select()`,
  all the columns of all the tables (a name repeated in a joined table:
  the first table's).
- **Groups**: what's selected is either in `groupBy()` or an aggregate,
  as Db2 requires: MySQL would otherwise give any row's value.
- **One server per query**: all the tables of a query, its subqueries
  included, must be on connections of `krs_databases` with the same driver,
  host, port, user and dialect (`OrmException` otherwise, naming the tables
  and the connections). The query runs on the connection of its first
  table; a table of another database of that server is written with its
  database (`shop_3.items`). The tables of one module can be on different
  servers: each query stays on one.
- **Queries as tables**: `$this->orm->fromSub($query, 'x')`,
  `joinSub($query, 'x', ...)` and `leftJoinSub()` read the rows of a query
  as a table called `x`, with the columns it selects (by their names); a
  join needs the columns or a function with the conditions. The query
  doesn't see the tables of the one around it, has an order only with a
  limit, and is copied as it is when given.
- **Subqueries as columns**: `selectSub($query, 'NAME')`: the value of a
  query selecting one column, which can use the tables of the query around
  it (`whereColumn('n.ORDER_ID', 'o.ID')`).
- **Union**: `unionAll($query)` adds the rows of another query,
  `union($query)` without the repeated ones. Same number of columns, in
  the same order; names and types of the first query. `orderBy()`,
  `limit()` and `offset()` of the first act on the whole, ordering by the
  names of the select items; the other queries have none of their own.
  `count()` and `first()` work; `sum()` and the like on the whole: read the
  union with `fromSub()`.
- **Locks**: `lockForUpdate()` locks the rows read by `get()` or `first()`
  until the end of the transaction (MySQL `FOR UPDATE`; Db2 for i `WITH RS
  USE AND KEEP EXCLUSIVE LOCKS`, which needs the files to be journaled).
  Only on rows of tables: no distinct, groups, aggregates, union or query
  read as a table.
- **Copies**: `insertInto($table, $columns = null)` adds to `$table` the
  rows of the query (`INSERT ... SELECT`), each select item into the column
  with its name or into `$columns` in order; no order or limit. The values
  come from the database and aren't validated.
- **Upsert**: `OrmTable::upsert($row, $update = null)` adds the row, or
  changes the row with the same primary key: the columns `$update` (by
  default all those given outside the key; `array()`: none). Validated as
  `insert()`, the whole key given; returns the key. One statement: `INSERT
  ... ON DUPLICATE KEY UPDATE` on MySQL (which also fires on a clash with
  another unique key: use it on tables whose only unique key is the
  primary one), `MERGE` on Db2 for i.
- **Changes by condition**: `update()`, `increment()`, `delete()` work on
  one table, without joins, order or limit (a condition with a subquery
  instead). Without conditions they refuse, unless `allRows()` is called
  first. A value of `update()` can be an expression on the row's columns
  (`$this->orm->expr('QTY - ?', $used)`): the other values are validated,
  the expressions aren't.
- **Transactions**: `$this->orm->transaction($table, $work)` commits if
  `$work` returns and rolls back if it throws; on the connection of
  `$table` only. Inside a transaction already open, `$work` just runs in it.
  The ODBC driver doesn't do transactions yet (on IBM i they need the files
  to be journaled): there `$work` runs without one.
- `toSql()` gives the SELECT as it would be sent, with its values.

The SQL dialect of a connection is its `krs_databases.DIALECT`: `mysql`
(MySQL and MariaDB, the default for the `mysql` driver) or `db2i` (Db2 for
IBM i, through ODBC with the IBM i Access driver; an ODBC connection has to
declare it). Admin > Tools > Import Tables asks for it with the connection,
or:

```php
$this->schema->setDatabaseOptions($this->schema->databaseId('erp'), array('dialect' => 'db2i'));
```

On Db2 for i the ORM writes SQL that works from 7.1 on: pages are made
with `ROW_NUMBER()` (`OFFSET ... FETCH` came with 7.1 TR11), the first
rows with `FETCH FIRST n ROWS ONLY`; `CHAR` columns come back without the
blanks that fill them, as on MySQL; the average of whole numbers and their
division keep the decimals, as on MySQL; `GREATEST`/`LEAST` are the scalar
`MAX`/`MIN`, dates move with labelled durations (`+ (n) DAYS`), and
`SECONDS_BETWEEN` is exact (`DAYS` and `MIDNIGHT_SECONDS`, not the estimate
of `TIMESTAMPDIFF`); `upsert()` is a `MERGE` with typed values (7.1 and
later). `NULL` sorts last in ascending order on Db2 and first on MySQL:
the ORM doesn't change that. Functions of MySQL only (`GROUP_CONCAT`, `RAND`...)
aren't in the list. Names are written in double quotes,
so they must be registered as the system has them (usually in capitals).
Db2 can't describe its tables to K-iwi yet: their columns come from
`krs_fields`.

#### Tables per tenant

When an application keeps the same tables once for each company, customer
or shop (the tenant), they are registered once, with `{tenant}` where the
tenant goes:

- tables side by side in one database: the table name, `app_{tenant}_items`
  (`app_1_items`, `app_2_items`...);
- one database per tenant (a library on IBM i): the database name of the
  connection, `shop_{tenant}` (`shop_1`, `shop_2`...), the tables keeping
  their names.

Admin > Tools > Import Tables takes `{tenant}` (once) in both names. An
alias (`setTableOptions('app_{tenant}_items', array('alias' => 'items'))`)
gives the table a name without it. The queries then name the tenant:

```php
$orm = $this->orm->forTenant($companyId);            // letters, digits and _
$items = $orm->query('items i')
	->join('krs_users u', 'u.ID', 'i.USER_ID')         // a common table: same for everybody
	->where('i.QTY >', 0)
	->get();
$orm->table('items')->insert($row);                  // into the tenant's table
```

- Without `forTenant()` a table per tenant throws `OrmException`: no query
  can reach a tenant's data by mistake. The tenant goes into the names only
  after it's checked (letters, digits and `_`, at most 32).
- The tables of everybody (the framework's, the registries shared by the
  tenants) and the tenant's ones can be in the same query, on the same
  server: with one database per tenant the ORM writes `shop_3.items`.
- The columns are those of the tenant's table, described on it; the
  metadata of `krs_fields` (references, validation) are the same for every
  tenant. `$this->schema->table('items', null, $tenant)` gives the
  structure; without the tenant, only the template (`isPerTenant()`).
- The generator doesn't write modules for tables per tenant yet.

#### SQL written by hand: policy and named queries

A module can be kept from writing SQL itself: every statement given to a
KPDO connection (`prepare()`, `exec()`, `query()`, `createTable()`...)
is checked against the file that gives it. The framework (`krsobjl/`,
`tools/`, the installer) may; a module (`krsobjm/<module>/`) follows its
policy in the settings (`config/local.ini`):

```ini
[sql]
sql.policy = "warn"             ; the modules not listed (the default):
                                ; allowed, written to the log once per
                                ; place and request
sql.policy.shop = "strict"      ; refused: SqlGuardException
sql.policy.billing = "legacy"   ; allowed, not logged
```

The admin, `common`, `standard` and `error` are strict whatever the
configuration says. A strict module uses the ORM, and for what the ORM
can't say (a function of one database, `GROUP_CONCAT`, a statement of its
own) a **named query**: SQL written once per database in a file of the
module, the only SQL it can run.

```php
// krsobjm/shop/sql/sales_by_agent.php
return array(
	'table'  => 'orders',                      // its connection runs the query
	'params' => array('from' => 'DATE', 'agents' => 'INTEGER[]'),
	'mysql'  => "SELECT o.AGENT_ID, GROUP_CONCAT(o.CODE) AS CODES FROM {{orders}} o
	             WHERE o.DATE >= :from AND o.AGENT_ID IN (:agents) GROUP BY o.AGENT_ID",
	'db2i'   => "SELECT o.AGENT_ID, LISTAGG(o.CODE, ',') AS CODES FROM {{orders}} o
	             WHERE o.DATE >= :from AND o.AGENT_ID IN (:agents) GROUP BY o.AGENT_ID",
);

$rows = $this->orm->named('shop/sales_by_agent', array('from' => $from, 'agents' => $ids))->get();
```

- `{{name}}` is a registered table, written as the database calls it (for
  the tenant of `forTenant()`, on the same server as `table`).
- Every `:name` is declared in `params` with its KPDO type (a type ending
  in `[]` takes a non-empty list) and given, and nothing else is given:
  `OrmException` otherwise. Values are bound. Comments aren't allowed in
  the text.
- A connection whose dialect has no text refuses the query; a statement
  that isn't a `SELECT` on a read-only table is refused.
- `get()`, `first()`, `value()`, `execute()` (the rows changed), `toSql()`.

`php tools/check_sql.php [--strict] [<module> ...]` reads the code of the
modules and lists, file by file, the SQL written by hand (statements given
to a connection, connections opened with `mysqli`, `PDO`, `odbc_*`,
connections taken with `UtilityDB::getDBfromTable()`), and checks the
files of the named queries. Its exit code is 1 when a strict module (with
`--strict`, any module) has something to fix: it fits a CI step. The guard
at run time sees only KPDO: the tool finds the rest.

## ZIP, spreadsheets and PDF

Three libraries of `krsobjl/misc`, written in plain PHP (no extension besides
zlib and iconv), available to every module:

- **KZip** reads and writes ZIP archives with the methods of `ZipArchive`
  (`open`, `addFile`, `addFromString`, `getFromName`, `extractTo`, `close`),
  so `new ZipArchive` can become `new KZip`. `extractTo()` never writes
  outside the target folder.
- **KReader** reads XLSX, XLS (Excel 97-2003), CSV and the XML spreadsheets
  written by **KWriter**, recognising the format from the content. A callback
  gets each row; `$worksheet->getCellByColumnAndRow($column, $row)
  ->getCalculatedValue()` gives a value (numbers as floats, dates as Excel
  serial numbers, formulas with the result saved in the file).
- **KPdf** fills in pre-printed forms: text placed in millimetres over a
  background image (JPEG, or PNG without transparency), header and footer on
  every page, rows split into pages by `fillBody()`, Courier and Helvetica
  with accents and the euro sign.

## JavaScript libraries

The pages load jQuery 3.7.1 together with jQuery Migrate 3.5.2, which brings
back the APIs removed in jQuery 3 (e.g. `.size()`, `.andSelf()`) for older
plugins and modules. It doesn't print anything: to see which deprecated APIs
a page uses, type `jQuery.migrateWarnings` in the browser console. jQuery UI
1.14.2, DataTables 1.13.11 (Bootstrap 3 styling), moment 2.30.1 and the
plugins listed in `NOTICE.txt` are available to every module of the site.
There's no rich-text editor: a module that needs one should bring a
maintained editor (CKEditor 5, TinyMCE, ...).

Bootstrap is 3.4.1, out of support: `js/bootstrap-security.js` fixes its two
known XSS issues (CVE-2024-6484, CVE-2024-6485). jqPlot, fixedheadertable,
printElement, the colorpicker and SoundJS are no longer maintained but have
no known vulnerabilities; replace them when a module needs more. bgiframe,
jQuery File Tree and the jQuery UI Timepicker Addon are no longer included:
a module that uses them has to bring them.

## Settings

**Admin > System > Settings** shows the settings as K-iwi reads them
(`config/config.ini` with `config/local.ini` over it) in a form with one tab
per section (known keys get labels, drop-downs and checks; any other key is
shown as a text field), and writes the changed values to `config/local.ini`,
never to `config.ini`. A plain text editor edits the whole `local.ini`. Only
the changed lines are rewritten, so comments and order stay as they are.
Before saving, the file is checked to be valid ini, and if the database
settings change the new connection is tried first: if it fails nothing is
saved. A copy of the previous `local.ini` goes to `config/backup/` (the last
10, ignored by git because they contain the database password) and can be
reopened in the editor.

`database.sql_mode` sets the MySQL/MariaDB `sql_mode` of K-iwi's
connections (empty or missing: the server's). Modules written for servers
without the strict mode, which insert rows leaving out NOT NULL columns or
write `''` into numeric columns, need it off:

```ini
database.sql_mode = "NO_ENGINE_SUBSTITUTION"
```

`NO_BACKSLASH_ESCAPES` and `ANSI_QUOTES` are always left out, whatever the
setting: the escaping of the query parameters depends on it.

The links of the admin's **Help** menu come from the `[help]` keys of the
settings (`help.framework`, `help.documentation`, `help.support`,
`help.vendor`, the last one shown with the name in `framework.author`): point
them to your own documentation or helpdesk, or leave a value empty to hide
that entry. Only `http://` and `https://` addresses are used.

The page needs write access to `config/local.ini` and to `config/` (for the
backups); without it the page is read-only. On a production server you can
keep `config/` read-only and change `local.ini` by hand.

## Themes

**Admin > System > Themes** lists the themes of the site
(`krsobjm/standard/view/themes/<name>/`) and of the admin
(`krsobjm/admin/view/themes/<name>/`) and activates one, writing
`framework.theme` or `framework.theme_admin` with the same save as Settings
(backup copy included). Each theme is checked for its public folder
(`krsobjp/themes/<name>/`, or `krsobjp/themes/admin/<name>/` for the admin) and
for the files its templates point to through `makePath()` or a
`themes/<name>/...` link, so a half-installed theme shows what's missing. A
`preview.jpg` (or `.png`) in the public folder is shown as its preview.

In the templates, `makePath('css/kiwi.css')` gives the URL of a theme file and
`publicPath('js/gui/gui_control.js')` the path of a file of the shared public
folder (`krsobjp/`); both add `?v=` and the file's modification time, so after
an update the browsers download the new CSS and JavaScript by themselves
instead of keeping the cached copy.

The site ships four themes: `kiwi` (the look of the admin — same palette,
fonts and collapsible sidebar, light and dark — on top of Bootstrap 3, so the
pages made by the generator need no changes), `dashboard`, `dashboard_2.0`
and `default`.

## Languages

Each user picks their own language (**Admin > Users**, "Language"). Users who
haven't picked one, and anyone not logged in, get `setting.language` of
the settings, which also covers any text missing from the user's
language. The browser's language is never used. Italian and English are
included.

**Admin > System > Languages** adds, edits and removes languages. All the
texts of a language, from every module, travel as a single JSON file: download
the default language, translate the texts (not the keys) and upload the file
on the new language. Only the files contained in the upload are replaced. The
upload is validated as plain text and the PHP files are written by the server,
so nothing in the uploaded file gets executed.

Uploading writes into `krsobjm/<module>/language/`, so the web server needs
write access to those folders. As with the generator, on a production server
you can keep them read-only and deploy the language files with the rest of
the code.

## Backup / Restore

**Admin > Tools > Backup / Restore** saves the tables of the framework
database (the `[database]` settings, MySQL/MariaDB only)
to a `.sql` file written in PHP, so it works on hosting that can't run
`mysqldump`. Every statement is on its own line and the last line holds the
SHA-256 of the whole file. Sessions (`krs_session`) are left out unless you
tick them.

A backup made here, or uploaded after being downloaded, can be restored from
a confirmation page that lists the tables it replaces and those it leaves
alone. The file must pass the SHA-256 check and contain only the statements
this page writes, for the tables named in its header; each line runs as a
single statement. Before restoring, a full backup of the current database is
made automatically, because MySQL can't roll back `DROP`/`CREATE TABLE`: if
the restore stops halfway, that backup brings the database back.

The backup is part of the framework (`krsobjl/database/DatabaseBackup.php`),
not of the admin module: it's the one piece that writes SQL by hand, with
its own connection. Backups are kept in `backup/` in the project root (outside the public folder,
ignored by git), which the web server needs to write. They contain the whole
database, users and password hashes included: download the ones you need and
delete the others.

## Security

Before exposing an installation to any network you don't fully control (and
before deploying to production in general):

- **Run the installer as soon as the files are on the server**, with a
  strong administrator password: until then whoever opens the site installs
  K-iwi. Installations made before 2.0 have the `admin`/`admin` login:
  whoever logs in to the admin with the password `admin` is taken to their own
  user form, and every other page stays closed until a new password is saved.
- **Make sure the DocumentRoot points to `krsobjp`** (step 1 of the install):
  `config/local.ini` holds the database password.
- **Keep the passwords of the other connections out of the database**: the
  connections added with Admin > Tools > Import Tables keep their password
  in `krs_databases`, readable by whoever reads that table (a backup, a
  dump). Write there where to find it instead:

  - `env:ERP_DB_PASSWORD`: an environment variable, set for the web server
    (`SetEnv ERP_DB_PASSWORD ...` of Apache, `env[ERP_DB_PASSWORD]` of
    PHP-FPM) and for cron if the scheduler uses the connection;
  - `file:/etc/kiwi/erp_db_password`: the first line of a file outside the
    web root, readable only by the web server's user (and cron's).

  A reference that can't be resolved stops the connection with an error
  naming the variable or the file, never the password. For a vault or a
  decryption, `UtilityDB::setPasswordResolver(function ($row) { ... })`,
  registered before the first connection, gives the password of a
  `krs_databases` row (`null`: the rules above apply). The framework's own
  connection keeps reading `config/local.ini` (or `config.ini`).
- **Failed logins are limited**: after 5 wrong passwords in 15 minutes for the
  same username from the same IP address, that pair can't log in until the
  15 minutes have passed (the table `krs_login_attempts` is created on its own
  on older installations). Both values can be changed in `config/local.ini`
  or from Admin > System > Settings:

  ```ini
  setting.login_max_attempts = 5
  setting.login_lockout_minutes = 15
  ```

  Two wider limits, in the same window, stop attacks that change username or
  IP: 50 failures from one IP on any usernames lock that IP out, 100 failures
  for one username from any IP lock that username out
  (`setting.login_max_attempts_ip`, `setting.login_max_attempts_user`).

- **Audit trail of the admin**: `logs/audit.txt` gets a line for every
  change made in the admin (every POST), for the installs, uninstalls,
  deletions and downloads, and for logins (also failed) and logouts: who,
  from which address, which route. It holds the names of the posted fields
  and the values of identifiers only (selected rows, `*_id`, the module or
  file), never passwords or personal data. Keep `logs/` readable only by
  the web server and the administrators.
- **Keep `setting.error_display = "0"`** (the default): PHP errors go to
  `logs/error.txt` instead of being printed to visitors, with the server's
  paths. Turn it on (in `config/local.ini`) only on a development machine.
- **Serve the admin from a host of its own** (e.g. `admin.example.com`):
  with site and admin on the same host, a script injected in a page of the
  site could use the session of an administrator who opens that page to
  act in the admin. On different hosts the browser keeps them apart. Point
  the new host to the same installation (same DocumentRoot `krsobjp`, with
  its certificate), check that `https://admin.example.com/admin.php` opens,
  then set it in Admin > System > Settings or in `config/local.ini`:

  ```ini
  setting.admin_host = "admin.example.com"
  ```

  From then on the admin answers only on that host (`/admin.php` of the
  site is gone) and the site never answers there; site and admin have
  separate logins. If you lock yourself out (e.g. the new host doesn't
  work yet), remove that line from `config/local.ini`.
- **Behind a reverse proxy or load balancer** (nginx, HAProxy, Cloudflare, a
  cloud load balancer...) K-iwi gets plain http from the proxy's address: list
  the proxy in `setting.trusted_proxies` (IPs or networks, comma-separated,
  also from Admin > System > Settings), so its `X-Forwarded-Proto` and
  `X-Forwarded-For` headers give https (Secure session cookie, HSTS) and the
  real client address (login limits, logs). The headers are believed only
  when the request comes from a listed proxy, and the proxy must overwrite
  them, not pass on the client's own:

  ```ini
  setting.trusted_proxies = "10.0.0.5, 172.16.0.0/12"
  ```

  Doing it in the web server instead works too (Apache `mod_remoteip` and
  `SetEnvIf X-Forwarded-Proto https HTTPS=on`, nginx `set_real_ip_from` and
  `fastcgi_param HTTPS on`): then leave the setting empty.
- **Limit users to some addresses** (Admin > Users > IP access): choose
  "Only the addresses below" and list IP addresses (`203.0.113.10`) or
  networks (`203.0.113.0/24`, `2001:db8::/32`), one per line. The user can
  then log in only from there, a session moved to another address is closed
  at the next page, and their API keys work only from there too (a user
  that cron calls over HTTP must list the server's own address). The command
  line isn't limited. Users without rules work from anywhere. The address
  is the one of the connection, or the real client's behind a proxy listed
  in `setting.trusted_proxies` (see below): the `X-Forwarded-For` of anyone
  else is ignored. A refused login gets the same message as a wrong
  password; `logs/error.txt` says why (`IP access: user #12 refused from
  ...`). The admin form won't save a list that leaves out the address you're
  using for your own account. If you lock yourself out anyway, remove your
  rules from the database:

  ```sql
  DELETE FROM krs_users_ip_rules WHERE USER_ID = (SELECT ID FROM krs_users WHERE USERNAME = 'admin');
  ```

- **Site POST requests carry a CSRF token**: every POST made with the session
  cookie must send back the session's token, or it's refused ("The page has
  expired"). KAJAX and jQuery's `$.ajax` add it on their own (`X-CSRF-Token`
  header), and `kajax.js` adds a `csrf_token` field to the plain HTML forms
  posted to the site (prints opened in a new tab, uploads through an iframe),
  also when the code calls `form.submit()`. A page that doesn't load
  `kajax.js` has to add the field itself, with the value of
  `csrf_token($this->session)`. Calls made with an API key don't need it.

## Trademarks

IBM, IBM i and Db2 are trademarks of International Business Machines
Corporation, registered in many jurisdictions worldwide. MySQL is a
trademark of Oracle Corporation; MariaDB is a trademark of MariaDB plc.
Other names are trademarks of their respective owners. They are used here
only to say which products K-iwi works with: K-iwi is not affiliated with,
sponsored or endorsed by them.

Enjoy!

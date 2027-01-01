# K-iwi 2.0: installation and manual

Updated on 25 December 2026 · [Versione italiana](it_MANUALE.md)

## What K-iwi 2.0 is

K-iwi is a PHP MVC framework for business applications, released by Krisoft under the GNU GPL 3.0. 2.0 is the `main` branch of the `krisoftk/k-iwi` repository (1.x is on the `1.x` branch): it holds everything in 1.x (1.0.0, 1.0.1, 1.1.0, 1.1.1) plus the table schema, the ORM, tables per tenant and the policy on SQL written by hand.

This guide explains in plain words how to install it from scratch and how to use its features. The full reference stays the [`README.md`](../README.md) in the project root; [`ARCHITECTURE.md`](../ARCHITECTURE.md) is the map of the code.

| Folder | What it holds | Public on the web |
| --- | --- | --- |
| `krsobjp/` | Entry points (`index.php` site, `admin.php` admin, `install/`), themes, JavaScript | Yes, the only one |
| `krsobjl/` | Framework libraries: system, database (KPDO, schema, ORM), utilities | No |
| `krsobjm/` | Modules: the framework's (`admin`, `common`, `standard`, `error`, `install`) and yours | No |
| `config/` | `config.ini` (defaults), `local.ini` (settings of the installation), `installed.ini` (address of the installation) | No |
| `tools/` | Command line tools: `cli.php`, `upgrade.php`, `api_key.php`, `check_sql.php` | No |
| `logs/`, `sessions/`, `backup/` | Error log, sessions in files, database backups | No |
| `krsobjd/` | Documentation, this guide included | No |

## Requirements

You need a server with Apache 2.4, PHP 8.0 or later and a MySQL/MariaDB database, or Db2 for i reached through ODBC.

| Component | Requirement | Notes |
| --- | --- | --- |
| Web server | Apache 2.4 or later | PHP as a module (mod_php) or PHP-FPM |
| PHP | 8.0 or later | Developed and tested on PHP 8.4 |
| PHP extensions | `mysqli` for MySQL/MariaDB, `pdo_odbc` for ODBC; `zlib` and `iconv` | `zlib` and `iconv` are needed for ZIP, spreadsheets, PDF and compression |
| Database | MySQL or MariaDB (tested on MariaDB 11.8) | Charset `utf8mb4` |
| Other database | Db2 for i (IBM i 7.1 or later) through ODBC | The ORM writes Db2's SQL; so far it has been tested on an emulation, not on a real IBM i |

The scheduler run from the command line needs PHP's `exec()` enabled (`popen()` on Windows).

## Installing from scratch

This guide uses as its example a **Debian or Ubuntu** server with Apache and MariaDB on the same machine; on other systems the commands change little (for instance the web server's user is `apache` instead of `www-data`). You need a terminal with `sudo` and about twenty minutes. No file of K-iwi has to be edited by hand: everything that's needed is asked by the installer in the browser.

### 1. Install the required programs

```sh
sudo apt update
sudo apt install apache2 libapache2-mod-php php-mysql mariadb-server git unzip
php -v
```

`php -v` must show version 8.0 or later. To use an IBM i database through ODBC you also need `php-odbc` with IBM's ODBC driver.

### 2. Download K-iwi

Put it **outside** Apache's public folder (`/var/www/html`), for instance in `/var/www/k-iwi`. Choose the version on the [Releases](https://github.com/krisoftk/k-iwi/releases) page (for 2.0, the latest `v2.0.0-…`) and use one of the two ways:

- with git (handy for updating later):

  ```sh
  sudo git clone -b v2.0.0-beta.2 https://github.com/krisoftk/k-iwi.git /var/www/k-iwi
  ```

  The "detached HEAD" message is normal: you have downloaded exactly that version. To follow the development of 2.0 leave out `-b` and the version's name (you get `main`).

- with the zip: on the version's page download **Source code (zip)**, then

  ```sh
  sudo unzip k-iwi-2.0.0-beta.2.zip -d /var/www
  sudo mv /var/www/k-iwi-2.0.0-beta.2 /var/www/k-iwi
  ```

### 3. Make four folders writable

The web server must be able to write to `config/` (the settings), `logs/`, `sessions/` and `backup/`:

```sh
cd /var/www/k-iwi
sudo chown -R www-data:www-data config logs sessions backup
sudo chmod -R u+rwX config logs sessions backup
```

During development, if you use the code generator, do the same for `krsobjm/` too.

### 4. Create the database and its user

Open MariaDB's console with `sudo mariadb` and type the lines below, after replacing `a-strong-password` with the password you choose: MariaDB doesn't ask for it, it is the one written in the command. Keep it at hand for the installer.

```sql
CREATE DATABASE kiwi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'kiwi'@'localhost' IDENTIFIED BY 'a-strong-password';
GRANT ALL PRIVILEGES ON kiwi.* TO 'kiwi'@'localhost';
EXIT;
```

The database must be empty. If the user may create databases, you can skip the `CREATE DATABASE` and tick **Create the database if it doesn't exist** in the installer.

### 5. Configure Apache

Create the file `/etc/apache2/sites-available/k-iwi.conf`. The DocumentRoot is `krsobjp/`, the only public folder: configuration, libraries, modules and logs stay outside the site's root.

```apache
<VirtualHost *:80>
    ServerName k-iwi.example.com
    DocumentRoot /var/www/k-iwi/krsobjp
    <Directory /var/www/k-iwi/krsobjp>
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

Replace `k-iwi.example.com` with the name the site will really have. Then turn the site on:

```sh
sudo a2ensite k-iwi
sudo systemctl reload apache2
```

For a test on your own machine, without a registered name, use `ServerName localhost` and turn off Apache's default site with `sudo a2dissite 000-default` (before the reload). For HTTPS, which production needs, the simplest way is Let's Encrypt: `sudo apt install certbot python3-certbot-apache` and then `sudo certbot --apache -d k-iwi.example.com`. Do it **before** opening the installer, so the address the installer records is already the `https://` one.

Put nothing else in `krsobjp/` (backups, exports, copies of the configuration): anyone could download it. With nginx, IIS or PHP's built-in server the protecting `.htaccess` files don't apply, so there the DocumentRoot has to be `krsobjp/`.

### 6. Open the site and complete the installation

Open the site's address in the browser (`https://k-iwi.example.com/`, or `http://localhost/` in the local test). As long as K-iwi isn't installed, every page leads to the installer.

- At the top it checks the server (PHP version, extensions, writable folders). A red line marked **(required)** stops the installation: usually it's a folder of step 3 that isn't writable, or `php-mysql` is missing (install it and reload Apache with `sudo systemctl reload apache2`).
- **Database**: type `MySQL / MariaDB`, server `localhost`, port empty, name `kiwi`, user `kiwi` and the password of step 4.
- **Site**: the name of the application, the default language and whether the links use HTTPS.
- **Administrator**: user name, first and last name, email and a password of at least 8 characters (neither `admin` nor the same as the user name). It's the user you'll log in with.

Press **Install K-iwi**. Before writing anything the installer tries the connection, and it refuses a database that already holds K-iwi tables (to update an installation there is `tools/upgrade.php`). Then it creates the tables, writes `config/local.ini` with the values of the form and `config/installed.ini` with the address of the site. If something fails halfway, it removes the tables it created and nothing is kept: fix the field it points out and try again.

At the end it shows **Installation complete** with the links to the home page and to the admin (`admin.php`): log in with the administrator you have just created. From then on the installer answers 403.

Until the installer has run, whoever opens the site installs K-iwi and chooses the administrator. Run it as soon as the files are on the server, or keep the server unreachable until then.

**Where the settings are.** `config/config.ini` holds the defaults and is versioned: it's never written to. `config/local.ini`, written by the installer and by **System > Settings**, holds the values of this installation, database password included, and is not versioned (`.gitignore`): a key of `local.ini` wins over the same key of `config.ini`. So `git pull` updates the defaults without conflicts with your settings. Every key of `config.ini` can be set in `local.ini` too, also by hand.

**Final checks.** The two pages `https://k-iwi.example.com/` and `https://k-iwi.example.com/admin.php` answer, `logs/error.txt` has no new errors, and `cd /var/www/k-iwi && sudo -u www-data php tools/check_sql.php` ends without errors (exit code 0). The command line tools (`tools/`) are run as the web server's user: `config/local.ini` is readable only by it, and as another user they stop with "can't be read by this user" and exit code 1.

## Upgrading an existing installation

A 1.x database, or one older than 1.0, is upgraded in place with `tools/upgrade.php`, without reinstalling: a report first, the changes only with `--apply`.

```sh
php tools/upgrade.php --database=<name>            # report only
php tools/upgrade.php --database=<name> --apply    # report and upgrade
```

Run it as the web server's user (`sudo -u www-data php tools/upgrade.php …`), the one that can read `config/local.ini`. Try it on a copy first, and take a backup before running it on the real database. On a copy, `--repoint=<original>` is needed: otherwise the rows of `krs_databases` still point to the original and `--apply` refuses to start. For the same reason don't open the site on the copy before `--repoint`: users, sessions and login attempts would be read from and written to the original database.

**From 1.x to 2.0, in this order** (example in `/var/www/k-iwi`, installed with git):

1. Back up the database and the folder.
2. Move into `config/local.ini` the values you changed in `config/config.ini` (at least the `[database]` section with user, password and name; `framework.title_page` too if you use it), then put `config.ini` back as shipped: `sudo git checkout config/config.ini`. The `config.ini` of 2.0 has no database credentials.
3. Get 2.0: `sudo git fetch origin` and then `sudo git checkout v2.0.0-…` (the version from the Releases page; `main` to follow development). If you installed from the zip, unpack the 2.0 one in a new folder and copy `config/local.ini`, `config/installed.ini` or the old `krsobjp/globals.php` and `krsobjp/admin/globals.php`, and your modules.
4. `sudo -u www-data php tools/upgrade.php --database=<name>` for the report, then the same with `--apply`.
5. Delete the two old `globals.php` and, if Apache protected `/admin/`, move that rule to `admin.php`.

In detail, `upgrade.php`:

- writes `config/installed.ini` from the old `krsobjp/globals.php`; the two old `globals.php` files can then be deleted;
- makes `krs_databases.PASSWORD` 255 characters long;
- adds the metadata columns (`REF_TABLE`, `REF_FIELD`, `VALIDATION` in `krs_fields`; `IS_READ_ONLY`, `ALIAS`, `IS_ACTIVE` in `krs_tables` and `krs_databases`; `BASE_VALIDATION` in `krs_types`) and the `DIALECT` column of the connections;
- adds the `krs_users_ip_rules` table for the IP access.

Until you run it, the framework works without those columns.

The admin now lives at `admin.php`: the old `admin/` address sends there. If Apache protected the `/admin/` folder with a password or allowed IPs, move the rule to `admin.php`.

The modules written for 1.x run unchanged. Their SQL written by hand is allowed and written to `logs/error.txt` once per place and request (the default policy `warn`, see [SQL written by hand](#sql-written-by-hand-policy-and-named-queries)); `sql.policy.<module> = "legacy"` in `config/local.ini` keeps it out of the log until the module is moved to the ORM.

**From before 1.0** (0.6 and the versions with the same `krs_` tables), the same command adds the columns, keys and tables of 1.0 and converts the `krs_` tables to `utf8mb4`; with `--all-tables` it converts the modules' tables too. The IDs of users, groups, programs and menus don't change, and the old passwords become bcrypt at the first login. The report lists controllers without a program, programs without a controller, users without a group and incomplete permissions. `--sync-programs=<module>` registers the programs that the module's installer lists and the database lacks.

## The admin

The admin (`admin.php`) manages who gets in and what they see: users, groups with permissions per program, installed modules, languages, themes, settings and tools.

| Menu item | What it's for |
| --- | --- |
| Users | Creates and edits users: name, username, email, password, status, groups, module, language. "IP access" limits the user to some addresses or networks (IPv4 and IPv6) |
| User Groups | For each program, grants the levels **Read** (list, search), **Write** (new, change) and **Delete** |
| Extensions > Modules | Installs and uninstalls modules; installing creates the module's menu items and programs |
| System > Settings | Shows the settings (`config/config.ini` with `config/local.ini` over it) in a form per section, and writes the changes to `config/local.ini`, also with a text editor; before saving it checks the file and tries the connection, and keeps the last 10 copies in `config/backup/` |
| System > Themes | Activates the site's or the admin's theme and shows the missing files |
| System > Languages | Adds and edits languages; the texts travel as a single JSON file to download, translate and upload |
| Tools > Generator | Writes a CRUD module for a registered table |
| Tools > Import Tables | Registers connections to other databases (with their dialect: MySQL or Db2 for i) and their tables |
| Tools > Backup / Restore | Saves and restores the tables of the framework's database |
| Tools > Error Log | Shows `logs/error.txt` |

The usual way to give access to a new feature:

1. install the module from **Extensions > Modules**: its programs and menu items are created;
2. in **User Groups**, grant the group the levels on the new program;
3. in **Users**, put the user in the group.

A group must have at least one level on one program, so on a fresh installation, which has no programs yet, the first group can be created only after installing a module (write one or make it with **Tools > Generator**, see [Writing a module](#writing-a-module)).

Each user sees in the menu, and can open, only what their groups allow, also when typing the address by hand. Every change made in the admin goes to `logs/audit.txt`: who, from which address, which page, never passwords or personal data.

## Writing a module

A module is a folder in `krsobjm/<module>/` with controllers, models, views, languages and an installer; the quickest start is to have the generator write it and then change it.

```
krsobjm/orders/
  controller/orders.php          class ControllerOrdersOrders extends Controller
  model/orders.php               class ModelOrdersOrders extends Model
  view/orders.tpl                plain PHP (or view/themes/<theme>/orders.tpl)
  language/english/orders.php    $_['key'] = 'text';
  installation/install.php       class OrdersInstall extends Install
  sql/                           named queries, only if needed
```

**Routes.** The address `index.php?route=orders/orders/save` runs `ControllerOrdersOrders::save()` in `krsobjm/orders/controller/orders.php`; without a method it runs `index()`. In the controller, `$this->load->model('orders/orders')` loads the model, then available as `$this->model_orders_orders`.

**What's available** in controllers and models: `$this->orm` and `$this->schema` for the database, `$this->request`, `$this->session`, `$this->user`, `$this->language`, `$this->config`, `$this->log`. Values from the database are printed with `esc()`, and with `json_encode()` inside JavaScript.

**Installer.** The class in `installation/install.php` extends `Install` and uses `createModule`, `createTable`, `createProg`, `createMenu`, `insertGroups` to create tables, programs and menu items. **Extensions > Modules** runs it; a module with an installer that isn't installed can't be reached, even if its files are there.

**Permissions.** Access belongs to the controller: any program registered on it counts, and the method decides the level it needs.

| Method | Level needed |
| --- | --- |
| `index` and methods starting with `autocomplete`, `get`, `search`, `list`, `view` | Read |
| Methods starting with `delete` | Delete |
| Every other method | Write |

A controller can state it explicitly; `'login'` opens the method to any logged-in user:

```php
class ControllerOrdersOrders extends Controller {
	const ACCESS = array('export' => 'read', 'ping' => 'login');
}
```

A controller with no program registered at all is refused, except for its `'login'` methods: programs are registered by the installer.

**Database.** A new module reads and writes only with `$this->orm` (next sections). SQL written by hand with KPDO still works, but with the default `warn` policy it ends up in the log; see the section on the policy.

## The schema: tables, columns, connections

`$this->schema` describes every table registered in `krs_tables`, with the structure read from the database the table really lives on; the ORM works only on registered tables.

**Registering a table.** The framework's tables and those created by installers are already registered. The others are registered from **Tools > Import Tables**, which also adds the connection (`krs_databases`) when the table is on another database. Each connection has a dialect: `mysql` for MySQL/MariaDB, `db2i` for Db2 for i.

```php
$t = $this->schema->table('orders');          // null if not registered
$t->getSinglePrimaryKey();                      // the key, null if composite or none
foreach ($t->getFields() as $name => $field) {
	$field->getType(); $field->getLength(); $field->isNullable(); $field->isRequired(); $field->getDefault();
}
```

**Metadata the database doesn't know**, all optional:

| What | How | Effect |
| --- | --- | --- |
| Reference to another table | `setFieldMetadata('orders', 'CUSTOMER_ID', array('ref_table' => 'customers'))` | Used by `parent()` and by `join()` without a condition |
| Validation rules | `setFieldMetadata('orders', 'EMAIL', array('validation' => 'required\|email\|maxlength:100'))` | Checked before every write |
| Rules per type | `setTypeValidation(KPDO::TYPE_INTEGER, 'min:0')` | Apply to every column of that type |
| Alias | `setTableOptions('t_orders', array('alias' => 'orders'))` | The table is found by its second name too |
| Read-only | `setTableOptions('orders', array('read_only' => true))` | The ORM doesn't write to it |
| Turned off | `setTableOptions('orders', array('active' => false))` | The ORM refuses it; also for a connection, with `setDatabaseOptions()` |

The rules are `required`, `email`, `url`, `integer`, `numeric`, `date`, `datetime`, `time`, `min:N`, `max:N`, `minlength:N`, `maxlength:N`, `in:a,b,c`. An empty value passes every rule but `required`. `$t->validate($row, true)` returns the errors without writing anything.

**Passwords of the other connections.** `krs_databases.PASSWORD` can hold `env:VARIABLE_NAME` or `file:/absolute/path` instead of the password, so the password doesn't end up in the database backups.

## The ORM: reading and writing rows

`$this->orm` reads and writes the rows of the registered tables without writing SQL, and produces the right SQL for MySQL/MariaDB or for Db2 for i: the same model works on both. Rows are plain arrays, column => value.

**One table, by key or by condition:**

```php
$orders = $this->orm->table('orders');

$o    = $orders->find($id);                                    // null if not there
$open = $orders->findBy(array('STATUS' => 'open', 'TOTAL >=' => 100), 'DATE DESC', 20, 40);
$n    = $orders->count(array('CUSTOMER_ID' => $customer));
$c    = $orders->parent($o, 'CUSTOMER_ID');                     // the customer's row

try {
	$id = $orders->insert(array('CUSTOMER_ID' => $customer, 'TOTAL' => '99.90'));
	$orders->update($id, array('STATUS' => 'paid'));
	$orders->delete($id);
} catch (OrmValidationException $e) {
	$texts = $e->getMessages($this->language);                 // column => message for the user
}
```

In conditions `null` becomes `IS NULL`, a list becomes `IN`, and an operator can follow the name (`'TOTAL >='`, `'NAME LIKE'`, `'ID NOT IN'`).

**Queries on several tables:**

```php
$rows = $this->orm->query('orders o')
	->select('o.ID', 'o.DATE', 'c.NAME AS CUSTOMER')
	->join('customers c', 'c.ID', 'o.CUSTOMER_ID')     // or ->join('customers c'): uses the reference
	->where('o.STATUS', 'open')
	->where('o.DATE BETWEEN', array($from, $to))
	->whereAny(function ($q) {                         // ( ... OR ... )
		$q->where('c.COUNTRY', 'IT')->where('o.TOTAL >=', 1000);
	})
	->orderBy('o.DATE DESC')
	->forPage($page, 20)
	->get();                                           // also first(), value(), pluck(), exists()

$total = $this->orm->query('orders')->where('STATUS', 'paid')->sum('TOTAL');
```

| What | Methods |
| --- | --- |
| Conditions | `where`, `whereAny`, `whereAll`, `whereNot`, `whereColumn`, `whereExists`, `whereNotExists`; operators `=`, `<>`, `<`, `<=`, `>`, `>=`, `LIKE`, `IN`, `BETWEEN` and their `NOT` forms, plus `CONTAINS`, `STARTS WITH`, `ENDS WITH` |
| A whole condition as text | `where("o.TOTAL > o.PAID OR o.NOTE IS NULL")`, also in `having()` |
| Joins | `join`, `leftJoin` with two columns, a list of pairs, nothing (the registered reference) or a function with the conditions of the `ON` |
| Groups and order | `groupBy`, `having`, `orderBy`, `limit`, `offset`, `forPage`, `distinct` |
| Aggregates | `count`, `sum`, `avg`, `min`, `max` |
| Values from PHP in an expression | `$this->orm->expr('PRICE * ? > MAX_PRICE', $rate)` |
| Changes by condition | `update`, `increment`, `decrement`, `delete`; without conditions they refuse, unless `allRows()` |
| Several rows at once | `table('lines')->insertMany($rows)`: all validated, then all or none |
| Seeing the SQL | `toSql()` |

**Expressions and functions allowed:** `CASE WHEN`, `IF()`, `CAST()`, `UPPER`, `LOWER`, `TRIM`, `CONCAT`, `LENGTH`, `SUBSTR`, `COALESCE`, `IFNULL`, `NULLIF`, `GREATEST`, `LEAST`, `ABS`, `ROUND`, `FLOOR`, `CEIL`, `MOD`, `YEAR`, `MONTH`, `DAY`, `HOUR`, `MINUTE`, `SECOND`, `DATE`, `TODAY()`, `NOW()`, `ADD_DAYS`, `ADD_MONTHS`, `ADD_SECONDS`, `DAYS_BETWEEN`, `SECONDS_BETWEEN`. Each one is written in the SQL of the target database; whatever isn't in the list goes into a named query.

**Transactions:**

```php
$this->orm->transaction('orders', function ($orm) use ($order, $lines) {
	$id = $orm->table('orders')->insert($order);
	// an exception here undoes the insert
});
```

**Rules to remember:**

- every table and column name is checked and every value is bound, never put into the SQL text;
- every row is validated before `insert()` and `update()`, and read-only tables can't be written;
- the ORM doesn't check permissions: the controller does;
- all the tables of a query must be on the same server;
- what is selected is either in `groupBy()` or an aggregate, as Db2 requires.

## The ORM, advanced: queries on queries, union, locks, upsert

A query can be used as a table, as a column, joined with others, copied into another table; rows can be locked inside a transaction and inserted-or-updated in a single statement.

```php
// a query read as a table, and a subquery as a column
$totals = $this->orm->query('lines')->select('ORDER_ID', 'SUM(AMOUNT) AS TOTAL')->groupBy('ORDER_ID');
$this->orm->query('orders o')
	->joinSub($totals, 't', 't.ORDER_ID', 'o.ID')
	->selectSub($this->orm->query('notes n')->select('COUNT(*) AS N')->whereColumn('n.ORDER_ID', 'o.ID'), 'NOTES')
	->select('o.ID', 't.TOTAL')
	->get();
$big = $this->orm->fromSub($totals, 't')->where('t.TOTAL >', 1000)->count();

// union
$this->orm->query('customers c')->select('c.NAME AS NAME')
	->unionAll($this->orm->query('suppliers s')->select('s.NAME'))
	->orderBy('NAME')->get();

// copy: INSERT ... SELECT
$this->orm->query('orders o')->select('o.ID', 'o.TOTAL')->where('o.YEAR', 2020)->insertInto('orders_archive');

// adds the row, or changes it if the primary key is already there
$this->orm->table('stock')->upsert(array('WH' => 'MI', 'ITEM_ID' => $item, 'QTY' => $qty));

// rows locked until the end of the transaction
$this->orm->transaction('stock', function ($orm) use ($item) {
	$row = $orm->query('stock')->where('ITEM_ID', $item)->lockForUpdate()->first();
	// nobody else changes it until the transaction ends
});
```

| Feature | What it does | Limits |
| --- | --- | --- |
| `fromSub`, `joinSub`, `leftJoinSub` | Read the rows of a query as a table | The inner query doesn't see the tables of the outer one; it has an order only with a limit |
| `selectSub` | The value of a query selecting one column | Can use the tables of the outer query |
| `union`, `unionAll` | Add the rows of another query (without or with duplicates) | Same number of columns; order and limit only on the first query |
| `insertInto($table, $columns)` | Copies the rows of the query into a table | No order or limit; the values aren't validated |
| `upsert($row, $update)` | Inserts, or updates by primary key | On MySQL it also fires on other unique keys; on Db2 it's a `MERGE` |
| `lockForUpdate()` | Locks the rows read until the end of the transaction | Rows of tables only, no groups or unions; on Db2 the files must be journaled |

The ODBC driver doesn't do transactions yet: on IBM i the work given to `transaction()` runs without one.

## Tables per tenant

When an application keeps the same tables once for each company, customer or shop, the tables are registered once with `{tenant}` in the name, and the code names the tenant with `forTenant()`.

| Layout | How it's registered | Example |
| --- | --- | --- |
| Tables side by side in one database | `{tenant}` in the table name | `app_{tenant}_items` → `app_1_items`, `app_2_items` |
| One database per tenant (a library on IBM i) | `{tenant}` in the database name of the connection | `shop_{tenant}` → `shop_1`, `shop_2` |

**Tools > Import Tables** takes `{tenant}` (once) in both names. An alias gives the table a name without the placeholder:

```php
$this->schema->setTableOptions('app_{tenant}_items', array('alias' => 'items'));

$orm = $this->orm->forTenant($companyId);            // letters, digits and _, at most 32
$items = $orm->query('items i')
	->join('krs_users u', 'u.ID', 'i.USER_ID')         // a common table: the same for everybody
	->where('i.QTY >', 0)
	->get();
$orm->table('items')->insert($row);                  // into the tenant's table
```

- Without `forTenant()` a table per tenant throws `OrmException`: no query reaches a tenant's data by mistake.
- Common tables and the tenant's tables can be in the same query, if they are on the same server.
- The columns are those of the tenant's table; the metadata (references, validation) are the same for every tenant.
- The code generator doesn't write modules for tables per tenant yet.

## SQL written by hand: policy and named queries

Every SQL statement given directly to KPDO (`prepare()`, `exec()`, `query()`, `createTable()`...) is checked against the file that sends it, and each module follows its policy; the default is `warn`.

| Policy | Effect | When to use it |
| --- | --- | --- |
| `legacy` | Allowed, no trace | Old modules you don't want to touch |
| `warn` (default) | Allowed, written to `logs/error.txt` once per place and request | To find where a module still writes SQL |
| `strict` | Refused with `SqlGuardException` | New modules, or modules already moved to the ORM |

It's set in `config/local.ini` (or in `config/config.ini`, as a default for every installation):

```ini
[sql]
sql.policy = "warn"             ; every module not listed
sql.policy.orders = "strict"    ; one module
sql.policy.old = "legacy"
```

The framework's code (`krsobjl/`, `tools/`, the installer) can always write SQL. The `admin`, `common`, `standard` and `error` modules are always `strict`, whatever the configuration says.

**Named queries.** For what the ORM can't say (a function of one database such as `GROUP_CONCAT`), the SQL is written once per database in a file of the module, `krsobjm/<module>/sql/<name>.php`. It's the only SQL a `strict` module can run.

```php
// krsobjm/orders/sql/sales_by_agent.php
return array(
	'table'  => 'orders',                      // its connection runs the query
	'params' => array('from' => 'DATE', 'agents' => 'INTEGER[]'),
	'mysql'  => "SELECT o.AGENT_ID, GROUP_CONCAT(o.CODE) AS CODES FROM {{orders}} o
	             WHERE o.DATE >= :from AND o.AGENT_ID IN (:agents) GROUP BY o.AGENT_ID",
	'db2i'   => "SELECT o.AGENT_ID, LISTAGG(o.CODE, ',') AS CODES FROM {{orders}} o
	             WHERE o.DATE >= :from AND o.AGENT_ID IN (:agents) GROUP BY o.AGENT_ID",
);

// in the model
$rows = $this->orm->named('orders/sales_by_agent', array('from' => $from, 'agents' => $ids))->get();
```

- `{{name}}` is a registered table, written as the database calls it (also for the tenant of `forTenant()`).
- Every `:name` is declared in `params` with its KPDO type; a type ending in `[]` takes a non-empty list. Values are bound, never pasted into the text.
- No comments in the SQL text. A connection whose dialect has no text refuses the query; on a read-only table only `SELECT` is allowed.
- Methods: `get()`, `first()`, `value()`, `execute()` (rows changed), `toSql()`.

**The check tool.** `php tools/check_sql.php [--strict] [<module> ...]` lists, file by file, the SQL written by hand in the modules: statements given to a connection, connections opened with `mysqli`, `PDO`, `odbc_*`, connections taken from `UtilityDB`. It also checks the files of the named queries. It exits with code 1 when a `strict` module (with `--strict`, any module) has something to fix, so it fits a CI step.

A practical path to move an old module: run `check_sql.php` on it, replace each place with the ORM or a named query, and when the count reaches zero set `sql.policy.<module> = "strict"`.

## The code generator

**Tools > Generator** writes a working CRUD module for a table: a list with search and pagination, an insert and update form, deletion.

1. Register the table from **Tools > Import Tables**; it must have a primary key.
2. Generate the module, picking the table, the fields and the features. Several tables can go into the same module.
3. Install the module from **Extensions > Modules**: its menu items and programs (list and "New ...") are created.
4. In **User Groups**, grant the groups Read, Write and Delete on the new programs.

The generated model goes through the ORM: each value is checked against the column and its validation rules, and the form shows under the field why it was refused. The module gets a language file for each active language, to translate in **System > Languages**.

The generator writes into `krsobjm/<module>/`, so the web server must be able to write there while you use it. It's a development tool: in production keep `krsobjm/` read-only and copy the module in with the rest of the code.

## Command line, API keys and scheduler

**`tools/cli.php`** runs a route of the site from the command line, as an existing user and with their permissions, without a web server:

```sh
php tools/cli.php orders/export/run --user=system year=2026
```

Each `name=value` becomes a GET parameter; the page goes to standard output, errors to standard error and to the log. The exit code is 1 when the route answers with an HTTP error. Run it as the web server's user (`crontab -u www-data -e`).

**API keys.** External systems authenticate with a key instead of a session; the key belongs to a user and has exactly their permissions.

```sh
php tools/api_key.php create <user> [description]    # the key is shown only here
php tools/api_key.php list
php tools/api_key.php revoke <id>
```

The key goes in the `X-API-KEY` header (or the `api_key` POST field); in the URL it's refused with a 401. To expose an API, the controller extends `ApiController` and uses `authorize('POST')` and `respond()`, which answers with the standard JSON `{ result, stato, id, msg }`.

**Scheduler.** It runs the jobs listed in `krs_scheduler`. The recommended way is cron with a "system" user:

```cron
*/5 * * * * php /var/www/k-iwi/tools/cli.php common/scheduler --user=system > /dev/null 2>&1
```

Each job starts as a separate process, and a lock on `logs/scheduler.lock` keeps two runs from overlapping. The scheduler can also be called over HTTP with an API key; with a self-signed certificate it needs `setting.scheduler_ssl_verify = "0"`.

## Settings, themes, languages, libraries, backup

**Settings.** **System > Settings** writes the changed values to `config/local.ini` (never to `config.ini`, see [Installing from scratch](#installing-from-scratch)), rewriting only the changed lines and keeping comments and order. The most useful keys:

| Key | Effect |
| --- | --- |
| `setting.language` | Default language, and fallback for missing texts; the browser's language is never used |
| `database.sql_mode` | MySQL's `sql_mode`; `NO_ENGINE_SUBSTITUTION` for modules written for servers without the strict mode |
| `setting.use_session_db` | Sessions in the database (`1`) or in files |
| `setting.error_display` | Keep it at `0`: errors go to `logs/error.txt`, not to visitors |
| `setting.compression` | Output compression |
| `setting.admin_host` | A host of its own for the admin |
| `setting.trusted_proxies` | Proxies trusted for `X-Forwarded-For` and `X-Forwarded-Proto` |
| `sql.policy`, `sql.policy.<module>` | Policy on SQL written by hand |
| `[help]` | Links of the admin's Help menu |

**Themes.** The site has four themes: `kiwi` (the look of the admin, light and dark), `dashboard`, `dashboard_2.0` and `default`; they're activated from **System > Themes**. In templates, `makePath('css/kiwi.css')` gives the URL of a theme file and `publicPath()` that of a shared file, both with `?v=` so browsers download the new version after an update.

**Languages.** English, Italian and Bulgarian are included. Each user picks their language; users who don't get `setting.language`. For a new language, download the JSON of the default language, translate the texts (not the keys) and upload it.

**PHP libraries** in `krsobjl/misc`, needing only zlib and iconv:

- `KZip` reads and writes ZIP archives with the methods of `ZipArchive`;
- `KReader` reads XLSX, XLS, CSV and the XML spreadsheets written by `KWriter`;
- `KPdf` fills in pre-printed forms: text placed in millimetres over a background image, header and footer, rows split into pages.

**JavaScript.** jQuery 3.7.1 with jQuery Migrate, jQuery UI 1.14.2, DataTables 1.13.11, moment 2.30.1, Bootstrap 3.4.1 with its security fixes. There's no rich-text editor: a module that needs one brings its own.

**Backup / Restore.** **Tools > Backup / Restore** saves the tables of the framework's database (MySQL/MariaDB only) to a `.sql` file written in PHP, with the SHA-256 on its last line, without needing `mysqldump`. Restoring checks the SHA-256 and first makes a full backup automatically. The files are in `backup/` and hold the password hashes too: download the ones you need and delete the others.

## Security and known limits

Before exposing an installation to a network you don't fully control, go through this list.

- [ ] The installer run at once, with a strong administrator password. On installations made before 2.0 with `admin`/`admin`, the password changed (the framework keeps the other pages closed until you do).
- [ ] DocumentRoot on `krsobjp/`, because `config/local.ini` holds the database password.
- [ ] `setting.error_display = "0"`.
- [ ] Passwords of the other connections as `env:` or `file:`, not in the database.
- [ ] The admin on a host of its own (`setting.admin_host`), so a flaw in the site can't use an administrator's session.
- [ ] Behind a proxy, the proxy listed in `setting.trusted_proxies`.
- [ ] The `logs/` folder readable only by the web server and the administrators.

Already on, with no configuration:

- **failed logins limited**: 5 attempts in 15 minutes per username and IP, 50 per IP, 100 per username;
- **CSRF token** on every POST made with the session; KAJAX and `$.ajax` add it on their own;
- **audit trail** of the admin in `logs/audit.txt`;
- **IP access** per user, optional, which applies to their API keys too.

If you lock yourself out with the IP rules, delete your rules from the database:

```sql
DELETE FROM krs_users_ip_rules WHERE USER_ID = (SELECT ID FROM krs_users WHERE USERNAME = 'admin');
```

**Known limits of 2.0:**

- Db2 for i and the ODBC driver (installer included) have not yet been tested on a real IBM i, the SQL of Db2 only on an emulation: the compatibility is the one written, not yet verified. `MERGE`, the lock, pagination, the date functions and `LISTAGG` in named queries in particular still need a test;
- the ODBC driver doesn't do transactions, and on IBM i transactions and `lockForUpdate()` need journaled files;
- Db2 can't describe its tables to K-iwi: the columns come from `krs_fields`;
- `NULL` sorts last on Db2 and first on MySQL, and the ORM doesn't change that;
- the generator doesn't write modules for tables per tenant;
- the check at run time sees only KPDO: connections opened with `mysqli`, `PDO` or `odbc_*` are found only by `tools/check_sql.php`;
- with the `warn` policy the log gets one line per place on every request, so a module with a lot of SQL written by hand makes it grow fast.

## Disclaimer of warranty

K-iwi is provided "as is", without warranty of any kind, express or implied, including, without limitation, the implied warranties of merchantability and fitness for a particular purpose, as set out in sections 15 and 16 of the GNU GPL 3.0. The entire risk as to the quality and performance of the software is with the user.

In particular, the following have been developed but not tested for use in production:

- PHP 8.0 and 8.1 (2.0 is developed and tested on PHP 8.4);
- MySQL 8 (tested on MariaDB 11.8);
- web servers other than Apache 2.4 (nginx, IIS), and HTTPS ended on a proxy or a load balancer in front of the server;
- Db2 for i and the ODBC driver, installer included (the SQL the ORM writes for Db2 has only been tested on an emulation, not on a real IBM i);
- the installer's option that creates the database.

Whoever uses these features, or any other part of K-iwi, in production does so at their own risk, and is responsible for testing them in their own environment beforehand and for keeping backups of their data. To the extent permitted by applicable law, in no event shall Krisoft s.r.l. or the contributors be liable for any damages, whether direct, indirect, incidental or consequential, including loss or corruption of data or loss of business, arising out of the use of or the inability to use K-iwi, even if advised of the possibility of such damages.

## Trademarks

IBM, IBM i and Db2 are trademarks of International Business Machines Corporation, registered in many jurisdictions worldwide. MySQL is a trademark of Oracle Corporation; MariaDB is a trademark of MariaDB plc. Other names are trademarks of their respective owners. They are used here only to say which products K-iwi works with: K-iwi is not affiliated with, sponsored or endorsed by them.

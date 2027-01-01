# K-iwi 2.0: installazione e manuale

Aggiornato al 25 dicembre 2026 · [English version](en_MANUAL.md)

## Cos'è K-iwi 2.0

K-iwi è un framework PHP MVC per applicazioni gestionali, rilasciato da Krisoft con licenza GNU GPL 3.0. La 2.0 è il ramo `main` del repository `krisoftk/k-iwi` (la 1.x è sul ramo `1.x`): contiene tutto quello che c'è nella 1.x (1.0.0, 1.0.1, 1.1.0, 1.1.1) più lo schema delle tabelle, l'ORM, le tabelle per azienda e la policy sull'SQL scritto a mano.

Questa guida spiega in parole semplici come installarla da zero e come usare le funzioni. Il riferimento completo, in inglese, resta il [`README.md`](../README.md) nella radice del progetto; [`ARCHITECTURE.md`](../ARCHITECTURE.md) è la mappa del codice.

| Cartella | Cosa contiene | Pubblica sul web |
| --- | --- | --- |
| `krsobjp/` | Punti d'ingresso (`index.php` sito, `admin.php` amministrazione, `install/`), temi, JavaScript | Sì, è l'unica |
| `krsobjl/` | Librerie del framework: sistema, database (KPDO, schema, ORM), utilità | No |
| `krsobjm/` | Moduli: quelli del framework (`admin`, `common`, `standard`, `error`, `install`) e i tuoi | No |
| `config/` | `config.ini` (valori predefiniti), `local.ini` (impostazioni dell'installazione), `installed.ini` (indirizzo dell'installazione) | No |
| `tools/` | Strumenti da riga di comando: `cli.php`, `upgrade.php`, `api_key.php`, `check_sql.php` | No |
| `logs/`, `sessions/`, `backup/` | Log degli errori, sessioni su file, backup del database | No |
| `krsobjd/` | Documentazione, compresa questa guida | No |

## Requisiti

Serve un server con Apache 2.4, PHP 8.0 o superiore e un database MySQL/MariaDB oppure Db2 for i raggiungibile via ODBC.

| Componente | Requisito | Note |
| --- | --- | --- |
| Web server | Apache 2.4 o superiore | PHP come modulo (mod_php) o PHP-FPM |
| PHP | 8.0 o superiore | Sviluppato e provato su PHP 8.4 |
| Estensioni PHP | `mysqli` per MySQL/MariaDB, `pdo_odbc` per ODBC; `zlib` e `iconv` | `zlib` e `iconv` servono per ZIP, fogli di calcolo, PDF e compressione |
| Database | MySQL o MariaDB (provato su MariaDB 11.8) | Charset `utf8mb4` |
| Database alternativo | Db2 for i (IBM i 7.1 o superiore) via ODBC | L'ORM scrive l'SQL di Db2; le prove finora sono su un'emulazione, non su un IBM i reale |

Lo scheduler lanciato da riga di comando richiede `exec()` abilitata in PHP (`popen()` su Windows).

## Installazione da zero

Questa guida usa come esempio un server **Debian o Ubuntu** con Apache e MariaDB sulla stessa macchina; su altri sistemi i comandi cambiano poco (per esempio l'utente del web server si chiama `apache` invece di `www-data`). Servono un accesso da terminale con `sudo` e una ventina di minuti. Nessun file di K-iwi va modificato a mano: tutto quello che serve lo chiede l'installer nel browser.

### 1. Installa i programmi necessari

```sh
sudo apt update
sudo apt install apache2 libapache2-mod-php php-mysql mariadb-server git unzip
php -v
```

`php -v` deve mostrare la versione 8.0 o superiore. Per usare un database IBM i via ODBC serve anche `php-odbc` con il driver ODBC di IBM.

### 2. Scarica K-iwi

Mettilo **fuori** dalla cartella pubblica di Apache (`/var/www/html`), per esempio in `/var/www/k-iwi`. Scegli la versione dalla pagina [Releases](https://github.com/krisoftk/k-iwi/releases) (per la 2.0, l'ultima `v2.0.0-…`) e usa uno dei due modi:

- con git (comodo per aggiornare in seguito):

  ```sh
  sudo git clone -b v2.0.0-beta.2 https://github.com/krisoftk/k-iwi.git /var/www/k-iwi
  ```

  Il messaggio "detached HEAD" (con git in italiano "Sei nello stato 'HEAD scollegato'") è normale: hai scaricato esattamente quella versione. Per seguire lo sviluppo della 2.0 togli `-b` e il nome della versione (scarichi `main`).

- con lo zip: nella pagina della versione scarica **Source code (zip)**, poi

  ```sh
  sudo unzip k-iwi-2.0.0-beta.2.zip -d /var/www
  sudo mv /var/www/k-iwi-2.0.0-beta.2 /var/www/k-iwi
  ```

### 3. Rendi scrivibili quattro cartelle

Il web server deve poter scrivere in `config/` (impostazioni), `logs/`, `sessions/` e `backup/`:

```sh
cd /var/www/k-iwi
sudo chown -R www-data:www-data config logs sessions backup
sudo chmod -R u+rwX config logs sessions backup
```

In sviluppo, se usi il generatore di codice, fai lo stesso anche su `krsobjm/`.

### 4. Crea il database e il suo utente

Apri la console di MariaDB con `sudo mariadb` e scrivi le righe qui sotto, dopo aver sostituito `una-password-robusta` con la password che scegli: MariaDB non la chiede, è quella scritta nel comando. Tienila da parte, servirà nell'installer.

```sql
CREATE DATABASE kiwi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'kiwi'@'localhost' IDENTIFIED BY 'una-password-robusta';
GRANT ALL PRIVILEGES ON kiwi.* TO 'kiwi'@'localhost';
EXIT;
```

Il database deve essere vuoto. Se l'utente ha il permesso di creare database, puoi saltare il `CREATE DATABASE` e spuntare nell'installer **Create the database if it doesn't exist**.

### 5. Configura Apache

Crea il file `/etc/apache2/sites-available/k-iwi.conf`. La DocumentRoot è `krsobjp/`, l'unica cartella pubblica: configurazione, librerie, moduli e log restano fuori dalla radice del sito.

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

Al posto di `k-iwi.example.com` metti il nome che il sito avrà davvero. Poi attiva il sito:

```sh
sudo a2ensite k-iwi
sudo systemctl reload apache2
```

Per una prova sulla tua macchina, senza un nome registrato, usa `ServerName localhost` e disattiva il sito predefinito di Apache con `sudo a2dissite 000-default` (prima del reload). Per l'HTTPS, che in produzione serve, il modo più semplice è Let's Encrypt: `sudo apt install certbot python3-certbot-apache` e poi `sudo certbot --apache -d k-iwi.example.com`. Fallo **prima** di aprire l'installer, così l'indirizzo che l'installer registra è già quello in `https://`.

Non mettere altro in `krsobjp/` (backup, esportazioni, copie della configurazione): chiunque potrebbe scaricarlo. Con nginx, IIS o il server integrato di PHP i file `.htaccess` di protezione non valgono, quindi lì la DocumentRoot deve essere `krsobjp/`.

### 6. Apri il sito e completa l'installazione

Apri nel browser l'indirizzo del sito (`https://k-iwi.example.com/`, o `http://localhost/` nella prova locale). Finché K-iwi non è installato, ogni pagina porta all'installer, che è in inglese.

- In cima controlla il server (versione di PHP, estensioni, cartelle scrivibili). Una riga rossa con **(required)** blocca l'installazione: di solito è una cartella del passo 3 non scrivibile, oppure manca `php-mysql` (installalo e ricarica Apache con `sudo systemctl reload apache2`).
- **Database**: tipo `MySQL / MariaDB`, server `localhost`, porta vuota, nome `kiwi`, utente `kiwi` e la password del passo 4.
- **Site**: il nome dell'applicazione, la lingua predefinita e se i link usano HTTPS.
- **Administrator**: username, nome e cognome, email e una password di almeno 8 caratteri (né `admin` né uguale allo username). È l'utente con cui entrerai.

Premi **Install K-iwi**. L'installer prova la connessione prima di scrivere qualcosa e rifiuta un database che contiene già tabelle di K-iwi (per aggiornare un'installazione c'è `tools/upgrade.php`). Poi crea le tabelle, scrive `config/local.ini` con i valori del modulo e `config/installed.ini` con l'indirizzo del sito. Se qualcosa va storto a metà, toglie le tabelle che ha creato e non resta niente: correggi il campo segnalato e riprova.

Alla fine compare **Installation complete** con i link alla home e all'amministrazione (`admin.php`): entra con l'amministratore appena creato. Da quel momento l'installer risponde 403.

Finché l'installer non è stato eseguito, chi apre il sito installa K-iwi e sceglie l'amministratore. Eseguilo appena i file sono sul server, oppure tieni il server irraggiungibile fino a quel momento.

**Dove stanno le impostazioni.** `config/config.ini` contiene i valori predefiniti ed è versionato: non viene mai scritto. `config/local.ini`, scritto dall'installer e da **Sistema > Impostazioni**, contiene i valori di questa installazione, password del database compresa, e non è versionato (`.gitignore`): una chiave di `local.ini` vale sopra la stessa chiave di `config.ini`. Così `git pull` aggiorna i valori predefiniti senza conflitti con le tue impostazioni. Ogni chiave di `config.ini` si può mettere anche in `local.ini`, anche a mano.

**Controlli finali.** Le due pagine `https://k-iwi.example.com/` e `https://k-iwi.example.com/admin.php` rispondono, `logs/error.txt` non contiene errori nuovi, e `cd /var/www/k-iwi && sudo -u www-data php tools/check_sql.php` termina senza errori (codice 0). Gli strumenti da riga di comando (`tools/`) vanno lanciati come l'utente del web server: `config/local.ini` è leggibile solo da lui, e con un altro utente si fermano con "can't be read by this user" e codice 1.

## Aggiornare un'installazione esistente

Un database 1.x, o anche precedente alla 1.0, si aggiorna sul posto con `tools/upgrade.php`, senza reinstallare: prima un rapporto, poi le modifiche solo con `--apply`.

```sh
php tools/upgrade.php --database=<nome>            # solo rapporto
php tools/upgrade.php --database=<nome> --apply    # rapporto e aggiornamento
```

Lancialo come l'utente del web server (`sudo -u www-data php tools/upgrade.php …`), che è quello che può leggere `config/local.ini`. Provalo prima su una copia e fai un backup prima di lanciarlo sul database vero. Su una copia serve `--repoint=<originale>`, altrimenti le righe di `krs_databases` puntano ancora all'originale e `--apply` si rifiuta di partire. Per lo stesso motivo non aprire il sito sulla copia prima di `--repoint`: utenti, sessioni e tentativi di login verrebbero letti e scritti nel database originale.

**Da 1.x a 2.0, in ordine** (esempio in `/var/www/k-iwi`, installato con git):

1. Fai un backup del database e della cartella.
2. Sposta in `config/local.ini` i valori che hai cambiato in `config/config.ini` (almeno la sezione `[database]` con utente, password e nome; anche `framework.title_page` se lo usi), poi riporta `config.ini` com'era: `sudo git checkout config/config.ini`. Il `config.ini` della 2.0 non ha le credenziali del database.
3. Scarica la 2.0: `sudo git fetch origin` e poi `sudo git checkout v2.0.0-…` (la versione dalla pagina Releases; `main` per seguire lo sviluppo). Se hai installato con lo zip, scompatta quello della 2.0 in una cartella nuova e copia `config/local.ini`, `config/installed.ini` o i vecchi `krsobjp/globals.php` e `krsobjp/admin/globals.php`, e i tuoi moduli.
4. `sudo -u www-data php tools/upgrade.php --database=<nome>` per il rapporto, poi lo stesso con `--apply`.
5. Cancella i due vecchi `globals.php` e, se Apache proteggeva `/admin/`, sposta la regola su `admin.php`.

In dettaglio, `upgrade.php`:

- scrive `config/installed.ini` dal vecchio `krsobjp/globals.php`; poi i due vecchi `globals.php` si possono cancellare;
- allunga `krs_databases.PASSWORD` a 255 caratteri;
- aggiunge le colonne dei metadati (`REF_TABLE`, `REF_FIELD`, `VALIDATION` in `krs_fields`; `IS_READ_ONLY`, `ALIAS`, `IS_ACTIVE` in `krs_tables` e `krs_databases`; `BASE_VALIDATION` in `krs_types`) e la colonna `DIALECT` delle connessioni;
- aggiunge la tabella `krs_users_ip_rules` per l'accesso per IP.

Finché non lo lanci, il framework funziona lo stesso senza quelle colonne.

L'amministrazione ora sta in `admin.php`: il vecchio indirizzo `admin/` rimanda lì. Se Apache proteggeva la cartella `/admin/` con password o IP consentiti, sposta la regola su `admin.php`.

I moduli scritti per la 1.x funzionano senza modifiche. Il loro SQL scritto a mano è permesso e finisce in `logs/error.txt` una volta per punto e richiesta (policy predefinita `warn`, vedi [SQL scritto a mano](#sql-scritto-a-mano-policy-e-query-con-nome)); `sql.policy.<modulo> = "legacy"` in `config/local.ini` lo tiene fuori dal log finché il modulo non passa all'ORM.

**Da prima della 1.0** (0.6 e versioni con le stesse tabelle `krs_`), lo stesso comando aggiunge colonne, chiavi e tabelle della 1.0 e converte le tabelle `krs_` in `utf8mb4`; con `--all-tables` converte anche quelle dei moduli. Gli ID di utenti, gruppi, programmi e menu non cambiano, e le vecchie password diventano bcrypt al primo accesso. Il rapporto segnala controller senza programma, programmi senza controller, utenti senza gruppo e permessi incompleti. `--sync-programs=<modulo>` registra i programmi che l'installer del modulo elenca e il database non ha.

## L'amministrazione

L'amministrazione (`admin.php`) gestisce chi entra e cosa vede: utenti, gruppi con i permessi per programma, moduli installati, lingue, temi, impostazioni e strumenti.

| Voce di menu | A cosa serve |
| --- | --- |
| Utenti | Crea e modifica gli utenti: nome, username, email, password, stato, gruppi, modulo, lingua. "Accesso IP" limita l'utente a indirizzi o reti (IPv4 e IPv6) |
| Gruppi utente | Per ogni programma assegna i livelli **Lettura** (elenco, ricerca), **Scrittura** (nuovo, modifica) e **Cancellazione** |
| Estensioni > Moduli | Installa e disinstalla i moduli; l'installazione crea le voci di menu e i programmi del modulo |
| Sistema > Impostazioni | Mostra le impostazioni (`config/config.ini` con sopra `config/local.ini`) in un modulo per sezione e scrive le modifiche in `config/local.ini`, anche con un editor di testo; prima di salvare controlla il file e prova la connessione, e tiene le ultime 10 copie in `config/backup/` |
| Sistema > Temi | Attiva il tema del sito o dell'admin e segnala i file che mancano |
| Sistema > Lingue | Aggiunge e modifica le lingue; i testi viaggiano come un unico file JSON da scaricare, tradurre e ricaricare |
| Strumenti > Generatore | Scrive un modulo CRUD per una tabella registrata |
| Strumenti > Importa Tabelle | Registra connessioni ad altri database (con il dialetto: MySQL o Db2 for i) e le loro tabelle |
| Strumenti > Backup / Ripristino | Salva e ripristina le tabelle del database del framework |
| Strumenti > Log errori | Mostra `logs/error.txt` |

Il flusso tipico per dare accesso a una nuova funzione:

1. installa il modulo da **Estensioni > Moduli**: nascono programmi e voci di menu;
2. in **Gruppi utente** assegna al gruppo i livelli sul nuovo programma;
3. in **Utenti** metti l'utente nel gruppo.

Un gruppo deve avere almeno un livello su un programma: su un'installazione nuova, che non ha ancora programmi, il primo gruppo si crea solo dopo aver installato un modulo (scritto a mano o fatto con **Strumenti > Generatore**, vedi [Scrivere un modulo](#scrivere-un-modulo)).

Ogni utente vede nel menu, e può aprire, solo quello che i suoi gruppi permettono, anche se scrive l'indirizzo a mano. Ogni modifica fatta nell'admin finisce in `logs/audit.txt`: chi, da quale indirizzo, quale pagina, mai password o dati personali.

## Scrivere un modulo

Un modulo è una cartella in `krsobjm/<modulo>/` con controller, model, viste, lingue e un installer; il modo più rapido per partire è farlo scrivere dal generatore e poi modificarlo.

```
krsobjm/ordini/
  controller/ordini.php          class ControllerOrdiniOrdini extends Controller
  model/ordini.php               class ModelOrdiniOrdini extends Model
  view/ordini.tpl                PHP semplice (o view/themes/<tema>/ordini.tpl)
  language/italian/ordini.php    $_['chiave'] = 'testo';
  installation/install.php       class OrdiniInstall extends Install
  sql/                           query con nome, solo se servono
```

**Rotte.** L'indirizzo `index.php?route=ordini/ordini/salva` esegue `ControllerOrdiniOrdini::salva()` nel file `krsobjm/ordini/controller/ordini.php`; senza metodo esegue `index()`. Nel controller `$this->load->model('ordini/ordini')` carica il model, poi disponibile come `$this->model_ordini_ordini`.

**Cosa c'è a disposizione** in controller e model: `$this->orm` e `$this->schema` per il database, `$this->request`, `$this->session`, `$this->user`, `$this->language`, `$this->config`, `$this->log`. I valori dal database vanno stampati con `esc()`, e con `json_encode()` dentro JavaScript.

**Installer.** La classe in `installation/install.php` estende `Install` e usa `createModule`, `createTable`, `createProg`, `createMenu`, `insertGroups` per creare tabelle, programmi e voci di menu. Lo esegue **Estensioni > Moduli**; un modulo con installer ma non installato non è raggiungibile, anche se i file ci sono.

**Permessi.** L'accesso appartiene al controller: conta qualunque programma registrato su di esso, e il metodo decide il livello richiesto.

| Metodo | Livello richiesto |
| --- | --- |
| `index` e metodi che iniziano con `autocomplete`, `get`, `search`, `list`, `view` | Lettura |
| Metodi che iniziano con `delete` | Cancellazione |
| Tutti gli altri | Scrittura |

Un controller può dichiararlo esplicitamente; `'login'` apre il metodo a qualunque utente collegato:

```php
class ControllerOrdiniOrdini extends Controller {
	const ACCESS = array('export' => 'read', 'ping' => 'login');
}
```

Un controller senza alcun programma registrato è rifiutato, salvo i metodi `'login'`: i programmi si registrano nell'installer.

**Database.** Un modulo nuovo legge e scrive solo con `$this->orm` (sezioni seguenti). L'SQL scritto a mano con KPDO funziona ancora, ma con la policy predefinita `warn` finisce nel log; vedi la sezione sulla policy.

## Lo schema: tabelle, colonne, connessioni

`$this->schema` descrive ogni tabella registrata in `krs_tables`, con la struttura letta dal database su cui la tabella sta davvero; l'ORM lavora solo su tabelle registrate.

**Registrare una tabella.** Le tabelle del framework e quelle create dagli installer sono già registrate. Le altre si registrano da **Strumenti > Importa Tabelle**, che aggiunge anche la connessione (`krs_databases`) quando la tabella sta su un altro database. Ogni connessione ha un dialetto: `mysql` per MySQL/MariaDB, `db2i` per Db2 for i.

```php
$t = $this->schema->table('ordini');          // null se non registrata
$t->getSinglePrimaryKey();                      // la chiave, null se composta o assente
foreach ($t->getFields() as $nome => $campo) {
	$campo->getType(); $campo->getLength(); $campo->isNullable(); $campo->isRequired(); $campo->getDefault();
}
```

**Metadati che il database non conosce**, tutti facoltativi:

| Cosa | Come | Effetto |
| --- | --- | --- |
| Riferimento a un'altra tabella | `setFieldMetadata('ordini', 'CLIENTE_ID', array('ref_table' => 'clienti'))` | `parent()` e `join()` senza condizione la usano |
| Regole di validazione | `setFieldMetadata('ordini', 'EMAIL', array('validation' => 'required\|email\|maxlength:100'))` | Controllate prima di ogni scrittura |
| Regole per tipo | `setTypeValidation(KPDO::TYPE_INTEGER, 'min:0')` | Valgono per ogni colonna di quel tipo |
| Alias | `setTableOptions('t_ordini', array('alias' => 'ordini'))` | La tabella si trova anche con il secondo nome |
| Sola lettura | `setTableOptions('ordini', array('read_only' => true))` | L'ORM non ci scrive |
| Disattivata | `setTableOptions('ordini', array('active' => false))` | L'ORM la rifiuta; vale anche per una connessione con `setDatabaseOptions()` |

Le regole disponibili sono `required`, `email`, `url`, `integer`, `numeric`, `date`, `datetime`, `time`, `min:N`, `max:N`, `minlength:N`, `maxlength:N`, `in:a,b,c`. Un valore vuoto passa tutte le regole tranne `required`. `$t->validate($riga, true)` restituisce gli errori senza scrivere nulla.

**Password delle altre connessioni.** In `krs_databases.PASSWORD` si può scrivere `env:NOME_VARIABILE` o `file:/percorso/assoluto` invece della password, così la password non finisce nei backup del database.

## L'ORM: leggere e scrivere righe

`$this->orm` legge e scrive le righe delle tabelle registrate senza scrivere SQL, e produce l'SQL giusto per MySQL/MariaDB o per Db2 for i: lo stesso model funziona su entrambi. Le righe sono semplici array colonna => valore.

**Una tabella, per chiave o per condizione:**

```php
$ordini = $this->orm->table('ordini');

$o      = $ordini->find($id);                                  // null se non c'è
$aperti = $ordini->findBy(array('STATO' => 'aperto', 'TOTALE >=' => 100), 'DATA DESC', 20, 40);
$n      = $ordini->count(array('CLIENTE_ID' => $cliente));
$cli    = $ordini->parent($o, 'CLIENTE_ID');                    // la riga del cliente

try {
	$id = $ordini->insert(array('CLIENTE_ID' => $cliente, 'TOTALE' => '99.90'));
	$ordini->update($id, array('STATO' => 'pagato'));
	$ordini->delete($id);
} catch (OrmValidationException $e) {
	$testi = $e->getMessages($this->language);                 // colonna => messaggio per l'utente
}
```

Nelle condizioni `null` diventa `IS NULL`, una lista diventa `IN`, e dopo il nome può seguire un operatore (`'TOTALE >='`, `'NOME LIKE'`, `'ID NOT IN'`).

**Query su più tabelle:**

```php
$righe = $this->orm->query('ordini o')
	->select('o.ID', 'o.DATA', 'c.NOME AS CLIENTE')
	->join('clienti c', 'c.ID', 'o.CLIENTE_ID')         // o ->join('clienti c'): usa il riferimento
	->where('o.STATO', 'aperto')
	->where('o.DATA BETWEEN', array($da, $a))
	->whereAny(function ($q) {                           // ( ... OR ... )
		$q->where('c.NAZIONE', 'IT')->where('o.TOTALE >=', 1000);
	})
	->orderBy('o.DATA DESC')
	->forPage($pagina, 20)
	->get();                                             // anche first(), value(), pluck(), exists()

$totale = $this->orm->query('ordini')->where('STATO', 'pagato')->sum('TOTALE');
```

| Cosa | Metodi |
| --- | --- |
| Condizioni | `where`, `whereAny`, `whereAll`, `whereNot`, `whereColumn`, `whereExists`, `whereNotExists`; operatori `=`, `<>`, `<`, `<=`, `>`, `>=`, `LIKE`, `IN`, `BETWEEN` e le forme `NOT`, più `CONTAINS`, `STARTS WITH`, `ENDS WITH` |
| Condizione intera in testo | `where("o.TOTALE > o.PAGATO OR o.NOTA IS NULL")`, anche in `having()` |
| Join | `join`, `leftJoin` con due colonne, una lista di coppie, niente (riferimento registrato) o una funzione con le condizioni dell'`ON` |
| Gruppi e ordine | `groupBy`, `having`, `orderBy`, `limit`, `offset`, `forPage`, `distinct` |
| Aggregati | `count`, `sum`, `avg`, `min`, `max` |
| Valori da PHP in un'espressione | `$this->orm->expr('PREZZO * ? > MAX', $cambio)` |
| Modifiche per condizione | `update`, `increment`, `decrement`, `delete`; senza condizioni rifiutano, salvo `allRows()` |
| Più righe insieme | `table('righe')->insertMany($righe)`: tutte validate, poi tutte o nessuna |
| Vedere l'SQL | `toSql()` |

**Espressioni e funzioni ammesse:** `CASE WHEN`, `IF()`, `CAST()`, `UPPER`, `LOWER`, `TRIM`, `CONCAT`, `LENGTH`, `SUBSTR`, `COALESCE`, `IFNULL`, `NULLIF`, `GREATEST`, `LEAST`, `ABS`, `ROUND`, `FLOOR`, `CEIL`, `MOD`, `YEAR`, `MONTH`, `DAY`, `HOUR`, `MINUTE`, `SECOND`, `DATE`, `TODAY()`, `NOW()`, `ADD_DAYS`, `ADD_MONTHS`, `ADD_SECONDS`, `DAYS_BETWEEN`, `SECONDS_BETWEEN`. Ognuna viene scritta nell'SQL del database di destinazione; quello che non è nell'elenco va in una query con nome.

**Transazioni:**

```php
$this->orm->transaction('ordini', function ($orm) use ($ordine, $righe) {
	$id = $orm->table('ordini')->insert($ordine);
	// un'eccezione qui annulla l'insert
});
```

**Regole da ricordare:**

- ogni nome di tabella e colonna è controllato e ogni valore è legato, mai inserito nel testo SQL;
- ogni riga è validata prima di `insert()` e `update()`, e le tabelle in sola lettura non si scrivono;
- l'ORM non controlla i permessi: lo fa il controller;
- tutte le tabelle di una query devono stare sullo stesso server;
- quello che si seleziona sta in `groupBy()` o è un aggregato, come richiede Db2.

## L'ORM avanzato: query su query, union, lock, upsert

Una query può essere usata come tabella, come colonna, unita ad altre, copiata in un'altra tabella; le righe si possono bloccare dentro una transazione e inserire-o-aggiornare in un solo comando.

```php
// una query letta come tabella, e una sottoquery come colonna
$totali = $this->orm->query('righe')->select('ORDINE_ID', 'SUM(IMPORTO) AS TOTALE')->groupBy('ORDINE_ID');
$this->orm->query('ordini o')
	->joinSub($totali, 't', 't.ORDINE_ID', 'o.ID')
	->selectSub($this->orm->query('note n')->select('COUNT(*) AS N')->whereColumn('n.ORDINE_ID', 'o.ID'), 'NOTE')
	->select('o.ID', 't.TOTALE')
	->get();
$grandi = $this->orm->fromSub($totali, 't')->where('t.TOTALE >', 1000)->count();

// union
$this->orm->query('clienti c')->select('c.NOME AS NOME')
	->unionAll($this->orm->query('fornitori f')->select('f.NOME'))
	->orderBy('NOME')->get();

// copia: INSERT ... SELECT
$this->orm->query('ordini o')->select('o.ID', 'o.TOTALE')->where('o.ANNO', 2020)->insertInto('ordini_archivio');

// inserisce la riga, o la aggiorna se la chiave primaria esiste già
$this->orm->table('giacenze')->upsert(array('MAGAZZINO' => 'MI', 'ARTICOLO_ID' => $art, 'QTA' => $qta));

// blocco delle righe fino alla fine della transazione
$this->orm->transaction('giacenze', function ($orm) use ($art) {
	$riga = $orm->query('giacenze')->where('ARTICOLO_ID', $art)->lockForUpdate()->first();
	// nessun altro la modifica finché la transazione non finisce
});
```

| Funzione | Cosa fa | Limiti |
| --- | --- | --- |
| `fromSub`, `joinSub`, `leftJoinSub` | Leggono le righe di una query come tabella | La query interna non vede le tabelle di quella esterna; ha un ordine solo con un limite |
| `selectSub` | Il valore di una query che seleziona una colonna | Può usare le tabelle della query esterna |
| `union`, `unionAll` | Aggiunge le righe di un'altra query (senza o con i doppioni) | Stesso numero di colonne; ordine e limite solo sulla prima query |
| `insertInto($tabella, $colonne)` | Copia le righe della query in una tabella | Nessun ordine o limite; i valori non vengono validati |
| `upsert($riga, $aggiorna)` | Inserisce o aggiorna per chiave primaria | Su MySQL scatta anche su altre chiavi uniche; su Db2 è un `MERGE` |
| `lockForUpdate()` | Blocca le righe lette fino alla fine della transazione | Solo righe di tabelle, niente gruppi o union; su Db2 i file devono essere sotto journal |

Il driver ODBC non gestisce ancora le transazioni: su IBM i il lavoro passato a `transaction()` gira senza transazione.

## Tabelle per azienda (tenant)

Quando un'applicazione tiene le stesse tabelle una volta per ogni azienda, cliente o negozio, le tabelle si registrano una volta sola con `{tenant}` nel nome, e il codice indica l'azienda con `forTenant()`.

| Organizzazione | Come si registra | Esempio |
| --- | --- | --- |
| Tabelle affiancate nello stesso database | `{tenant}` nel nome della tabella | `app_{tenant}_items` → `app_1_items`, `app_2_items` |
| Un database per azienda (una libreria su IBM i) | `{tenant}` nel nome del database della connessione | `shop_{tenant}` → `shop_1`, `shop_2` |

**Strumenti > Importa Tabelle** accetta `{tenant}` (una volta) in entrambi i nomi. Un alias dà alla tabella un nome senza segnaposto:

```php
$this->schema->setTableOptions('app_{tenant}_items', array('alias' => 'items'));

$orm = $this->orm->forTenant($aziendaId);            // lettere, cifre e _, al massimo 32
$articoli = $orm->query('items i')
	->join('krs_users u', 'u.ID', 'i.USER_ID')         // tabella comune: uguale per tutti
	->where('i.QTY >', 0)
	->get();
$orm->table('items')->insert($riga);                 // nella tabella dell'azienda
```

- Senza `forTenant()` una tabella per azienda lancia `OrmException`: nessuna query raggiunge per sbaglio i dati di un'azienda.
- Tabelle comuni e tabelle dell'azienda stanno nella stessa query, se sono sullo stesso server.
- Le colonne sono quelle della tabella dell'azienda; i metadati (riferimenti, validazione) valgono per tutte.
- Il generatore di codice non scrive ancora moduli per tabelle per azienda.

## SQL scritto a mano: policy e query con nome

Ogni istruzione SQL passata direttamente a KPDO (`prepare()`, `exec()`, `query()`, `createTable()`...) viene controllata in base al file che la invia, e ogni modulo segue la sua policy; quella predefinita è `warn`.

| Policy | Effetto | Quando usarla |
| --- | --- | --- |
| `legacy` | Permesso, senza traccia | Moduli vecchi che non vuoi toccare |
| `warn` (predefinita) | Permesso, scritto in `logs/error.txt` una volta per punto e per richiesta | Per scoprire dove un modulo scrive ancora SQL |
| `strict` | Rifiutato con `SqlGuardException` | Moduli nuovi o già portati sull'ORM |

Si imposta in `config/local.ini` (oppure in `config/config.ini`, come valore predefinito per tutte le installazioni):

```ini
[sql]
sql.policy = "warn"             ; tutti i moduli non elencati
sql.policy.ordini = "strict"    ; un modulo
sql.policy.vecchio = "legacy"
```

Il codice del framework (`krsobjl/`, `tools/`, l'installer) può sempre scrivere SQL. I moduli `admin`, `common`, `standard` ed `error` sono sempre `strict`, qualunque cosa dica la configurazione.

**Query con nome.** Per quello che l'ORM non sa esprimere (una funzione di un solo database come `GROUP_CONCAT`), l'SQL si scrive una volta per database in un file del modulo, `krsobjm/<modulo>/sql/<nome>.php`. È l'unico SQL che un modulo `strict` può eseguire.

```php
// krsobjm/ordini/sql/vendite_per_agente.php
return array(
	'table'  => 'ordini',                      // la sua connessione esegue la query
	'params' => array('da' => 'DATE', 'agenti' => 'INTEGER[]'),
	'mysql'  => "SELECT o.AGENTE_ID, GROUP_CONCAT(o.CODICE) AS CODICI FROM {{ordini}} o
	             WHERE o.DATA >= :da AND o.AGENTE_ID IN (:agenti) GROUP BY o.AGENTE_ID",
	'db2i'   => "SELECT o.AGENTE_ID, LISTAGG(o.CODICE, ',') AS CODICI FROM {{ordini}} o
	             WHERE o.DATA >= :da AND o.AGENTE_ID IN (:agenti) GROUP BY o.AGENTE_ID",
);

// nel model
$righe = $this->orm->named('ordini/vendite_per_agente', array('da' => $da, 'agenti' => $ids))->get();
```

- `{{nome}}` è una tabella registrata, scritta come la chiama il database (anche per l'azienda di `forTenant()`).
- Ogni `:nome` è dichiarato in `params` con il suo tipo KPDO; un tipo che finisce in `[]` accetta una lista non vuota. I valori sono legati, mai incollati nel testo.
- Niente commenti nel testo SQL. Una connessione il cui dialetto non ha testo rifiuta la query; su una tabella in sola lettura sono ammessi solo `SELECT`.
- Metodi: `get()`, `first()`, `value()`, `execute()` (righe modificate), `toSql()`.

**Lo strumento di controllo.** `php tools/check_sql.php [--strict] [<modulo> ...]` elenca, file per file, l'SQL scritto a mano nei moduli: istruzioni passate a una connessione, connessioni aperte con `mysqli`, `PDO`, `odbc_*`, connessioni prese con `UtilityDB`. Controlla anche i file delle query con nome. Termina con codice 1 se un modulo `strict` (con `--strict`, qualunque modulo) ha qualcosa da sistemare, quindi si può mettere in un passo di CI.

Un percorso pratico per portare un modulo vecchio: lancia `check_sql.php` sul modulo, sostituisci ogni punto con l'ORM o con una query con nome, e quando il conteggio arriva a zero imposta `sql.policy.<modulo> = "strict"`.

## Il generatore di codice

**Strumenti > Generatore** scrive un modulo CRUD funzionante per una tabella: elenco con ricerca e paginazione, modulo di inserimento e modifica, cancellazione.

1. Registra la tabella da **Strumenti > Importa Tabelle**; deve avere una chiave primaria.
2. Genera il modulo scegliendo tabella, campi e funzioni. Più tabelle possono finire nello stesso modulo.
3. Installa il modulo da **Estensioni > Moduli**: nascono le voci di menu e i programmi (elenco e "Nuovo ...").
4. In **Gruppi utente** dai ai gruppi i livelli Lettura, Scrittura e Cancellazione sui nuovi programmi.

Il model generato passa dall'ORM: ogni valore viene controllato rispetto alla colonna e alle regole di validazione, e il modulo mostra sotto il campo il motivo del rifiuto. Il modulo nasce con un file di lingua per ogni lingua attiva, da tradurre in **Sistema > Lingue**.

Il generatore scrive in `krsobjm/<modulo>/`, quindi il web server deve poterci scrivere mentre lo usi. È uno strumento di sviluppo: in produzione tieni `krsobjm/` in sola lettura e copia il modulo con il resto del codice.

## Riga di comando, API key e scheduler

**`tools/cli.php`** esegue una rotta del sito da riga di comando, come un utente esistente e con i suoi permessi, senza web server:

```sh
php tools/cli.php ordini/export/run --user=system anno=2026
```

Ogni `nome=valore` diventa un parametro GET; la pagina va sullo standard output, gli errori sullo standard error e nel log. Il codice d'uscita è 1 se la rotta risponde con un errore HTTP. Lancialo come l'utente del web server (`crontab -u www-data -e`).

**API key.** I sistemi esterni si autenticano con una chiave invece che con la sessione; la chiave appartiene a un utente e ne ha esattamente i permessi.

```sh
php tools/api_key.php create <utente> [descrizione]    # la chiave si vede solo qui
php tools/api_key.php list
php tools/api_key.php revoke <id>
```

La chiave va nell'intestazione `X-API-KEY` (o nel campo POST `api_key`); nell'URL viene rifiutata con 401. Per esporre un'API, il controller estende `ApiController` e usa `authorize('POST')` e `respond()`, che risponde con il JSON standard `{ result, stato, id, msg }`.

**Scheduler.** Esegue i lavori elencati in `krs_scheduler`. Il modo consigliato è cron con un utente "system":

```cron
*/5 * * * * php /var/www/k-iwi/tools/cli.php common/scheduler --user=system > /dev/null 2>&1
```

Ogni lavoro parte come un processo separato, e un lock su `logs/scheduler.lock` impedisce due esecuzioni contemporanee. Lo scheduler si può chiamare anche via HTTP con una API key; con un certificato autofirmato serve `setting.scheduler_ssl_verify = "0"`.

## Impostazioni, temi, lingue, librerie, backup

**Impostazioni.** **Sistema > Impostazioni** scrive i valori cambiati in `config/local.ini` (mai in `config.ini`, vedi [Installazione da zero](#installazione-da-zero)), riscrivendo solo le righe cambiate e lasciando commenti e ordine. Le chiavi più utili:

| Chiave | Effetto |
| --- | --- |
| `setting.language` | Lingua predefinita, e ripiego per i testi mancanti; la lingua del browser non viene mai usata |
| `database.sql_mode` | `sql_mode` di MySQL; `NO_ENGINE_SUBSTITUTION` per moduli scritti per server senza modalità strict |
| `setting.use_session_db` | Sessioni nel database (`1`) o su file |
| `setting.error_display` | Tienilo a `0`: gli errori vanno in `logs/error.txt`, non ai visitatori |
| `setting.compression` | Compressione dell'output |
| `setting.admin_host` | Host dedicato all'amministrazione |
| `setting.trusted_proxies` | Proxy di cui fidarsi per `X-Forwarded-For` e `X-Forwarded-Proto` |
| `sql.policy`, `sql.policy.<modulo>` | Policy sull'SQL scritto a mano |
| `[help]` | Link del menu Aiuto dell'admin |

**Temi.** Il sito ha quattro temi: `kiwi` (lo stesso aspetto dell'admin, chiaro e scuro), `dashboard`, `dashboard_2.0` e `default`; si attivano da **Sistema > Temi**. Nei template `makePath('css/kiwi.css')` dà l'URL di un file del tema e `publicPath()` quello di un file comune, entrambi con `?v=` così i browser scaricano la versione nuova dopo un aggiornamento.

**Lingue.** Inclusi italiano, inglese e bulgaro. Ogni utente sceglie la sua lingua; chi non la sceglie riceve `setting.language`. Per una lingua nuova si scarica il JSON della lingua predefinita, si traducono i testi (non le chiavi) e lo si ricarica.

**Librerie PHP** in `krsobjl/misc`, solo con zlib e iconv:

- `KZip` legge e scrive ZIP con gli stessi metodi di `ZipArchive`;
- `KReader` legge XLSX, XLS, CSV e i fogli XML scritti da `KWriter`;
- `KPdf` compila moduli prestampati: testo in millimetri su un'immagine di sfondo, intestazione e piè di pagina, righe divise in pagine.

**JavaScript.** jQuery 3.7.1 con jQuery Migrate, jQuery UI 1.14.2, DataTables 1.13.11, moment 2.30.1, Bootstrap 3.4.1 con le correzioni di sicurezza. Non c'è un editor di testo ricco: un modulo che ne ha bisogno porta il suo.

**Backup / Ripristino.** **Strumenti > Backup / Ripristino** salva le tabelle del database del framework (solo MySQL/MariaDB) in un file `.sql` scritto in PHP, con lo SHA-256 nell'ultima riga, senza bisogno di `mysqldump`. Il ripristino controlla lo SHA-256 e fa prima un backup completo automatico. I file stanno in `backup/` e contengono anche gli hash delle password: scarica quelli che servono e cancella gli altri.

## Sicurezza e limiti noti

Prima di esporre un'installazione su una rete che non controlli del tutto, completa questa lista.

- [ ] Installer eseguito subito, con una password robusta per l'amministratore. Sulle installazioni fatte prima della 2.0 con `admin`/`admin`, password cambiata (il framework blocca le altre pagine finché non lo fai).
- [ ] DocumentRoot su `krsobjp/`, perché `config/local.ini` contiene la password del database.
- [ ] `setting.error_display = "0"`.
- [ ] Password delle altre connessioni come `env:` o `file:`, non nel database.
- [ ] Amministrazione su un host dedicato (`setting.admin_host`), così un errore nel sito non può usare la sessione di un amministratore.
- [ ] Dietro un proxy, il proxy elencato in `setting.trusted_proxies`.
- [ ] Cartella `logs/` leggibile solo dal web server e dagli amministratori.

Già attivi senza configurazione:

- **accessi falliti limitati**: 5 tentativi in 15 minuti per username e IP, 50 per IP, 100 per username;
- **token CSRF** su ogni POST fatto con la sessione; KAJAX e `$.ajax` lo aggiungono da soli;
- **audit** dell'admin in `logs/audit.txt`;
- **accesso per IP** facoltativo per utente, che vale anche per le sue API key.

Se ti chiudi fuori con le regole IP, cancella le tue regole dal database:

```sql
DELETE FROM krs_users_ip_rules WHERE USER_ID = (SELECT ID FROM krs_users WHERE USERNAME = 'admin');
```

**Limiti noti della 2.0:**

- Db2 for i e il driver ODBC (installer compreso) non sono ancora stati provati su un IBM i reale, l'SQL di Db2 solo su un'emulazione: la compatibilità è quella scritta, non ancora verificata. In particolare vanno provati `MERGE`, il lock, la paginazione, le funzioni sulle date e `LISTAGG` nelle query con nome;
- il driver ODBC non gestisce le transazioni, e su IBM i transazioni e `lockForUpdate()` richiedono file sotto journal;
- Db2 non descrive le sue tabelle a K-iwi: le colonne vengono da `krs_fields`;
- `NULL` viene ordinato in fondo su Db2 e in cima su MySQL, e l'ORM non lo uniforma;
- il generatore non scrive moduli per tabelle per azienda;
- il controllo a runtime vede solo KPDO: connessioni aperte con `mysqli`, `PDO` o `odbc_*` le trova solo `tools/check_sql.php`;
- con la policy `warn` il log riceve una riga per punto a ogni richiesta, quindi un modulo con molto SQL scritto a mano lo fa crescere in fretta.

## Esclusione di garanzia

K-iwi è fornito "così com'è", senza garanzie di alcun tipo, esplicite o implicite, comprese, a titolo esemplificativo, le garanzie implicite di commerciabilità e di idoneità a uno scopo particolare, come previsto dalle sezioni 15 e 16 della GNU GPL 3.0 (il testo inglese della licenza, in `license.txt`, è quello che fa fede). L'intero rischio relativo alla qualità e al funzionamento del software è a carico dell'utente.

In particolare, le seguenti funzioni sono state sviluppate ma non collaudate per l'uso in produzione:

- PHP 8.0 e 8.1 (la 2.0 è sviluppata e provata su PHP 8.4);
- MySQL 8 (provato su MariaDB 11.8);
- server web diversi da Apache 2.4 (nginx, IIS) e HTTPS terminato su un proxy o un bilanciatore davanti al server;
- Db2 for i e il driver ODBC, installer compreso (l'SQL che l'ORM scrive per Db2 è stato provato solo su un'emulazione, non su un IBM i reale);
- l'opzione dell'installer che crea il database.

Chi utilizza queste funzioni, o qualsiasi altra parte di K-iwi, in produzione lo fa a proprio rischio, ed è tenuto a collaudarle prima nel proprio ambiente e a conservare copie di backup dei propri dati. Nei limiti consentiti dalla legge applicabile, Krisoft s.r.l. e i contributori non saranno in alcun caso responsabili di danni diretti, indiretti, incidentali o consequenziali, compresi la perdita o il danneggiamento di dati e il mancato guadagno, derivanti dall'uso o dall'impossibilità di usare K-iwi, anche se avvisati della possibilità di tali danni.

## Marchi

IBM, IBM i e Db2 sono marchi di International Business Machines Corporation, registrati in molti paesi. MySQL è un marchio di Oracle Corporation; MariaDB è un marchio di MariaDB plc. Gli altri nomi sono marchi dei rispettivi proprietari. Sono citati solo per dire con quali prodotti K-iwi funziona: K-iwi non è affiliato, sponsorizzato né approvato da loro.

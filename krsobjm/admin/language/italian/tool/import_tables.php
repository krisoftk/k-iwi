<?php
// Heading
$_['heading_title'] 		= 'Importa tabelle';

$_['text_type'] 			= 'Tipo:';
$_['text_name'] 			= 'Nome:';
$_['text_ip'] 				= 'IP:';
$_['text_port'] 			= 'Porta:';
$_['text_username'] 		= 'Username:';
$_['text_password'] 		= 'Password:';
$_['help_password'] 		= 'La password, oppure dove trovarla per non tenerla nel database: env:NOME (una variabile d\'ambiente) o file:/percorso/assoluto (la prima riga del file).';
$_['text_database'] 		= 'Database:';
$_['text_module_id'] 		= 'ID Modulo:';
$_['text_dialect'] 			= 'Dialetto SQL:';
$_['text_dialect_auto'] 	= 'Quello del driver';
$_['help_dialect'] 			= 'L\'SQL che l\'ORM scrive per questa connessione. "Quello del driver" è MySQL / MariaDB per il driver mysql; per una connessione ODBC va dichiarato.';

$_['tab_database'] 			= 'Connessione Database';
$_['tab_table'] 			= 'Inserisci Tabella';

$_['text_success']			= 'Inserimento avvenuto correttamente';

$_['error_type'] 			= 'Campo obbligatorio (Max 32 caratteri)';
$_['error_name'] 			= 'Campo obbligatorio: lettere, numeri e _ (max 32 caratteri); {tenant} una volta per una tabella per tenant (app_{tenant}_articoli)';
$_['error_name_tenant'] 	= 'Lettere, numeri, _ e $; {tenant} una volta per un database per tenant (negozio_{tenant})';
$_['error_ip'] 				= 'Campo obbligatorio (Max 32 caratteri)';
$_['error_username'] 		= 'Campo obbligatorio (Max 32 caratteri)';
$_['error_database_id'] 	= 'Seleziona un database';
$_['error_module_id'] 		= "Inserisci l'ID del modulo";
$_['error_password'] 		= 'Massimo 255 caratteri';
$_['error_dialect'] 		= 'Dialetto SQL sconosciuto';
?>
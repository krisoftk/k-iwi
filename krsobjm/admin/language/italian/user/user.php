<?php
// Heading
$_['heading_title']     = 'Utenti';

// Text
$_['text_success']      = 'Successo: Hai modificato l\'utente!';
$_['text_language_default'] = 'Predefinita (%s)';

// Column
$_['column_username']   = 'Username';
$_['column_status']     = 'Stato';
$_['column_date_added'] = 'Data inserimento';
$_['column_action']     = 'Azioni';

//Tabs
$_['tab_user']			= "Utente";
$_['tab_group']      	= "Gruppi";

// Entry
$_['entry_username']   	= 'Username:';
$_['entry_password']   	= 'Password:';
$_['entry_confirm']    	= 'Conferma:';
$_['entry_firstname']  	= 'Nome:';
$_['entry_lastname']   	= 'Cognome:';
$_['entry_email']      	= 'E-Mail:';
$_['entry_status']     	= 'Stato:';
$_['entry_captcha']    	= 'Inserisci il codice nel box sottostante:';
$_['entry_usergroup']   = 'Gruppo';
$_['entry_modules']   	= 'Modulo';
$_['entry_language']   	= 'Lingua:';

// Buttons
$_['button_add_usergroup']    	= 'Aggiungi Gruppo';

// Error
$_['error_permission'] 	= 'Attenzione: Non hai i permessi per modificare l\'utente!';
$_['error_account']    	= 'Attenzione: Non puoi cancellare il tuo account!';
$_['error_exists']     	= 'Attenzione: Username già in uso!';
$_['error_username']   	= 'Lo username deve essere compreso tra 3 e 20 caratteri!';
$_['error_password']   	= 'La password deve essere compresa tra 8 e 72 caratteri!';
$_['error_default_password'] = 'Sei entrato con la password predefinita dell\'installazione: scegline una nuova (almeno 8 caratteri) e salva per continuare.';
$_['error_confirm']    	= 'Le password non coincidono!';
$_['error_language']   	= 'La lingua scelta non esiste o non è attiva!';
$_['error_firstname']  	= 'Il nome deve essere compreso tra 1 e 32 caratteri!';
$_['error_lastname']   	= 'Il cognome deve essere compreso tra 1 e 32 caratteri!';
$_['error_captcha']    	= 'Il codice di verifica non è corretto!';
$_['error_usergroups']  = 'Attenzione: Deve essere inserito almeno un gruppo!';
$_['tab_ip'] = 'Accesso IP';
$_['entry_ip_mode'] = 'Accesso da:';
$_['text_ip_all'] = 'Qualsiasi indirizzo';
$_['text_ip_restricted'] = 'Solo gli indirizzi qui sotto';
$_['entry_ip_rules'] = 'Indirizzi e reti:';
$_['help_ip_rules'] = 'Uno per riga: un indirizzo IP (203.0.113.10) o una rete (203.0.113.0/24, 2001:db8::/32). Vale anche per le API key dell\'utente.';
$_['text_ip_current'] = 'Il tuo indirizzo attuale: %s';
$_['text_ip_unavailable'] = 'Questa installazione non ha ancora le regole di accesso IP: esegui php tools/upgrade.php --database=&lt;nome&gt; --apply.';
$_['error_ip_rules'] = 'Inserisci almeno un indirizzo IP o una rete, oppure scegli qualsiasi indirizzo!';
$_['error_ip_rule'] = 'Non è un indirizzo IP o una rete: %s';
$_['error_ip_self'] = 'Il tuo indirizzo attuale (%s) non è nell\'elenco: perderesti la sessione. Aggiungilo, oppure cambia l\'accesso da un altro account.';
?>
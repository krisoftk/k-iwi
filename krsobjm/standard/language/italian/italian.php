<?php
// Locale
$_['code']                    = 'it';
$_['direction']               = 'ltr';
$_['date_format_short']       = 'd/m/Y';
$_['date_format_view']        = 'DD/MM/YYYY';
$_['date_format_long']        = 'l d F Y';
$_['time_format']             = 'H:i:s';
$_['date_time_format']        = 'd/m/Y H:i:s';
$_['decimal_point']           = ',';
$_['thousand_point']          = '.';

// Text
$_['text_home']             = 'Home';
$_['text_yes']              = 'Sì';
$_['text_no']               = 'No';
$_['text_none']             = ' --- Nessuno --- ';
$_['text_select']           = ' --- Seleziona --- ';
$_['text_all_zones']        = 'Tutte le zone';
$_['text_search']       	= 'Ricerca';
$_['text_result']       	= 'Risultati';
$_['text_no_result']       	= 'Nessun risultato';
$_['text_pagination']       = 'Risultati {start}-{end} di {total} ({pages} pagine)';
$_['text_separator']        = ' &raquo; ';
$_['text_browse']        	= 'Sfoglia';
$_['text_add']              = 'Nuovo';
$_['text_edit']             = 'Modifica';
$_['text_confirm']          = 'Confermi questa operazione?';
$_['text_clear']        	= 'Pulisci';
$_['text_first']        	= 'Primo';
$_['text_last']        		= 'Ultimo';
$_['text_next']        		= '>>';
$_['text_prev']        		= '<<';
$_['text_confirm_delete']   = 'La cancellazione non può essere annullata. Sicuro di continuare?';
$_['text_enabled']			= 'Abilitato';
$_['text_disabled']   		= 'Disabilitato';
$_['text_loading']   		= 'Caricamento';
$_['error_csrf']     		= 'La pagina è scaduta: ricaricala e riprova.';

// Button
$_['button_insert']           = 'Inserisci';
$_['button_update']           = 'Aggiorna';
$_['button_delete']           = 'Elimina';
$_['button_save']             = 'Salva';
$_['button_cancel']           = 'Annulla';
$_['button_clear']            = 'Pulisci';
$_['button_close']            = 'Chiudi';
$_['button_open']             = 'Apri';
$_['button_filter']           = 'Filtra';
$_['button_send']             = 'Invia';
$_['button_edit']             = 'Modifica';
$_['button_copy']             = 'Copia';
$_['button_back']             = 'Indietro';
$_['button_add']              = 'Aggiungi';
$_['button_remove']           = 'Rimuovi';
$_['button_backup']           = 'Backup';
$_['button_restore']          = 'Ripristina';
$_['button_upload']           = 'Carica';
$_['button_continue']         = 'Continua';
$_['button_submit']           = 'Invia';
$_['button_approve']          = 'Approva';
$_['button_reset']            = 'Azzera';
$_['button_search']           = 'Cerca';
$_['button_print']            = 'Stampa';
$_['button_refresh']          = 'Ricarica';
$_['button_active']           = 'Attiva';
$_['button_deactivates']      = 'Disattiva';
$_['button_processes']        = 'Elabora';
$_['button_export']        	  = 'Esporta';
$_['button_import']        	  = 'Importa';
$_['button_download']         = 'Scarica';
$_['button_add_image']        = 'Aggiungi Immagine';

// Warning
$_['warning']          	 	  = 'Attenzione!';
$_['warning_timeout']         = 'Sessione scaduta.';

// Home, menu, change password
$_['text_change_password'] = 'Cambia password';
$_['text_logout'] = 'Esci';
$_['text_toggle_navigation'] = 'Mostra/nascondi menu';
$_['text_no_menu'] = 'Nessuna voce di menu';
$_['text_not_logged'] = 'Non sei loggato';
$_['text_print'] = 'Stampa pagina';
$_['text_print_alt'] = 'Clicca qui per stampare';
$_['text_pdf'] = 'PDF della pagina';
$_['text_pdf_alt'] = 'Clicca qui per creare un PDF';
$_['text_mail'] = 'Invia la pagina per e-mail';
$_['text_mail_alt'] = 'Clicca qui per inviare una e-mail';
$_['entry_current_password'] = 'Password attuale';
$_['entry_new_password'] = 'Nuova password';
$_['entry_confirm_password'] = 'Conferma nuova password';
$_['text_password_changed'] = 'Password cambiata con successo.';
$_['error_session'] = 'Sessione scaduta, effettua di nuovo il login.';
$_['error_current_password'] = 'Password attuale errata.';
$_['error_new_password'] = 'La nuova password deve essere compresa tra 8 e 72 caratteri.';
$_['error_confirm_password'] = 'La nuova password e la conferma non coincidono.';
$_['error_communication'] = 'Errore di comunicazione, riprova.';
$_['error_unauthorized'] = 'Autenticazione richiesta: API key non valida o assente.';
$_['error_forbidden'] = 'Non hai i permessi per questo programma.';
// validation of the rows written through the ORM (OrmValidationException::getMessages())
$_['error_form'] = 'Alcuni campi non sono validi: vedi i messaggi sotto di essi.';
$_['error_rule_required'] = 'Obbligatorio.';
$_['error_rule_type'] = 'Valore non valido.';
$_['error_rule_unknown'] = 'Campo sconosciuto.';
$_['error_rule_integer'] = 'Deve essere un numero intero.';
$_['error_rule_numeric'] = 'Deve essere un numero.';
$_['error_rule_range'] = 'Deve essere compreso tra %s e %s.';
$_['error_rule_digits'] = 'Al massimo %s cifre prima della virgola e %s dopo.';
$_['error_rule_date'] = 'Deve essere una data: AAAA-MM-GG.';
$_['error_rule_datetime'] = 'Deve essere una data con ora: AAAA-MM-GG HH:MM[:SS].';
$_['error_rule_time'] = 'Deve essere un orario: HH:MM[:SS].';
$_['error_rule_in'] = 'Deve essere uno tra: %s.';
$_['error_rule_minlength'] = 'Almeno %s caratteri.';
$_['error_rule_maxlength'] = 'Al massimo %s caratteri.';
$_['error_rule_min'] = 'Deve essere almeno %s.';
$_['error_rule_max'] = 'Deve essere al massimo %s.';
$_['error_rule_email'] = 'Deve essere un indirizzo e-mail.';
$_['error_rule_url'] = 'Deve essere un indirizzo che inizia con http:// o https://.';

// Generated modules
$_['success_insert'] = 'Inserito con successo';
$_['success_update'] = 'Aggiornato con successo';
$_['success_delete'] = 'Cancellato con successo';
$_['error_delete'] = 'Errore durante la cancellazione';
$_['error_not_found'] = 'La riga non c\'è più: qualcuno potrebbe averla cancellata.';
?>
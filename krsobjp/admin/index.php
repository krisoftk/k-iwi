<?php
/**
 * The admin's entry point is krsobjp/admin.php since K-iwi 2.0: this only
 * sends the old address (bookmarks, links) there, with the same query
 * string. Nothing of the framework is loaded here. 302, not 301: browsers
 * keep a 301 forever, and going back to an older version would then break
 * this address.
 */
$query = isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : '';

header('Location: ../admin.php' . ($query !== '' ? '?' . $query : ''), true, 302);
exit;
?>

<?php
/** redirect_uri — ThaiD sends the browser here with ?code&state (or ?error&state). */

require __DIR__ . '/bootstrap.php';

use Colorpack\ThaiD\Exception\ThaiDException;

$client = thaid()['client'];
try {
    $r      = $client->completeAuthorization($_GET);
    $ticket = thaid()['tickets']->issue($r['identity'], $r['context']);
    header('Location: index.php?ticket=' . rawurlencode($ticket));
} catch (ThaiDException $e) {
    error_log('[thaid] ' . $e->getErrorCode() . ': ' . $e->getMessage()); // never logs tokens/pid
    header('Location: index.php?error=' . rawurlencode($e->getErrorCode()));
}

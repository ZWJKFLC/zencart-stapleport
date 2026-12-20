<?php
use Stapleport\Zen\Store;

defined('IS_ADMIN_FLAG') or exit;
require_once dirname(__DIR__, 3).'/stapleport/Store.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
try {
    $id = $_GET['sp_order'] ?? $_GET['sp_status'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id)) {
        throw new RuntimeException();
    }
    if (!isset($_GET['sp_order']) && ($_SERVER['HTTP_X_STAPLEPORT_STATUS'] ?? '') !== '1') {
        throw new RuntimeException();
    }
    $record = Store::load((int)$id);
} catch (Throwable) {
    http_response_code(404);
    exit('Order unavailable.');
}
if (isset($_GET['sp_order'])) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(dirname(__DIR__,3).'/stapleport/public/checkout.html');
    exit;
}
header('Content-Type: application/json');
try {
    echo json_encode(Store::view($record), JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503);
    echo '{"error":"Verification unavailable"}';
}
exit;

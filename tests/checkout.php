<?php
declare(strict_types=1);

namespace Stapleport\Zen;

use PDO;

require __DIR__.'/fixture.php';
require __DIR__.'/../includes/stapleport/Store.php';

define('DB_PREFIX', 'qa_'.bin2hex(random_bytes(8)).'_');
define('TABLE_ORDERS', DB_PREFIX.'orders');
define('TABLE_ORDERS_STATUS_HISTORY', DB_PREFIX.'history');
define('MODULE_PAYMENT_STAPLEPORT_TREASURY', TREASURY);
define('MODULE_PAYMENT_STAPLEPORT_MODE', 'Test');
define('MODULE_PAYMENT_STAPLEPORT_STATUS', 'True');
define('HTTPS_SERVER', 'https://shop.example');
define('ENABLE_SSL', true);
$_SESSION['customer_id'] = 42;
$GLOBALS['request_type'] = 'SSL';

function zen_is_logged_in(): bool { return true; }
function zen_in_guest_checkout(): bool { return false; }

function zen_db_perform($table, $values, $method = 'INSERT', $where = ''): void
{
    global $db;
    if ($table === TABLE_ORDERS_STATUS_HISTORY) {
        $db->history[] = $values;
        return;
    }
    verify($method === 'UPDATE' && $table === DB_PREFIX.'stapleport_orders', 'unexpected write');
    $stmt = $db->pdo->prepare("UPDATE $table SET ".implode('=?,', array_keys($values))."=? WHERE $where");
    $stmt->execute(array_values($values));
}

final class TestDb
{
    public array $history = [];
    private int $affected;
    public function __construct(public PDO $pdo) {}
    public function Execute($sql): void { $this->affected = $this->pdo->exec($sql); }
    public function affectedRows(): int { return $this->affected; }
    public function ExecuteNoCache($sql): object { return (object) ['fields'=>$this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC)]; }
}

$socket = getenv('SP_TEST_SOCKET');
verify(is_string($socket) && str_starts_with($socket, '/') && !str_contains($socket, ';'), 'Specify an isolated MariaDB SP_TEST_SOCKET and sp_test schema');
$db = new TestDb(new PDO('mysql:unix_socket='.$socket.';dbname=sp_test', getenv('SP_TEST_USER') ?: 'root',
    getenv('SP_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]));
$host = TABLE_ORDERS;
$table = DB_PREFIX.'stapleport_orders';
$db->Execute("CREATE TEMPORARY TABLE $host (orders_id INT PRIMARY KEY, customers_id INT, currency VARCHAR(4),
    currency_value DECIMAL(14,6), order_total DECIMAL(15,4), date_purchased DATETIME,
    payment_module_code VARCHAR(32), orders_status INT, last_modified DATETIME)");
Store::install();
try {
    $id = 0;
    foreach (['rpc','api','block','partial','funded','excess','expired'] as $case) {
        prepareOrder(true, ++$id);
        $db->Execute("INSERT INTO $host VALUES ($id,42,'USD',1.00,1.00,NOW(),'stapleport',1,NULL)");
        Store::bind($id);
        $read = static fn() => Store::view(Store::load($id));
        $before = count($db->history);
        exercise($read, $case, true);
        verify(count($db->history) === $before + (in_array($case, ['excess','expired'], true) ? 0 : 1), 'test history');
        verify((int) Store::load($id)['orders_status'] === 1, 'test fulfillment');
    }

    prepareOrder(true, ++$id);
    $db->Execute("INSERT INTO $host VALUES ($id,42,'USD',1.00,1.00,NOW(),'stapleport',1,NULL)");
    Store::bind($id);
    $read = static fn() => Store::view(Store::load($id));
    expectState($read(), 'pending');
    $hook = static fn() => $db->Execute("UPDATE $host SET payment_module_code='other' WHERE orders_id=$id");
    rejected($read);
    $hook = null;
    $db->Execute("UPDATE $host SET payment_module_code='stapleport',order_total=2.00 WHERE orders_id=$id");
    rejected($read);
    $db->Execute("UPDATE $host SET order_total=1.00,orders_status=2 WHERE orders_id=$id");
    rejected($read);
    $db->Execute("UPDATE $host SET orders_status=1 WHERE orders_id=$id");
    $_SESSION['customer_id'] = 43;
    rejected($read);
    $_SESSION['customer_id'] = 42;

    prepareOrder(false, ++$id);
    $db->Execute("INSERT INTO $host VALUES ($id,42,'USD',1.00,1.00,NOW(),'stapleport',1,NULL)");
    Store::bind($id);
    $db->Execute("UPDATE $table SET network='Live' WHERE orders_id=$id");
    $read = static fn() => Store::view(Store::load($id));
    rejected($read);
    $invoice = (new Collect(false))->create(TREASURY, Store::load($id)['channel'], '1.00');
    $quote = Quote::fetch('USD', '1.00');
    zen_db_perform($table, ['payload'=>json_encode(compact('quote','invoice')), 'ref'=>$invoice['id']], 'UPDATE', "orders_id=$id");
    expectState($read(), 'unavailable');
    $before = count($db->history);
    $order['live_received'] = (string) DUE;
    $rpc = DUE;
    $height = '0x2';
    $stale = Store::load($id);
    expectState($read(), 'paid');
    expectState(Store::view($stale), 'paid');
    verify(count($db->history) === $before+1 && (int) Store::load($id)['orders_status'] === 2, 'duplicate live processing');
    echo "MariaDB checkout tests passed\n";
} finally {
    $db->Execute("DROP TABLE $table");
}

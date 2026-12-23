<?php
declare(strict_types=1);
namespace Stapleport\Zen;

use RuntimeException;

require_once __DIR__.'/Collect.php';
require_once __DIR__.'/Quote.php';

final class Store
{
    private const TABLE = DB_PREFIX.'stapleport_orders';

    public static function configured(): bool
    {
        return defined('MODULE_PAYMENT_STAPLEPORT_MODE')
            && defined('MODULE_PAYMENT_STAPLEPORT_STATUS') && defined('MODULE_PAYMENT_STAPLEPORT_TREASURY')
            && in_array(MODULE_PAYMENT_STAPLEPORT_MODE, ['Test','Live'], true)
            && MODULE_PAYMENT_STAPLEPORT_STATUS === 'True'
            && Collect::valid_treasury(MODULE_PAYMENT_STAPLEPORT_TREASURY)
            && (str_starts_with(HTTPS_SERVER, 'https://') && in_array(ENABLE_SSL, ['true', true], true)
                || MODULE_PAYMENT_STAPLEPORT_MODE === 'Test' && str_starts_with(HTTP_SERVER,'http://127.0.0.1:'));
    }

    public static function install(): void
    {
        global $db;
        $db->Execute('CREATE TABLE IF NOT EXISTS '.self::TABLE.' (
            orders_id INT PRIMARY KEY, customers_id INT NOT NULL,
            currency CHAR(4) NOT NULL, currency_value DECIMAL(14,6) NOT NULL,
            order_total DECIMAL(15,4) NOT NULL, date_purchased DATETIME NOT NULL,
            treasury CHAR(42) NOT NULL, network CHAR(4) NOT NULL,
            channel CHAR(32) NOT NULL UNIQUE, ref VARCHAR(40) UNIQUE,
            payload TEXT, state VARCHAR(16) NOT NULL, checked INT UNSIGNED NOT NULL DEFAULT 0)');
    }

    public static function bind(int $id): void
    {
        global $db;
        $customer = (int)($_SESSION['customer_id'] ?? 0);
        if ($customer < 1 || !self::configured()) {
            throw new RuntimeException();
        }
        $channel = bin2hex(random_bytes(16));
        $wallet = MODULE_PAYMENT_STAPLEPORT_TREASURY;
        $mode = MODULE_PAYMENT_STAPLEPORT_MODE;
        $db->Execute('INSERT INTO '.self::TABLE.' (orders_id,customers_id,currency,currency_value,order_total,date_purchased,treasury,network,channel,state)
            SELECT orders_id,customers_id,currency,currency_value,order_total,date_purchased,'.
            "'$wallet','$mode','$channel','pending' FROM ".TABLE_ORDERS."
            WHERE orders_id=$id AND customers_id=$customer AND payment_module_code='stapleport' AND orders_status=1");
    }

    private static function match(int $id, int $customer): string
    {
        return "s.orders_id=$id AND s.customers_id=$customer AND o.payment_module_code='stapleport'
            AND o.orders_id=s.orders_id AND o.customers_id=s.customers_id AND o.date_purchased=s.date_purchased
            AND o.currency=s.currency AND o.currency_value=s.currency_value AND o.order_total=s.order_total";
    }

    public static function load(int $id): array
    {
        $customer = (int)($_SESSION['customer_id'] ?? 0);
        if (!$customer || !zen_is_logged_in() || zen_in_guest_checkout()) {
            throw new RuntimeException();
        }
        return self::record($id, $customer, false);
    }

    private static function record(int $id, int $customer, bool $worker): array
    {
        global $db;
        $row = $db->ExecuteNoCache('SELECT s.*, o.orders_status, ROUND(o.order_total*o.currency_value,2) AS total FROM '.
            self::TABLE.' s JOIN '.TABLE_ORDERS.' o ON '.self::match($id,$customer))->fields;
        if (!$row || !Collect::valid_treasury($row['treasury']) || !in_array($row['network'], ['Test', 'Live'], true)
            || (!$worker && ($GLOBALS['request_type'] ?? '') !== 'SSL'
                && ($row['network'] !== 'Test' || !str_starts_with(HTTP_SERVER,'http://127.0.0.1:')))
            || !preg_match('/^[a-f0-9]{32}$/D', $row['channel'])
            || !in_array($row['state'], ['pending','confirming','expired','review',$row['network']==='Test'?'simulated':'paid'], true)
            || (int)$row['orders_status'] !== ($row['state']==='paid' ? 2 : 1)) {
            throw new RuntimeException();
        }
        return $row;
    }

    private static function active(array $row): bool
    {
        return self::configured() && $row['network'] === MODULE_PAYMENT_STAPLEPORT_MODE
            && strtolower($row['treasury']) === strtolower(MODULE_PAYMENT_STAPLEPORT_TREASURY);
    }

    public static function view(array $row): array
    {
        global $db;
        $id = (int)$row['orders_id'];
        $table = self::TABLE;
        $test = $row['network'] === 'Test';
        $collect = new Collect($test);
        if (!$row['payload']) {
            $lock = 'stapleport_'.$row['channel'];
            if (!(int)$db->ExecuteNoCache("SELECT GET_LOCK('$lock', 0) AS acquired")->fields['acquired']) {
                throw new RuntimeException();
            }
            try {
                $row = self::load($id);
                if (!$row['payload']) {
                    if (!self::active($row) || $row['state'] !== 'pending') {
                        throw new RuntimeException();
                    }
                    $quote = Quote::fetch($row['currency'], $row['total']);
                    $invoice = $collect->create($row['treasury'], $row['channel'], $quote['amount']);
                    $payload = json_encode(compact('quote','invoice'), JSON_THROW_ON_ERROR);
                    zen_db_perform($table, ['payload'=>$payload,'ref'=>$invoice['id'],
                        'state'=>empty($invoice['observed'])?'pending':'confirming'], 'UPDATE', "orders_id=$id AND payload IS NULL");
                    $row = self::load($id);
                }
            } finally {
                $db->ExecuteNoCache("SELECT RELEASE_LOCK('$lock')");
            }
        }
        return self::verify($row, false);
    }

    private static function verify(array $row, bool $worker): array
    {
        global $db;
        $id = (int)$row['orders_id'];
        $table = self::TABLE;
        $test = $row['network'] === 'Test';
        $collect = new Collect($test);
        $data = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
        $i = $data['invoice'];
        if ($i['id'] !== $row['ref'] || $i['channel'] !== $row['channel'] || $i['chain'] !== $collect->chain
            || $i['treasury'] !== $row['treasury'] || $i['amount'] !== $data['quote']['amount']) {
            throw new RuntimeException();
        }
        if (in_array($row['state'], ['pending','confirming'], true)) {
            $state = $collect->check($i, static function () use ($db, $table, $id, $i) {
                $db->Execute("UPDATE $table SET state='confirming' WHERE orders_id=$id AND state='pending' AND channel='".$i['channel']."'");
            });
            if (!in_array($state, ['pending','confirming','expired','review',$test?'simulated':'paid'], true)) {
                throw new RuntimeException();
            }
            $advance = !$test && $state === 'paid';
            $change = $advance ? ',o.orders_status=2,o.last_modified=NOW()' : '';
            $match = self::match($id,(int)$row['customers_id']);
            $db->Execute("UPDATE $table s JOIN ".TABLE_ORDERS." o ON $match SET s.state=CASE
                WHEN s.state='confirming' AND '$state'='pending' THEN 'confirming'
                WHEN s.state='confirming' AND '$state'='expired' THEN 'review' ELSE '$state' END,s.checked=UNIX_TIMESTAMP()$change
                WHERE o.orders_status=1 AND s.state IN ('pending','confirming') AND s.network='".$row['network']."' AND s.channel='".$i['channel']."'");
            if ($db->affectedRows() && ($advance || $state === 'simulated')) {
                zen_db_perform(TABLE_ORDERS_STATUS_HISTORY, ['orders_id'=>$id, 'orders_status_id'=>$advance?2:1,
                    'date_added'=>'now()', 'customer_notified'=>0,
                    'comments'=>($advance?'BSC USDT verified. ':'TEST USDSP verified. Do not fulfill. ').$i['id']]);
            }
            $row = $worker ? self::record($id, (int)$row['customers_id'], true) : self::load($id);
        }
        if ($worker) {
            return ['state'=>$row['state']];
        }
        if ($row['state'] === 'pending' && !self::active($row)) {
            $row['state'] = 'unavailable';
        }
        return [
            'invoice'=>['id'=>$i['id'],'amount'=>$i['amount'],'address'=>$row['state']==='pending'?$i['wallet']:null,'chainId'=>$i['chain'],
                'expiresAt'=>$i['expires']*1000,'symbol'=>$test?'USDSP':'USDT',
                'token'=>$test?'0x0000000000000000000000000000000000000000':'0x55d398326f99059fF775485246999027B3197955'],
            'state'=>$row['state'] === 'simulated'?'test_paid':$row['state'], 'rate'=>$data['quote']['label'],
        ];
    }

    public static function scan(int $limit = 20, int $budget = 45): array
    {
        global $db;
        if (PHP_SAPI !== 'cli' || $limit < 2 || $limit > 100 || $budget < 1 || $budget > 300) {
            throw new RuntimeException();
        }
        $table = self::TABLE;
        $lock = 'sp_scan_'.substr(hash('sha256', DB_DATABASE.'.'.$table), 0, 40);
        if (!(int)$db->ExecuteNoCache("SELECT GET_LOCK('$lock', 0) AS acquired")->fields['acquired']) {
            throw new RuntimeException();
        }
        try {
            $until = hrtime(true) + $budget * 1000000000;
            $report = ['checked'=>0, 'retry'=>[], 'review'=>[], 'remaining'=>false];
            $due = "state IN ('pending','confirming') AND payload IS NOT NULL AND checked <= UNIX_TIMESTAMP()-30";
            $expiry = "CASE WHEN JSON_VALID(payload) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.invoice.expires')) AS UNSIGNED) ELSE 0 END";
            $queues = [[],[]];
            foreach (['BETWEEN UNIX_TIMESTAMP() AND UNIX_TIMESTAMP()+180', 'NOT BETWEEN UNIX_TIMESTAMP() AND UNIX_TIMESTAMP()+180'] as $index=>$condition) {
                $result = $db->ExecuteNoCache("SELECT orders_id,customers_id FROM $table WHERE $due
                    AND COALESCE($expiry,0) $condition ORDER BY checked, $expiry, orders_id LIMIT ".($limit+1));
                while (!$result->EOF) {
                    $queues[$index][] = $result->fields;
                    $result->MoveNext();
                }
            }
            for ($i=0; $queues[0] || $queues[1]; $i++) {
                if ($i >= $limit || hrtime(true) >= $until) {
                    $report['remaining'] = true;
                    break;
                }
                $row = array_shift($queues[$i%2]) ?? array_shift($queues[1-$i%2]);
                $id = (int)$row['orders_id'];
                $db->Execute("UPDATE $table SET checked=UNIX_TIMESTAMP() WHERE orders_id=$id AND $due");
                if (!$db->affectedRows()) {
                    continue;
                }
                try {
                    $order = self::record($id, (int)$row['customers_id'], true);
                    $state = self::verify($order, true)['state'];
                    $report['checked']++;
                    if ($state === 'review') {
                        $report['review'][] = $id;
                    }
                } catch (\Throwable) {
                    $report['retry'][] = $id;
                }
            }
            return $report;
        } finally {
            $db->ExecuteNoCache("SELECT RELEASE_LOCK('$lock')");
        }
    }
}

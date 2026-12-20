<?php
use Stapleport\Zen\Store;

defined('IS_ADMIN_FLAG') or exit;

class zcObserverStapleport extends base
{
    public function __construct()
    {
        if (!IS_ADMIN_FLAG) {
            $this->attach($this, ['NOTIFY_INVOICE_ADDITIONAL_DATA_MIDDLE']);
        }
    }

    public function update(&$class, $eventID, $order, &$content)
    {
        if (($order->info['payment_module_code'] ?? '') !== 'stapleport') {
            return;
        }
        require_once dirname(__DIR__, 2).'/stapleport/Store.php';
        $id = (int)($_GET['order_id'] ?? 0);
        try {
            Store::load($id);
        } catch (Throwable) {
            return;
        }
        $url = zen_href_link('stapleport','sp_order='.$id,'SSL');
        $content .= '<p><a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8', false).'">Stapleport Collect &middot; Payment details</a></p>';
    }
}

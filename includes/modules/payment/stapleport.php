<?php
use Stapleport\Zen\Store;

defined('IS_ADMIN_FLAG') or exit;
require_once dirname(__DIR__, 2).'/stapleport/Store.php';

class stapleport extends base
{
    public $code = 'stapleport';
    public $enabled;
    public $title;
    public $description;
    public $sort_order;
    public $email_footer;
    public $order_status = 1;

    public function __construct()
    {
        $test = !defined('MODULE_PAYMENT_STAPLEPORT_MODE') || MODULE_PAYMENT_STAPLEPORT_MODE !== 'Live';
        $this->title = MODULE_PAYMENT_STAPLEPORT_TEXT_TITLE.($test ? ' (TEST)' : ' · BSC USDT');
        $this->description = $test ? MODULE_PAYMENT_STAPLEPORT_TEXT_TEST : MODULE_PAYMENT_STAPLEPORT_TEXT_LIVE;
        $this->email_footer = MODULE_PAYMENT_STAPLEPORT_TEXT_HOLD;
        $this->sort_order = defined('MODULE_PAYMENT_STAPLEPORT_SORT_ORDER') ? (int)MODULE_PAYMENT_STAPLEPORT_SORT_ORDER : 0;
        $this->enabled = defined('MODULE_PAYMENT_STAPLEPORT_STATUS') && MODULE_PAYMENT_STAPLEPORT_STATUS === 'True';
        if (!IS_ADMIN_FLAG && isset($GLOBALS['order']->info)) {
            $this->update_status();
        }
    }

    public function update_status()
    {
        global $order;
        $this->enabled = $this->enabled && Store::configured() && zen_is_logged_in() && !zen_in_guest_checkout()
            && in_array($order->info['currency'] ?? $_SESSION['currency'] ?? '', ['USD','EUR'], true)
            && ($order->content_type ?? '') === 'physical';
        foreach ($order->products ?? [] as $item) {
            if (!empty($item['products_virtual']) || str_starts_with((string)($item['model'] ?? ''), 'GIFT')) {
                $this->enabled = false;
            }
        }
    }

    public function selection()
    {
        return ['id'=>$this->code, 'module'=>$this->title];
    }

    public function confirmation()
    {
        return ['title'=>$this->description];
    }

    public function javascript_validation() { return false; }
    public function pre_confirmation_check() { return false; }
    public function process_button() { return false; }
    public function get_error() { return false; }

    public function before_process()
    {
        global $order, $messageStack;
        $this->update_status();
        if (!$this->enabled || $order->info['total'] <= 0 || $order->info['total'] * $order->info['currency_value'] > 9999999) {
            $messageStack->add_session('checkout_payment', MODULE_PAYMENT_STAPLEPORT_TEXT_ERROR, 'error');
            zen_redirect(zen_href_link(FILENAME_CHECKOUT_PAYMENT, '', 'SSL'));
        }
    }

    public function after_process()
    {
        global $insert_id;
        Store::bind((int)$insert_id);
        $this->attach($this, ['NOTIFY_HEADER_END_CHECKOUT_PROCESS']);
    }

    public function update(&$class, $eventID, $paramsArray)
    {
        zen_redirect(zen_href_link('stapleport', 'sp_order='.(int)$paramsArray, 'SSL'));
    }

    private function options()
    {
        return [
            'STATUS'=>['Enable Stapleport Collect','False','Enable only after setting the treasury.', ['True','False']],
            'MODE'=>['Network','Test','Test uses free USDSP. Live uses real USDT on BNB Smart Chain.', ['Test','Live']],
            'TREASURY'=>['Treasury address','','Enter a public 0x receiving address. Never enter a private key.'],
            'SORT_ORDER'=>['Sort order','0','Lower numbers display first.'],
        ];
    }

    public function keys()
    {
        return array_map(fn($key)=>'MODULE_PAYMENT_STAPLEPORT_'.$key, array_keys($this->options()));
    }

    public function check()
    {
        global $db;
        return $db->ExecuteNoCache("SELECT configuration_key FROM ".TABLE_CONFIGURATION." WHERE configuration_key='MODULE_PAYMENT_STAPLEPORT_STATUS'")->RecordCount();
    }

    public function install()
    {
        global $db;
        Store::install();
        foreach ($this->options() as $key=>$option) {
            zen_db_perform(TABLE_CONFIGURATION, [
                'configuration_title'=>$option[0], 'configuration_key'=>'MODULE_PAYMENT_STAPLEPORT_'.$key,
                'configuration_value'=>$option[1], 'configuration_description'=>$option[2],
                'configuration_group_id'=>6, 'sort_order'=>0, 'date_added'=>'now()',
                'set_function'=>isset($option[3]) ? "zen_cfg_select_option(array('".implode("','",$option[3])."'), " : 'null',
            ]);
        }
    }

    public function remove()
    {
        global $db;
        $db->Execute("DELETE FROM ".TABLE_CONFIGURATION." WHERE configuration_key IN ('".implode("','",$this->keys())."')");
    }
}

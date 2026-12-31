<?php
/**
 * JOVEpay crypto payments for Zen Cart 1.5.5 to 2.2.
 *
 * Zen Cart creates the order first, then the customer is sent to the JOVEpay
 * payment page. jovepay_handler.php moves the order forward once it is paid.
 *
 * @license GPL-2.0-or-later
 */
class jovepay extends base
{
  public $code = 'jovepay';
  public $moduleVersion = '1.0.1';
  public $title;
  public $description;
  public $enabled = false;
  public $sort_order;
  public $order_status = 0;
  protected $_check;

  function __construct()
  {
    global $order;

    if (IS_ADMIN_FLAG === true) {
      $this->title = MODULE_PAYMENT_JOVEPAY_TEXT_ADMIN_TITLE;
      $this->description = MODULE_PAYMENT_JOVEPAY_TEXT_DESCRIPTION;
    } else {
      $this->title = MODULE_PAYMENT_JOVEPAY_TEXT_CATALOG_TITLE;
    }

    // The admin lists modules that are not installed, which have no settings yet.
    if (!defined('MODULE_PAYMENT_JOVEPAY_STATUS')) {
      return;
    }

    // Payments can be neither signed nor verified without the IPN secret.
    $has_keys = $this->setting('API_KEY') !== '' && $this->setting('IPN_SECRET') !== '';
    $this->enabled = $this->setting('STATUS') === 'True' && $has_keys;
    $this->sort_order = (int) $this->setting('SORT_ORDER');
    $this->order_status = (int) $this->setting('ORDER_STATUS_ID');

    if (IS_ADMIN_FLAG === true && !$has_keys) {
      $this->title .= '<span class="alert"> (needs an API key and IPN secret)</span>';
    }

    if (is_object($order)) {
      $this->update_status();
    }
  }

  private function setting($name, $default = '')
  {
    return defined('MODULE_PAYMENT_JOVEPAY_' . $name) ? trim((string) constant('MODULE_PAYMENT_JOVEPAY_' . $name)) : $default;
  }

  function update_status()
  {
    global $order, $db;

    $zone = (int) $this->setting('ZONE');
    if (!$this->enabled || $zone === 0 || !isset($order->billing['country']['id'])) {
      return;
    }

    $check = $db->Execute('SELECT zone_id FROM ' . TABLE_ZONES_TO_GEO_ZONES . " WHERE geo_zone_id = " . $zone . ' AND zone_country_id = ' . (int) $order->billing['country']['id'] . ' ORDER BY zone_id');
    while (!$check->EOF) {
      if ($check->fields['zone_id'] < 1 || $check->fields['zone_id'] == $order->billing['zone_id']) {
        return;
      }
      $check->MoveNext();
    }
    $this->enabled = false;
  }

  function javascript_validation()
  {
    return '';
  }

  function selection()
  {
    // The logo is not part of the title, which is stored with each order.
    return array('id' => $this->code, 'module' => zen_image(DIR_WS_IMAGES . 'jovepay.png', 'JOVEpay') . ' ' . $this->title);
  }

  function pre_confirmation_check()
  {
    return false;
  }

  function confirmation()
  {
    return false;
  }

  function process_button()
  {
    return '';
  }

  function before_process()
  {
    return false;
  }

  function after_order_create($order_id)
  {
    return false;
  }

  /**
   * Runs once the order is stored: ends the checkout as Zen Cart would, and sends
   * the customer to the payment page instead of the success page.
   */
  function after_process()
  {
    global $insert_id, $order_total_modules, $zco_notifier;

    $payment_url = $this->payment_url((int) $insert_id);

    $zco_notifier->notify('NOTIFY_CHECKOUT_PROCESS_BEFORE_CART_RESET', $insert_id);
    $_SESSION['cart']->reset(true);
    unset($_SESSION['sendto'], $_SESSION['billto'], $_SESSION['shipping'], $_SESSION['payment'], $_SESSION['comments']);
    $order_total_modules->clear_posts();
    $zco_notifier->notify('NOTIFY_HEADER_END_CHECKOUT_PROCESS', $insert_id);

    zen_redirect($payment_url);
  }

  private function payment_url($order_id)
  {
    global $order, $currencies;

    $code = $order->info['currency'];
    $rate = $order->info['currency_value'];
    // Zen Cart keeps amounts in the shop's default currency; this gives what the
    // customer sees. jovepay_handler.php checks the payment the same way.
    $convert = function ($amount) use ($currencies, $code, $rate) {
      return (float) $currencies->value((float) $amount, true, $code, $rate);
    };
    // Zen Cart writes links for HTML pages.
    $link = function ($page, $parameters = '', $static = false) {
      return str_replace('&amp;', '&', zen_href_link($page, $parameters, 'SSL', false, !$static, $static));
    };

    $params = array(
      'dataSource' => 'zencart',
      'apiKey' => $this->setting('API_KEY'),
      'isTestnet' => $this->setting('TESTNET') === 'True',
      'orderId' => 'ZEN-' . $order_id,
      'priceCurrency' => strtoupper($code),
      // Two decimals, as on the pay page, so that the API can rebuild the signed text.
      'priceAmount' => number_format($convert($order->info['total']), 2, '.', ''),
      'shipping' => $convert($order->info['shipping_cost']),
      'tax' => $convert($order->info['tax']),
      'customerName' => trim($order->customer['firstname'] . ' ' . $order->customer['lastname']),
      'customerEmail' => $order->customer['email_address'],
      'ipnCallbackUrl' => $link('jovepay_handler.php', '', true),
      'successUrl' => $link(FILENAME_CHECKOUT_SUCCESS),
      'cancelUrl' => $link(FILENAME_ACCOUNT_HISTORY_INFO, 'order_id=' . $order_id),
    );
    $params['sig'] = $this->sign_checkout_params($params);

    // Shops that are not in UTF-8 may hold names that JSON cannot carry.
    $flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : JSON_PARTIAL_OUTPUT_ON_ERROR;

    return 'https://www.jovepay.com/pay/payment?params=' . urlencode(base64_encode(json_encode($params, $flags)))
      . '&locale=' . urlencode($this->setting('LOCALE', 'en'))
      // Before 1.0.1, "True" meant dark.
      . '&theme=' . (in_array($this->setting('THEME'), array('dark', 'True'), true) ? 'dark' : 'light');
  }

  /**
   * Signs the checkout parameters, so that a change made in the customer's
   * browser can be detected: HMAC-SHA256, keyed with the IPN secret, of
   * dataSource|apiKey|isTestnet|orderId|priceCurrency|priceAmount exactly as sent.
   * isTestnet is written as "true" or "false".
   */
  private function sign_checkout_params($params)
  {
    return hash_hmac('sha256', implode('|', array(
      $params['dataSource'],
      $params['apiKey'],
      $params['isTestnet'] ? 'true' : 'false',
      $params['orderId'],
      $params['priceCurrency'],
      $params['priceAmount'],
    )), $this->setting('IPN_SECRET'));
  }

  function check()
  {
    global $db;
    if (!isset($this->_check)) {
      $check_query = $db->Execute('SELECT configuration_value FROM ' . TABLE_CONFIGURATION . " WHERE configuration_key = 'MODULE_PAYMENT_JOVEPAY_STATUS'");
      $this->_check = $check_query->RecordCount();
      // Shops that installed an earlier version lack the newer settings.
      if ($this->_check > 0 && IS_ADMIN_FLAG === true) {
        $this->add_missing_settings();
      }
    }
    return $this->_check;
  }

  function install()
  {
    global $messageStack;
    if (defined('MODULE_PAYMENT_JOVEPAY_STATUS')) {
      $messageStack->add_session('JOVEpay module already installed.', 'error');
      zen_redirect(zen_href_link(FILENAME_MODULES, 'set=payment&module=jovepay'));
      return 'failed';
    }
    $this->add_missing_settings();
  }

  /** Setting => title, default, description, use_function, set_function. */
  private function settings()
  {
    $true_false = "zen_cfg_select_option(array('True', 'False'), ";
    return array(
      'STATUS' => array('Enable JOVEpay Module', 'True', 'Do you want to accept payments via JOVEpay?', '', $true_false),
      'API_KEY' => array('JOVEpay API Key', '', 'From Payment Settings in your JOVEpay dashboard.', '', ''),
      'IPN_SECRET' => array('JOVEpay IPN Secret', '', 'From Payment Settings in your JOVEpay dashboard. JOVEpay is hidden at checkout until both keys are set.', '', ''),
      'TESTNET' => array('Testnet Mode', 'False', 'Take test payments, which have no value. Keep this off in a live shop.', '', $true_false),
      'ORDER_STATUS_ID' => array('Order Status: Awaiting Payment', '1', 'Status of new orders, until they are paid.', 'zen_get_order_status_name', 'zen_cfg_pull_down_order_statuses('),
      'ORDER_FINISHED_STATUS_ID' => array('Order Status: Paid', '2', 'Status of an order once JOVEpay confirms its payment.', 'zen_get_order_status_name', 'zen_cfg_pull_down_order_statuses('),
      'ZONE' => array('Payment Zone', '0', 'If a zone is selected, only enable this payment method for that zone.', 'zen_get_zone_class_title', 'zen_cfg_pull_down_zone_classes('),
      'THEME' => array('Payment Page Theme', 'light', 'Look of the JOVEpay payment page.', '', "zen_cfg_select_option(array('light', 'dark'), "),
      'LOCALE' => array('Payment Page Language', 'en', 'Two-letter language code, such as en, es, fr or de.', '', ''),
      'SORT_ORDER' => array('Sort order of display.', '0', 'Sort order of displaying payment options to the customer. Lowest is displayed first.', '', ''),
    );
  }

  private function add_missing_settings()
  {
    global $db;
    foreach ($this->settings() as $name => $setting) {
      $key = 'MODULE_PAYMENT_JOVEPAY_' . $name;
      $existing = $db->Execute('SELECT configuration_key FROM ' . TABLE_CONFIGURATION . " WHERE configuration_key = '" . $key . "'");
      if (!$existing->EOF) {
        continue;
      }
      list($title, $default, $description, $use_function, $set_function) = $setting;
      $sql = 'INSERT INTO ' . TABLE_CONFIGURATION . ' (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, use_function, set_function, date_added)'
        . " VALUES (:title, :key, :default, :description, 6, 0, :useFunction, :setFunction, now())";
      $sql = $db->bindVars($sql, ':title', $title, 'string');
      $sql = $db->bindVars($sql, ':key', $key, 'string');
      $sql = $db->bindVars($sql, ':default', $default, 'string');
      $sql = $db->bindVars($sql, ':description', $description, 'string');
      $sql = $db->bindVars($sql, ':useFunction', $use_function, 'string');
      $sql = $db->bindVars($sql, ':setFunction', $set_function, 'string');
      $db->Execute($sql);
    }
  }

  function remove()
  {
    global $db;
    $db->Execute('DELETE FROM ' . TABLE_CONFIGURATION . " WHERE configuration_key IN ('" . implode("', '", $this->keys()) . "')");
  }

  function keys()
  {
    return array_map(function ($name) {
      return 'MODULE_PAYMENT_JOVEPAY_' . $name;
    }, array_keys($this->settings()));
  }
}

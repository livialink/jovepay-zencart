<?php
/**
 * Start-up for jovepay_handler.php.
 *
 * The same as for Zen Cart's PayPal notifications, which skips the customer login
 * and cart steps: a shop that only members may enter would otherwise send our
 * notifications to its login page. Only the step that reads PayPal's data is left out.
 */
if (!defined('IS_ADMIN_FLAG')) {
  die('Illegal Access');
}

require __DIR__ . '/' . (file_exists(__DIR__ . '/paypal_ipn.core.php') ? 'paypal_ipn' : 'config') . '.core.php';

foreach ($autoLoadConfig as $step => $entries) {
  foreach ($entries as $index => $entry) {
    if (isset($entry['loadFile']) && $entry['loadFile'] === 'init_paypal_ipn_sessions.php') {
      unset($autoLoadConfig[$step][$index]);
    }
  }
}

<?php
// Zen Cart 1.5.7 and older. Newer versions read lang.jovepay.php.
foreach (require __DIR__ . '/lang.jovepay.php' as $name => $text) {
  if (!defined($name)) {
    define($name, $text);
  }
}

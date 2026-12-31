# Changelog

## 1.0.1

- Checkout works again: the order is created first, then the customer is sent to the payment page
- Payment notifications now work on Zen Cart 2.2, and in shops that only members may enter
- Security: payment notifications are refused when the IPN secret is blank
- Security: a notification must match the order's payment method, currency and amount
- Security: orders placed in a currency other than the shop's default are charged, and checked, at the converted total
- JOVEpay is hidden at checkout until both the API key and IPN secret are set. Check both before updating
- Testnet payments are refused when the shop is in live mode
- Checkout parameters are now signed with your IPN secret, so changes made in the customer's browser can be detected
- New settings: paid order status, testnet mode, and payment page theme and language
- The package no longer replaces Zen Cart's PayPal file, ipn_main_handler.php. See readme.txt if you installed 1.0.0 on Zen Cart 2.2

## 1.0.0

- Initial release

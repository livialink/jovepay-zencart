JOVEpay for Zen Cart 1.0.1
Accept cryptocurrency payments in Zen Cart 1.5.5 to 2.2. Needs PHP 7.0 or newer.

INSTALL
1. Upload the included files and folders to your Zen Cart directory, next to index.php.
   From GitHub, use the contents of zencart-1.5 or zencart-2.2. They are the same.
2. In your Zen Cart admin, go to Modules > Payment, select JOVEpay and click Install.
3. Enter your JOVEpay API Key and IPN Secret, from Payment Settings in your JOVEpay dashboard.
   JOVEpay stays hidden at checkout until both are set.
4. Choose the status for orders awaiting payment and for paid orders, then click Update.
5. Optionally, set the payment zone, theme, language and sort order.

HOW IT WORKS
Zen Cart creates the order first, then the customer pays on the JOVEpay page. The order
moves to your "paid" status once JOVEpay confirms the payment. Do not ship before that.
Orders that are never paid keep the "awaiting payment" status, with a comment.

UPGRADE FROM 1.0.0
Upload the files over the old ones, then open JOVEpay under Modules > Payment to add the
new settings. If you installed the Zen Cart 2.2 package, also put back your own
ipn_main_handler.php from your Zen Cart download: version 1.0.0 replaced that PayPal
file with an old copy.

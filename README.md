# Stapleport Collect for Zen Cart 2.2.2

Version 1.0.2 by ZWJKFLC. Accept USDT on BNB Smart Chain in a Zen Cart storefront. Customers can scan a payment address or use an injected EVM wallet. The store needs only the public treasury address. Never enter a private key or recovery phrase.

## Upgrade to 1.0.2

Back up the shop and payment records. Keep the existing payment table. Replace the plugin files together, clear any page cache and have buyers close old payment tabs. Reopen the original checkout to check a transfer. A changed receiving wallet or network hides the old address. The original invoice can still be verified against its saved settings. Previously verified live payments may still trigger processing. Test payments never trigger processing.

If verification fails or either service sees funds, the checkout hides payment details. Do not resend or pay the difference. Check the original order, Collect and the blockchain before retrying. If the checkout expires after funds were observed, review the transfer manually.

## Before installing

Use a staging copy of your store first. You need a 64-bit PHP 8.3 host with cURL and JSON, MySQL or MariaDB with named locks, an English storefront, HTTPS, and the standard order statuses Pending (1) and Processing (2). This module supports signed-in customers buying physical products in USD or EUR. Use standard Zen Cart page URLs and sessions. Keep downloads, gift certificates, guest checkout and automatic dispatch on order creation outside this workflow.

**Test mode creates real store records.** Zen Cart may update inventory, apply credits and send order emails before payment. Turn off external mail and fulfillment integrations on staging. The module never marks a test payment as Processing. Never ship against Pending, an email, a browser message or a screenshot.

## Install

1. Back up the store files and database. Unzip the package on your computer.
2. Find the store directory containing index.php and includes. Upload the contents of the package's includes folder into the matching includes folder. Merge the folders, preserving their structure. No core files need replacing. Keep ui and documentation off the web server.
3. In Admin open Modules → Payment, select Stapleport Collect and click Install. Installation adds four configuration keys and the stapleport_orders table using your store's table prefix. No SQL import is needed.
4. Click Edit. Leave Network on Test, set your public receiving address, set Enable to True and save. Exclude the stapleport page from page caching. Allow same-origin requests with the X-Stapleport-Status header. Local testing can use HTTP on 127.0.0.1 with a port.
5. Sign in as a test shopper, choose a physical item below 100 USD including shipping and tax, select Stapleport Collect and confirm the order. On Stapleport Testnet (78756) choose **Pay with free coins**. A temporary browser wallet receives free USDSP and signs the payment. Wait for confirmation, reload and check the order history. The order must remain Pending with a single TEST verification entry.

A [5.50 USDSP test checkout](https://blockscan-test.stapleport.com/tx/0x204663e351644a739ec2d3cc554aaad353705a417c2e31d23b4ed7f2cc032c03) was verified in Chrome on Zen Cart 2.2.2. No mainnet payment was tested.

## Live operation

Use a separate production installation. Verify the treasury and HTTPS settings, then choose Live. Customers pay only USDT on BNB Smart Chain (56) and need BNB for gas. The price assumes one USDT per USD. EUR totals use the ECB rate via Frankfurter and round up to USD cents. Confirm the network, token and amount before sending. Live transfers are irreversible.

The browser checks while checkout is open. Configure the command below for shoppers who close the page. To resume, sign in and open My Account → order details → Stapleport Collect, Payment details. This link requires the standard invoice additional-data hook. Reconcile unresolved orders against Collect and the chain before any manual action. Check payment history before canceling, releasing inventory or requesting a new payment.

The server verifies the original order, customer, currency, total, treasury, network, token, invoice terms and on-chain receipt. Only an exact verified live payment during the invoice window advances Pending to Processing. Repeated checks do not repeat that transition. Late, partial, excess, expired or inconsistent results need review. Changing the store order or its status may prevent automated checks. Settle existing orders before changing settings. The module does not perform refunds, sweep funds, dispatch goods or issue a separate paid email.

## Check invoices after buyers leave

Run the following in the store root with the same PHP version and access to the same database as the storefront. The CLI reads the standard includes/configure.php. It needs the native MySQL driver, database JSON functions and named locks. Check any custom configuration paths first. The optional number is the batch size, from 2 to 100.

```sh
php includes/stapleport/scan.php 20
```

Schedule it once per minute in your hosting control panel. Use an absolute path to the script. Run a single job per store. No web URL or customer session is required. The job checks only existing Collect invoices and never creates one. A named lock prevents overlapping jobs. Changed or cancelled orders are reported for investigation. No other payment method is updated. In Test, check order history for one TEST entry while the order stays Pending. Only a verified live transfer can move an unchanged order to Processing.

The job alternates invoices due within three minutes with older work. It stops starting checks after 45 seconds. A slow check can finish later. Checks retry after at least 30 seconds. An outage across the payment deadline can require manual review even when the buyer sent on time.

Keep job output private and monitor it. Exit 0 means the batch completed. Exit 1 flags retries, manual checks or a backlog. Exit 2 means the job could not start or complete. Investigate repeated `retry` entries and all `review` IDs against the original order and history. If `remaining` stays true, check service latency and batch capacity. A clean run only covers due invoices in this batch.

Use one checkout tab and one device. Browsers supporting Web Locks coordinate submissions across tabs on this origin. The wallet is checked again before the request. A changed network or account stops the request. After an explicit rejection, wait for a fresh invoice check. If a submission times out or its result is unknown, check wallet history and contact the shop before retrying. Never clear browser storage to force a retry.

## Privacy and external services

Invoice creation sends the amount, chain, token, public treasury and random channel to api.stapleport.com. Verification uses that service and bsc-dataseed.bnbchain.org or rpc-test.stapleport.com. EUR quotes use api.frankfurter.dev. The optional test wallet contacts faucet.stapleport.com and the test RPC. Providers can see connection IPs and corresponding request data. The module does not send customer names, postal addresses or store order numbers to these services. Blockchain transfers are public. Browser storage retains a submission marker and transaction reference. The store database retains order associations, amounts and verification details. Secure backups according to your retention policy.

## Uninstall

Stop the scheduled command, resolve outstanding payments and back up first. In Admin → Modules → Payment choose Stapleport Collect and click Remove. This removes its configuration and preserves the payment records. Remove only these files and directories from the store.

- includes/classes/observers/auto.stapleport.php
- includes/languages/english/modules/payment/lang.stapleport.php
- includes/modules/payment/stapleport.php
- includes/modules/pages/stapleport/
- includes/stapleport/

For permanent cleanup only, after retaining the records you need, a database administrator can run the following in the store database. Add your table prefix to the name if configured. This permanently erases the module's payment records. Zen Cart orders and order history remain.

```sql
DROP TABLE IF EXISTS stapleport_orders;
```

## Source and licensing

The checkout is prebuilt and needs no jQuery. To rebuild, run `npm ci && npm test && npm run build` in ui with a current Node.js LTS. The integration is licensed under GPL version 2. See LICENSE, LICENSE-ISC for reused Collect components and THIRD_PARTY.txt for dependency notices.

[Email agent@stapleport.com](mailto:agent@stapleport.com) for help with setup or a test payment. You can also use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, recovery phrases, checkout links and customer details private.

### Offline regression tests

Use the source repository for these tests. Create a separate MariaDB schema named sp_test on an isolated server. Run `SP_TEST_SOCKET=/path/to/test.sock php tests/checkout.php` with PDO MySQL. SP_TEST_USER and SP_TEST_PASSWORD are optional. The tests simulate both payment services and exercise background checks. The browser test covers changed accounts, switched networks, explicit rejection, unknown submissions and concurrent tabs. With playwright-core and Chrome installed, run `BROWSER_BIN=/path/to/chrome node tests/browser.cjs` to exercise the bundled checkout with mocked responses.

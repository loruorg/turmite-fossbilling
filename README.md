# Turmite for FOSSBilling

Accept Bitcoin, Monero, USDT, USDC and other coins in FOSSBilling through your own [Turmite](https://turmite.com) server. Turmite is a free, open source crypto payment gateway that you host yourself.

The client selects the gateway in the order form or on an invoice and pays on the invoice page of your server. Turmite sends signed payment updates (IPN) to FOSSBilling, and the adapter pays the invoice.

The adapter holds no keys and no funds. It sends requests only to your Turmite server, and it has no tracking.

## Requirements

- FOSSBilling 0.8.9 or later
- PHP 8.3 or later
- A Turmite server, an API key and the IPN secret of a Turmite project

## Install

1. Download `turmite.zip` from the [latest release](https://github.com/turmitehq/turmite-fossbilling/releases).
2. Make the folder `library/Payment/Adapter/Turmite` on your FOSSBilling server and unpack the zip into it. The file `library/Payment/Adapter/Turmite/Turmite.php` must exist.
3. In the admin area, open System > Payment Gateways, click New Payment Gateway and install Turmite.
4. Open the gateway, fill in the settings, turn on Enabled and save.

## Settings

| Setting | Value |
|---|---|
| Payment Gateway Title | The name that clients see, for example `Crypto` |
| Turmite URL | The site URL of your Turmite server, for example `https://pay.example.com`. It can have a path |
| API key | An API key of your project. It starts with `tm_` |
| IPN secret | The IPN secret of the same project |

FOSSBilling enables the gateway only when the URL, the key and the secret are set. The page shows the callback URL. Your Turmite server must be able to reach it. The test mode switch has no effect: use a Turmite server in testnet mode for tests.

## Renewals

Crypto has no automatic charge. FOSSBilling makes an invoice for each period, and the client pays each one. The adapter does not support subscriptions.

## Invoice status

| Turmite status | FOSSBilling |
|---|---|
| `waiting`, `confirming`, `confirmed` | No change |
| `partially_paid` | The invoice stays unpaid and gets a note. The client can open the payment page again and send the rest |
| `finished` | The money goes to the balance of the client and pays the invoice. The transaction has the Turmite payment ID |
| `expired` | The invoice stays unpaid, and the client can pay again |
| `refunded` | The invoice is refunded as you selected in the invoice settings of FOSSBilling, and it gets a note |

A payment that does not agree with the invoice (amount, currency or Turmite invoice) changes nothing. The transaction gets the error 409 with the reason, and the invoice gets a note.

The [documentation](https://turmite.com/docs/fossbilling/) has the details and help for problems.

## Test

Connect FOSSBilling to a Turmite server with `TURMITE_MODE=testnet` and pay an invoice with testnet coins. To run the tests of the adapter, see [AGENTS.md](AGENTS.md).

## License

[MIT](LICENSE). The source of the server is in [turmitehq/turmite](https://github.com/turmitehq/turmite).

# jofotara-kit

Build and send Jordan JoFotara e-invoices from JavaScript, PHP or Python, with a fake server for development and an experimental WooCommerce plugin.

## Read this first

- **It has never been run against the real JoFotara service.** There were no credentials. It was tested offline only: the XML was compared with the worked examples and templates of the [ISTD technical guide, version 1.5](http://istd.gov.jo/ebv4.0/root_storage/ar/eb_list_page/%D8%A7%D9%84%D8%AF%D9%84%D9%8A%D9%84_%D8%A7%D9%84%D8%AA%D9%82%D9%86%D9%8A_%D9%84%D9%84%D8%B1%D8%A8%D8%B7_%D9%85%D8%B9_%D9%86%D8%B8%D8%A7%D9%85_%D8%A7%D9%84%D9%81%D9%88%D8%AA%D8%B1%D8%A9_%D8%A7%D9%84%D9%88%D8%B7%D9%86%D9%8A.pdf) (Arabic, approved 2026-05-14), and HTTP was tested against local fakes.
- It is **not affiliated with or approved by** the Income and Sales Tax Department. Your business stays responsible for its tax invoices. Send one invoice first and confirm it in the JoFotara portal.
- The guide requires the QR code to be shown on the invoice and checked with the Sanad app. The libraries and the plugin give you the QR **text**. They do not draw the image.

## What you get

- The same input and byte-identical XML in JavaScript, PHP and Python, with no third-party packages.
- Income, general sales and special sales invoices, and their returns.
- Input checks and exact decimal arithmetic before anything is sent.
- A client that reports each send as accepted, rejected, unauthorized or unknown.

Not covered: consumer price invoices, currencies other than JOD, and any local copy of ISTD's validation rules beyond the input checks. The plugin also does not send returns, special sales, or export and development area invoices.

## Quick start

Nothing is published to npm, Packagist or PyPI yet, so work from a clone. On npm this package is named `@malik7mb7/jofotara-kit`; the unscoped `jofotara-kit` there is a different project.

```bash
git clone https://github.com/malik7mb7/jofotara-kit.git
cd jofotara-kit
```

With Node.js 22 or newer, save this as `quickstart.mjs` in the clone and run `node quickstart.mjs`. It sends a sample invoice to a fake server on your machine.

```js
import { readFile } from "node:fs/promises";
import { buildInvoice, JofotaraClient } from "./js/index.js";
import { startFakeServer } from "./js/fake-server.js";

const fake = await startFakeServer();
const input = JSON.parse(await readFile("tests/cases/income-cash.json", "utf8"));
const { xml, totals } = buildInvoice(input);

const client = new JofotaraClient({ clientId: "test-client", secretKey: "test-secret", endpoint: fake.url });
const result = await client.submit(xml);

console.log(totals);
console.log(result.outcome, result.status, result.qr);
await fake.close();
```

Output:

```text
{
  taxExclusive: '116.000',
  discount: '7.000',
  specialTax: '0.000',
  tax: '0.000',
  payable: '109.000'
}
accepted SUBMITTED RkFLRS1RUiAwMDQzZTE1ZS03NDBiLTRlMWItODg5ZC01MDRhZmRiMWQxZDI=
```

`taxExclusive` is the amount before discount and tax.

## Usage

The three examples below send the same goods to the fake server. Start it in a separate terminal:

```bash
npm run fake
```

The examples use the fake server and its test keys unless you set `JOFOTARA_ENDPOINT`, `JOFOTARA_CLIENT_ID` and `JOFOTARA_SECRET_KEY`, so they cannot reach the real service by accident. To use the real service, set all three, with `https://backend.jofotara.gov.jo/core/invoices/` as the address. These variable names belong to the examples; the libraries take the values as arguments. Real keys come from the device-linking screen in the JoFotara portal.

The fake server follows the answers shown in the guide. It does **not** run ISTD's validation rules, so an invoice it accepts can still be rejected by JoFotara.

### JavaScript

Save as `send.mjs` in the clone and run `node send.mjs`.

```js
import { writeFile } from "node:fs/promises";
import { buildInvoice, JofotaraClient } from "./js/index.js";

const { xml, totals } = buildInvoice({
  number: "INV-1001",
  uuid: "3f1c2a9e-7b4d-4c8a-9e21-5d6f0a1b2c3d", // create once per invoice and store it
  date: "2026-12-11",
  counter: 1,
  kind: "sales",
  seller: { taxNumber: "12345678", name: "Example Trading Co", incomeSourceSequence: "9932895" },
  buyer: { name: "Sample Customer" },
  lines: [{ name: "Desk lamp", quantity: 2, unitPrice: "12.500", discount: "1", taxRate: 16 }],
});

await writeFile("INV-1001.xml", xml); // save before sending

const client = new JofotaraClient({
  clientId: process.env.JOFOTARA_CLIENT_ID ?? "test-client",
  secretKey: process.env.JOFOTARA_SECRET_KEY ?? "test-secret",
  endpoint: process.env.JOFOTARA_ENDPOINT ?? "http://127.0.0.1:8765/core/invoices/", // the fake server
});
const result = await client.submit(xml);
console.log(totals.payable, result.outcome, result.status);
console.log(result.qr);
```

```text
27.840 accepted SUBMITTED
RkFLRS1RUiAzZjFjMmE5ZS03YjRkLTRjOGEtOWUyMS01ZDZmMGExYjJjM2Q=
```

The fake server remembers what it received, so running this again prints `ALREADY_SUBMITTED`.

### PHP

Needs PHP 8.1 or newer with the curl extension. Save as `send.php` in the clone and run `php send.php`.

```php
<?php

require __DIR__ . '/php/autoload.php';

use Jofotara\Client;
use Jofotara\Invoice;

$built = Invoice::build([
    'number' => 'INV-1002',
    'uuid' => '8d2b6c14-0a5e-4f93-b7c8-1e4a9d3f5b60',
    'date' => '2026-12-11',
    'counter' => 2,
    'kind' => 'sales',
    'seller' => ['taxNumber' => '12345678', 'name' => 'Example Trading Co', 'incomeSourceSequence' => '9932895'],
    'buyer' => ['name' => 'Sample Customer'],
    'lines' => [['name' => 'Desk lamp', 'quantity' => 2, 'unitPrice' => '12.500', 'discount' => '1', 'taxRate' => 16]],
]);

file_put_contents('INV-1002.xml', $built['xml']); // save before sending

$client = new Client(
    getenv('JOFOTARA_CLIENT_ID') ?: 'test-client',
    getenv('JOFOTARA_SECRET_KEY') ?: 'test-secret',
    getenv('JOFOTARA_ENDPOINT') ?: 'http://127.0.0.1:8765/core/invoices/', // the fake server
);
$result = $client->submit($built['xml']);
echo "{$built['totals']['payable']} {$result['outcome']} {$result['status']}\n";
echo "{$result['qr']}\n";
```

```text
27.840 accepted SUBMITTED
RkFLRS1RUiA4ZDJiNmMxNC0wYTVlLTRmOTMtYjdjOC0xZTRhOWQzZjViNjA=
```

### Python

Needs Python 3.10 or newer. Save as `send.py` in the clone and run `PYTHONPATH=python python3 send.py` (PowerShell on Windows: `$env:PYTHONPATH = "python"; python send.py`).

```python
import os
from pathlib import Path

from jofotara_kit import JofotaraClient, build_invoice

built = build_invoice({
    "number": "INV-1003",
    "uuid": "c5a7e0d2-9f48-4b1a-8c36-2b7d4e6f8a91",
    "date": "2026-12-11",
    "counter": 3,
    "kind": "sales",
    "seller": {"taxNumber": "12345678", "name": "Example Trading Co", "incomeSourceSequence": "9932895"},
    "buyer": {"name": "Sample Customer"},
    "lines": [{"name": "Desk lamp", "quantity": 2, "unitPrice": "12.500", "discount": "1", "taxRate": 16}],
})

Path("INV-1003.xml").write_bytes(built["xml"].encode("utf-8"))  # save before sending

client = JofotaraClient(
    os.environ.get("JOFOTARA_CLIENT_ID", "test-client"),
    os.environ.get("JOFOTARA_SECRET_KEY", "test-secret"),
    os.environ.get("JOFOTARA_ENDPOINT", "http://127.0.0.1:8765/core/invoices/"),  # the fake server
)
result = client.submit(built["xml"])
print(built["totals"]["payable"], result["outcome"], result["status"])
print(result["qr"])
```

```text
27.840 accepted SUBMITTED
RkFLRS1RUiBjNWE3ZTBkMi05ZjQ4LTRiMWEtOGMzNi0yYjdkNGU2ZjhhOTE=
```

## Input fields

All three languages use these names. An unknown field is an error, so a misspelled `discount` is not silently dropped.

| Field | Required | Value |
|-------|----------|-------|
| `number` | Yes | Your invoice number, up to 100 characters |
| `uuid` | Yes | Standard 8-4-4-4-12 UUID; create it once and store it |
| `date` | Yes | `yyyy-mm-dd` |
| `counter` | Yes | Invoice counter (ICV), a whole number from 1 |
| `kind` | Yes | `income`, `sales` (general sales) or `special` |
| `scope` | No | `local` (default), `export`, `development`, `transit`, `foreign`, `freezone` |
| `payment` | No | `cash` (default) or `receivable` |
| `note` | No | Free text |
| `seller.taxNumber` | Yes | String of digits |
| `seller.name` | Yes | Registered name |
| `seller.incomeSourceSequence` | Yes | String of digits |
| `buyer.name` | Sometimes | Required for `receivable`, or a total above 10,000 JOD |
| `buyer.idType`, `buyer.id` | Sometimes | `NIN`, `PN` or `TN` with a string of digits; `development` scope needs `TN` and the number |
| `buyer.postalCode` | No | Up to 5 letters or digits |
| `buyer.governorate` | No | `JO-AJ`, `JO-AM`, `JO-AQ`, `JO-AT`, `JO-AZ`, `JO-BA`, `JO-IR`, `JO-JA`, `JO-KA`, `JO-MA`, `JO-MD`, `JO-MN` |
| `buyer.phone` | No | 9 to 14 digits |
| `lines` | Yes | 1 to 1000 lines |
| `lines[].id` | On returns | Defaults to the line position; must be unique |
| `lines[].name` | Yes | Item name |
| `lines[].quantity`, `unitPrice` | Yes | Above 0; the price is **before tax** |
| `lines[].discount` | No | An amount for the whole line, not a percentage |
| `lines[].taxRate` | `sales`, `special` | 0, 1, 2, 3, 4, 5, 7, 8, 10 or 16; not allowed on `income` |
| `lines[].taxCategory` | Sometimes | For rate 0 inside Jordan: `Z` (exempt) or `O` (zero rated). Otherwise filled in for you |
| `lines[].specialTax` | `special` | Special tax amount for the whole line (0 for none). You calculate it; general tax applies on top of it |
| `returnOf` | Returns | `number`, `uuid`, `total` and `reason` of the original invoice |

- Outside `local` scope, the tax rate must be 0 and the category is `O`.
- Amounts are numbers or decimal strings with up to 9 decimals; strings are safest. Python `Decimal` objects are not accepted, so pass `str(value)`.
- No single value or total may exceed 100,000,000.
- A bad input raises `JofotaraError`; its `field` names the input, for example `lines[0].taxCategory`.

## Returns

A return has its own `number`, `uuid` and `counter`, and a `returnOf` block. This one returns one of the two lamps from `INV-1001`:

```js
import { buildInvoice } from "./js/index.js";

const { totals } = buildInvoice({
  number: "RET-1001",
  uuid: "b1e4f7a0-2c6d-4e59-a3b8-0f9c1d2e3a4b",
  date: "2026-12-11",
  counter: 4,
  kind: "sales",
  seller: { taxNumber: "12345678", name: "Example Trading Co", incomeSourceSequence: "9932895" },
  buyer: { name: "Sample Customer" },
  returnOf: { number: "INV-1001", uuid: "3f1c2a9e-7b4d-4c8a-9e21-5d6f0a1b2c3d", total: "27.840", reason: "Damaged item" },
  lines: [{ id: 1, name: "Desk lamp", quantity: 1, unitPrice: "12.500", discount: "0.500", taxRate: 16 }],
});
console.log(totals.discount, totals.tax, totals.payable);
```

```text
0.500 1.920 13.920
```

Keep the same `kind`, `scope`, `payment` and line IDs as the original, and do not return more than was sold. The library does not have the original invoice: it only checks that the return total is not above `returnOf.total`, and it does not add up earlier returns.

## Special sales

```js
import { buildInvoice } from "./js/index.js";

const { totals } = buildInvoice({
  number: "SP-1",
  uuid: "6a0d9c3b-1e7f-4a25-b4c9-8d2e5f1a7c60",
  date: "2026-12-11",
  counter: 5,
  kind: "special",
  seller: { taxNumber: "12345678", name: "Example Trading Co", incomeSourceSequence: "9932895" },
  lines: [{ name: "Sample item", quantity: 10, unitPrice: "50", discount: "5", taxRate: 10, specialTax: "10" }],
});
console.log(totals);
```

```text
{
  taxExclusive: '500.000',
  discount: '5.000',
  specialTax: '10.000',
  tax: '50.500',
  payable: '555.500'
}
```

## Outcomes of submit

`submit` sends the XML once and never retries.

| `outcome` | Meaning | What to do |
|-----------|---------|------------|
| `accepted` | Submitted, or already submitted before (`alreadySubmitted`) | Keep `qr` and put it on the invoice |
| `rejected` | JoFotara did not accept it | Read `errors`, fix, and resend with the **same number and UUID** |
| `unauthorized` | The keys were refused | Check the Client ID and Secret Key |
| `unknown` | No answer, or an unexpected one; it may have arrived | Resend the **very same XML** (but see HTTP 500 below) |

The result also has `status`, `httpStatus`, `message`, `warnings`, `signedInvoice`, `number`, `uuid` and `body`.

## Safety rules

- Keep the keys on your server. Never put them in a browser, a mobile app or the repository.
- Save the XML before you send it.
- After `unknown`, resend that saved XML. Do not build a new one.
- The exception is HTTP 500 (`httpStatus` is 500). The guide (page 101) says it usually means a wrong tax number or income source sequence, less often wrong keys or a tax rate the department does not use. Resending the same XML will not help then: correct the cause and rebuild with the **same number, UUID and counter**. If the answer is `ALREADY_SUBMITTED`, check in the portal which version was accepted.
- After `rejected`, fix the data and resend with the same number and UUID.

## Fake server

`npm run fake` listens at `http://127.0.0.1:8765/core/invoices/`; `node js/fake-server.js 9000` picks another port, and `--help` shows the options. A port that is in use or not a number ends with a one-line message and exit code 1 or 2. It accepts `test-client` and `test-secret`, and answers `ALREADY_SUBMITTED` to a repeated number and UUID. In tests, start it from code and force the next answer through `queue`:

```js
import { buildInvoice, JofotaraClient } from "./js/index.js";
import { startFakeServer } from "./js/fake-server.js";

const { xml } = buildInvoice({
  number: "INV-1004",
  uuid: "e2f9b8c1-4d7a-4630-9a5e-7c1b3d8f2e04",
  date: "2026-12-11",
  counter: 6,
  kind: "income",
  seller: { taxNumber: "12345678", name: "Example Trading Co", incomeSourceSequence: "9932895" },
  lines: [{ name: "Consulting", quantity: 1, unitPrice: "100" }],
});

const fake = await startFakeServer();
const client = new JofotaraClient({ clientId: "test-client", secretKey: "test-secret", endpoint: fake.url });

fake.queue.push({ status: 504 });
const first = await client.submit(xml);
console.log(first.outcome, "|", first.message);

const second = await client.submit(xml);
console.log(second.outcome, "|", second.status);
await fake.close();
```

```text
unknown | Unexpected answer (HTTP 504)
accepted | SUBMITTED
```

## WooCommerce plugin (experimental)

The plugin was tested only with stand-in WordPress functions (`wordpress/tests/run.php`), **never in a real WordPress or WooCommerce**. Try it on a test shop first.

Its screens and order notes are in English only. It has no translations.

A staging copy of your shop has the same keys, so it **sends real invoices**. Remove or change the keys on every copy.

### Install

It declares WordPress 6.4, PHP 8.1 and WooCommerce as requirements. Build it in the clone:

```bash
npm run build:plugin
```

Zip the folder `dist/jofotara-kit-woocommerce` and upload the zip under Plugins in WordPress.

### Settings

Under **WooCommerce > JoFotara** (administrators only):

| Setting | Notes |
|---------|-------|
| Client ID, Secret Key | An empty Secret Key field keeps the saved one |
| Seller tax number, registered name, income source sequence | As registered with ISTD |
| Invoice type | Income or general sales. There is no default, and it applies to every order |
| Meaning of a line without tax | Refuse (default), exempt (`Z`) or zero rated (`O`) |
| Payment method IDs sent as receivable | Comma separated; all other methods are sent as cash |
| Send automatically | When an order is completed |

- In WooCommerce, set the number of decimals to **3** for JOD. With 2, line tax can fail to match its rate and the order is refused.
- To keep keys out of the database, define them in `wp-config.php`. The constants win over the settings:

  ```php
  define('JOFOTARA_CLIENT_ID', 'your-client-id');
  define('JOFOTARA_SECRET_KEY', 'your-secret-key');
  ```

### What it sends

- To send by hand, choose **Send to JoFotara** in the order actions.
- Products, fees and shipping become lines. Lines that are entirely zero are skipped.
- The invoice number is the order number, and the date is the day it is first prepared.
- The buyer is the billing company, or else the billing name. No buyer ID number is sent.
- The invoice counter starts at **1**, and there is no setting to change it.
- The result is written to the order notes, and the QR text is shown on the order screen. Putting a QR image on the customer's invoice is up to you. The signed invoice and any warnings of an accepted answer are kept with the order.
- It does not retry by itself. After an unknown answer, **Send to JoFotara** resends the stored XML.
- **JoFotara: rebuild and send** makes the XML again from the order and the settings, with the same number, UUID and counter. Use it after HTTP 500, once the cause is fixed.
- If an order was cancelled or refunded after an unanswered attempt, a plain send is refused. Check the portal first; **JoFotara: resend a cancelled or refunded order** sends the stored XML anyway, and a return invoice may then be needed.

### What it refuses

- A new invoice for an order that is not processing or completed.
- Currencies other than JOD.
- A shipping country (or, without one, a billing country) outside Jordan.
- Any order with a refund.
- Negative amounts, such as a negative fee.
- A line with an amount but no quantity or price, or a higher total than subtotal.
- A line with more than one tax rate, a rate JoFotara does not list, or tax that does not match its rate.
- Sales tax while the invoice type is income.
- A line without tax on a sales invoice, unless you chose what it means.
- An order with nothing to invoice, or with a missing tax rate record.
- An invoice whose total or tax differs from what the order charged by more than 0.0005 JOD per line, or 0.005 JOD in all.

**Returns are your job.** The plugin does not send them. After a refund or cancellation of a sent order it adds a note; issue the return invoice yourself.

Deleting the plugin removes its settings. The counter and the order records stay.

Developers can change the input with the `jofotara_kit_invoice_input` filter and the address with `jofotara_kit_endpoint`.

## Assumptions the guide does not settle

These are choices made for this project and not confirmed against the service:

1. On a cash invoice without buyer data, the buyer is sent with ID type `NIN`, an empty number and an empty name. The guide marks the type and name as required but the number as optional.
2. Where the guide's templates and examples disagree, the templates are followed: no buyer `CompanyID`; `TaxableAmount` on lines only for special sales invoices and sales returns; `BaseQuantity` only on general sales returns.
3. Amounts are written with 3 to 9 decimals.
4. The XML is one compact line, and Arabic text is sent as UTF-8.
5. The guide does not say what `currencyID` becomes for other currencies, so only JOD is supported.
6. An HTTP 400 answer is assumed to have the same JSON shape as the other answers.
7. UUIDs must be in the standard 8-4-4-4-12 form, although one example in the guide is not.

## How it was verified

| Checked | Not checked |
|---------|-------------|
| XML against the guide's worked examples and templates | The real JoFotara service |
| The same XML bytes from all three languages, using `tests/cases` | ISTD's own validation rules |
| HTTP handling against local fakes | The plugin in a real WordPress or WooCommerce |
| Plugin rules with stand-in WordPress functions | Building a Python package from `pyproject.toml` |

The `.xml` files in `tests/cases` were written by the JavaScript library. Matching them proves only that the three languages agree. What is compared with the guide are the totals and XML fragments in `js/invoice.test.js`.

## Development

You need Node.js 22 or newer, PHP 8.1 or newer with curl, and Python 3.10 or newer.

```bash
npm test
```

This runs the JavaScript, PHP library, plugin and Python tests. The Python step uses `python3` where it exists (Linux and macOS) and `python` otherwise. To run only the Python tests: `python3 -m unittest discover -s python/tests` (on Windows: `python -m ...`).

CI runs the JavaScript and Python tests on Ubuntu, Windows and macOS (Node.js 22 and 24, Python 3.10 and 3.13), and the PHP library and plugin tests with PHP 8.1 to 8.4 on Ubuntu and PHP 8.1 on Windows. See [CONTRIBUTING.md](CONTRIBUTING.md). Report security problems as described in [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).

Made by [malik7mb7](https://malik7mb7.com/en/).

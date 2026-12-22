# DHL Express for Fleetbase

<p align="center">
    <img src="assets/dhl-logo.svg" alt="DHL" width="300" />
</p>

<p align="center">
    <strong>DHL Express for Fleetbase: rates, labels, customs papers, tracking, pickups and return labels in Pallet</strong>
</p>

<p align="center">
    Parcel carrier · MyDHL API · Carrier extension for <a href="https://github.com/fleetbase/fleetbase">Fleetbase</a>
</p>

---

Adds DHL Express (MyDHL API) to Pallet as a shipping carrier: rates per DHL product, labels, customs papers, tracking, pickups and return labels.

## What it does

- **Rates.** DHL's products for the lane with their price in the currency DHL bills and the day each arrives. All cartons of the shipment are one request.
- **Booking.** Makes the shipment at DHL: one waybill number for the shipment, a tracking number per carton (kept on each carton, also when the label is one PDF), the label (PDF, or ZPL for a label printer) and, across a customs border, the commercial invoice. The shipment's price becomes what DHL charged.
- **Customs.** For a shipment that crosses a customs border (not inside one country, not inside the EU) the invoice lines come from the cartons: product, quantity, price, tariff (HS) code and country of origin. Who pays duties and taxes (DAP, DDP and the other incoterms) and the reason for export are what Pallet asks on the ship sheet when the order leaves the country. Products without a tariff code, an origin or a price are named and the booking is refused.
- **Tracking.** By asking DHL (Pallet does so every two hours for parcels). Each checkpoint shows with its place and time; a signature name is kept as proof of delivery, and DHL's signed proof of delivery (PDF) is kept with the shipment's papers once it is delivered.
- **Pickup.** Asks DHL to collect a booked shipment at the warehouse in a time window on one day. The collection can be cancelled from the shipment, and is cancelled when the booking is voided.
- **Return labels.** The customer is the shipper, the warehouse the receiver, billed to the import account; without a chosen product, the cheapest one DHL offers for the way back.
- **Address check.** Whether DHL delivers to a postcode and city, with DHL's own spelling as a suggestion.

## Requirements

- Fleetbase 0.10.0 or above (the carrier framework in `fleetbase/core-api`, `Fleetbase\Carriers`)
- PHP 8.2 or above
- Node.js 22 and pnpm for the console half

No other extension is required. The driver registers with Fleetbase's carrier framework, and the organization's DHL Express account is connected once and used by every module that books with carriers:

| Module | Status |
|---|---|
| Pallet | Supported: ships sales orders with the carrier. |
| Fleet-Ops | Supported: sends orders to the carrier (Connectivity → Carriers, and "Send to a carrier" on the order form). |

## Install

This repository holds both halves of the extension: the PHP package `fleetbase/dhl-api` (`server/`) and the Ember engine `@fleetbase/dhl-engine` (`addon/`).

In a Fleetbase development checkout, clone it beside the other extensions and link it:

```bash
git clone git@github.com:fleetbase/dhl.git packages/dhl
```

```bash
node scripts/package-linker.mjs enable dhl
```

```bash
docker compose exec application composer update fleetbase/dhl-api
```

```bash
docker compose exec application php artisan migrate
```

```bash
cd console && pnpm install
```

The migration adds one table, `dhl_express_shipments`. Restart the console's dev server afterwards so it picks up the new engine. Pallet then lists the carrier under Settings → Carriers as `dhl-express`.

## Connect an account

1. You need a DHL Express account number and MyDHL API keys. DHL issues the keys to account holders: ask your DHL Express account manager or apply on developer.dhl.com (API "DHL Express - MyDHL API"). Test keys only work on DHL's test system.
2. In Pallet: Settings → Carriers → DHL Express → Connect. Enter the API key, the API secret and the export account number. For return labels also enter the import account number. Turn on test mode for test keys.
3. Saving proves the key and secret with DHL. The account number is proven by the first rate: a wrong one shows there as "The account number supplied is invalid".
4. Cartons need a weight and length, width and height (pack station). The warehouse and the order need a phone number and a city. For shipments abroad, products need their tariff (HS) code and country of origin (the product's customs fields).

## What is not supported

- **Cancelling a shipment.** The MyDHL API has no call for it. An unused label is simply not handed over (DHL bills on the first scan). In Pallet, say on the shipment that it was cancelled with DHL.
- **Tracking calls from DHL.** The MyDHL API sends none, so tracking is by asking.
- **A label per carton in PDF.** DHL gives one PDF with a page per carton. On ZPL each carton gets its own label and number.
- Duties and taxes in the price, paperless trade (uploading your own invoice), dangerous goods, Saturday delivery and other extra services apart from insurance and signature, third-party billing, more than one invoice per shipment, landed-cost estimates, DHL Parcel / eCommerce (other APIs).
- **Finding a booking DHL never answered.** DHL cannot be asked by a sender's reference. After a booking that got no answer, the driver refuses to book the same shipment again and says to look in MyDHL+ first.

## How it is built

| | |
|---|---|
| `server/src/Api` | The MyDHL API client and its errors. Knows nothing of Pallet. |
| `server/src/Support/Shipments.php` | Table `dhl_express_shipments`: which waybill a reference became, with DHL's answer (encrypted), so one shipment is never booked twice. No API key is kept in it. |
| `server/src/Carrier/DhlExpressCarrier.php` | The carrier driver, registered with Fleetbase's carrier framework. Knows no module. |
| `addon/` | Registers the carrier with Pallet's screens. It shows nothing of its own: Pallet draws everything from the driver's profile. |

## Tests

```bash
server/tests/lab.sh
```

Runs the tests inside a copy of Pallet's test setup (SQLite, no network): 43 tests against a fake of the MyDHL API that checks the fields DHL requires. The script needs Pallet beside this folder (`packages/pallet`) and, the first time, `VENDOR=` pointing at a copy of Pallet with its dev dependencies installed; see its header.

## Not checked against DHL

DHL's developer site refuses automated reading, so the request and answer shapes come from a public PHP SDK written against MyDHL API specification 3.3.1, not from DHL's own pages. Nothing has been run against DHL's test system: no keys were used. From memory, and to be checked first in the sandbox: the meaning of each checkpoint code, the product code names, the label template names (`ECOM26_84_001`, `ECOM26_84_A4_001`, `ECOM26_A6_002`), the invoice template name (`COMMERCIAL_INVOICE_P_10`), the service codes for insurance (`II`) and signature (`SF`), what DHL answers for tracking before the first scan (taken to be 404), and how a return on an import account has to name its accounts, and DHL's export reason types for Pallet's "repair" (`temporary`), "personal" (`personal_belongings_or_personal_use`) and "other" (`permanent`).

## License and trademarks

Licensed under the GNU Affero General Public License v3.0 or later. See [LICENSE.md](LICENSE.md).

DHL and the DHL logo are trademarks of Deutsche Post AG. They are used here only to name the service this extension connects to. This extension is not made, endorsed or supported by DHL.

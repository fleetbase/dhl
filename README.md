# DHL Express for Fleetbase

Adds DHL Express (MyDHL API) to Pallet as a shipping carrier: rates per DHL product, labels, customs papers, tracking, pickups and return labels.

Not open source. Keep this package out of the open-source repositories.

## What it does

- **Rates.** DHL's products for the lane with their price in the currency DHL bills and the day each arrives. All cartons of the shipment are one request.
- **Booking.** Makes the shipment at DHL: one waybill number for the shipment, a tracking number per carton, the label (PDF, or ZPL for a label printer) and, across a customs border, the commercial invoice. The shipment's price becomes what DHL charged.
- **Customs.** For a shipment that crosses a customs border (not inside one country, not inside the EU) the invoice lines come from the cartons: product, quantity, price, tariff (HS) code and country of origin. Who pays duties and taxes (DAP or DDP) and the reason for export are set on the account and can be changed above the rates. Products without a tariff code, an origin or a price are named and the booking is refused.
- **Tracking.** By asking DHL (Pallet does so every two hours for parcels). Each checkpoint shows with its place and time; a signature name is kept as proof of delivery.
- **Pickup.** Asks DHL to collect a booked shipment at the warehouse in a time window on one day.
- **Return labels.** The customer is the shipper, the warehouse the receiver, billed to the import account; without a chosen product, the cheapest one DHL offers for the way back.
- **Address check.** Whether DHL delivers to a postcode and city, with DHL's own spelling as a suggestion.

## Connect an account

1. You need a DHL Express account number and MyDHL API keys. DHL issues the keys to account holders: ask your DHL Express account manager or apply on developer.dhl.com (API "DHL Express - MyDHL API"). Test keys only work on DHL's test system.
2. In Pallet: Settings → Carriers → DHL Express → Connect. Enter the API key, the API secret and the export account number. For return labels also enter the import account number. Choose who pays duties and taxes and the usual reason for export. Turn on test mode for test keys.
3. Saving proves the key and secret with DHL. The account number is proven by the first rate: a wrong one shows there as "The account number supplied is invalid".
4. Cartons need a weight and length, width and height (pack station). The warehouse and the order need a phone number; the order needs a city. For shipments abroad, products need their tariff (HS) code and country of origin (the product's customs fields).

## What is not supported

- **Cancelling a shipment.** The MyDHL API has no call for it. An unused label is simply not handed over (DHL bills on the first scan). In Pallet, say on the shipment that it was cancelled with DHL.
- **Tracking calls from DHL.** The MyDHL API sends none, so tracking is by asking.
- **Cancelling a pickup from the console.** The driver can (`cancelPickup`), Pallet has no button for it yet. Cancel in MyDHL+ or by phone.
- **A label per carton in PDF.** DHL gives one PDF with a page per carton. On ZPL each carton gets its own label and number.
- **The signed proof of delivery as a PDF.** The driver can fetch it (`proofOfDelivery`), Pallet has nowhere to keep it yet; the signature name is shown.
- Duties and taxes in the price, paperless trade (uploading your own invoice), dangerous goods, Saturday delivery and other extra services apart from insurance and signature, third-party billing, more than one invoice per shipment, landed-cost estimates, DHL Parcel / eCommerce (other APIs).
- Return labels declare the goods without tariff code and origin, because Pallet does not pass them for returns yet.

## How it is built

| | |
|---|---|
| `server/src/Api` | The MyDHL API client and its errors. Knows nothing of Pallet. |
| `server/src/Support/Shipments.php` | Table `dhl_express_shipments`: which waybill a reference became, with DHL's answer (encrypted), so one shipment is never booked twice. No API key is kept in it. |
| `server/src/Pallet/DhlExpressCarrier.php` | The carrier driver. Registered only when Pallet is installed. |
| `addon/` | The two customs choices above the rates. Everything else is drawn by Pallet from the driver's profile. |

## Tests

```bash
server/tests/lab.sh
```

Runs the tests inside a copy of Pallet's test setup (SQLite, no network): 43 tests against a fake of the MyDHL API that checks the fields DHL requires. See the script's header for the two folders it needs.

## Not checked against DHL

DHL's developer site refuses automated reading, so the request and answer shapes come from a public PHP SDK written against MyDHL API specification 3.3.1, not from DHL's own pages. Nothing has been run against DHL's test system: no keys were used. From memory, and to be checked first in the sandbox: the meaning of each checkpoint code, the product code names, the label template names (`ECOM26_84_001`, `ECOM26_84_A4_001`, `ECOM26_A6_002`), the invoice template name (`COMMERCIAL_INVOICE_P_10`), the service codes for insurance (`II`) and signature (`SF`), what DHL answers for tracking before the first scan (taken to be 404), and how a return on an import account has to name its accounts.

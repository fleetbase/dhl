> v0.2.0 ~ "DHL Express as a carrier of Fleetbase"

---
## New

- **DHL Express as a carrier.** The extension registers DHL Express (MyDHL API) with Fleetbase's carrier framework. Connect the account once, under Fleet-Ops › Connectivity › Carriers or Pallet › Settings › Carriers, and every module that works with carriers uses it.
- **Rates and booking.** DHL's products for the lane with price and delivery day; booking gives one waybill, a tracking number per parcel and the label as PDF (4 × 6 in, A4, A6) or ZPL.
- **Customs papers.** Across a customs border the commercial invoice is made from the parcels' contents, with the incoterm and the reason for export. Products missing a tariff code, an origin or a price are named before anything is booked.
- **Tracking, pickups and returns.** Checkpoints and DHL's signed proof of delivery, pickups at the warehouse (and cancelling them), return labels on the import account, and an address check.
- **In the Extensions Registry.** Published to registry.fleetbase.io with ready-built console files, so installing it does not rebuild the console.

---
## Upgrading

Requires Fleetbase 0.10.0 (core-api 2.1.0, which carries the carrier framework). Install it from the Extensions page and run the migrations: they add the `dhl_express_shipments` table. Then connect a DHL Express account with your MyDHL API key, secret and account number; turn on test mode for test keys.

---
## Need help?

- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)

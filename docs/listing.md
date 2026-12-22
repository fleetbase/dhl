DHL Express connects your DHL Express account to Fleetbase as a carrier, through DHL's MyDHL API. Fleet-Ops can send orders to DHL and Pallet can ship sales orders with it: rates, labels, customs papers, tracking, pickups and return labels, without leaving Fleetbase.

The account is connected once and every module that works with carriers uses it.

## What it does

- **Rates.** DHL's products for the lane, each with its price in the currency DHL bills and the day it arrives. All parcels of a shipment are priced in one request.
- **Booking and labels.** One waybill number for the shipment and a tracking number per parcel, with the label as a PDF (4 × 6 in, A4 or A6) or as ZPL for a label printer. The shipment's price becomes what DHL charged.
- **Customs papers.** Across a customs border, the commercial invoice is made from the parcels' contents: product, quantity, price, tariff (HS) code and country of origin, with the incoterm and the reason for export. Products missing customs data are named before anything is booked.
- **Tracking.** Fleetbase asks DHL for each shipment's checkpoints, with place and time. The name of who signed and DHL's signed proof of delivery are kept with the shipment.
- **Pickups.** Ask DHL to collect booked shipments at the warehouse in a time window, and cancel the collection again.
- **Return labels.** The customer ships back to the warehouse on your import account.
- **Address check.** Whether DHL delivers to a postcode and city, with DHL's spelling as a suggestion.
- **Test mode.** Use DHL's test system with test keys before going live.

## What you need

- Fleetbase 0.10.0 or later.
- A DHL Express account number and MyDHL API keys. DHL issues the keys to account holders: ask your DHL Express account manager, or apply on developer.dhl.com for "DHL Express - MyDHL API". For return labels, an import account number as well.
- Parcels need a weight and dimensions. The sender and the receiver need a city and a phone number. For shipments abroad, products need their tariff code and country of origin.

## What is not supported

- Cancelling a shipment: the MyDHL API has no call for it. An unused label is simply not handed over; DHL bills on the first scan.
- Tracking updates sent by DHL: DHL's API sends none, so Fleetbase asks.
- Duties and taxes in the price, paperless trade, dangerous goods, Saturday delivery, third-party billing, and DHL Parcel or DHL eCommerce.

DHL and the DHL logo are trademarks of Deutsche Post AG, used here only to name the service this extension connects to. This extension is made by Fleetbase, not by DHL.

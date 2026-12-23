<?php

namespace Fleetbase\Dhl\Carrier;

use Fleetbase\Carriers\Account;
use Fleetbase\Carriers\Address;
use Fleetbase\Carriers\AddressCheck;
use Fleetbase\Carriers\BaseCarrier;
use Fleetbase\Carriers\Booking;
use Fleetbase\Carriers\Capability;
use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\CarrierProfile;
use Fleetbase\Carriers\Field;
use Fleetbase\Carriers\Label;
use Fleetbase\Carriers\Parcel;
use Fleetbase\Carriers\ParcelItem;
use Fleetbase\Carriers\Pickup;
use Fleetbase\Carriers\Rate;
use Fleetbase\Carriers\Requirement;
use Fleetbase\Carriers\ShipmentRequest;
use Fleetbase\Carriers\Tracking;
use Fleetbase\Carriers\TrackingEvent;
use Fleetbase\Carriers\TrackingStatus;
use Fleetbase\Dhl\Api\DhlException;
use Fleetbase\Dhl\Api\MyDhlClient;
use Fleetbase\Dhl\Support\Shipments;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * DHL Express for Pallet, through the MyDHL API: a parcel carrier. Rates per DHL product, a booking that brings the
 * waybill number, a label and (across a customs border) the commercial invoice, tracking by asking, a pickup at the
 * warehouse, and a return label on the import account.
 *
 * Two things the MyDHL API does not have, so this driver does not claim them: a shipment cannot be cancelled through
 * it (an unused label is simply not handed over; DHL bills on the first scan), and it sends no tracking calls.
 */
class DhlExpressCarrier extends BaseCarrier
{
    public const KEY = 'dhl-express';

    /** The label sizes Pallet offers and DHL's template for each. */
    public const TEMPLATES = ['4x6' => 'ECOM26_84_001', 'A4' => 'ECOM26_84_A4_001', 'A6' => 'ECOM26_A6_002'];

    private const SIZES = [['code' => '4x6', 'name' => '4 × 6 in (100 × 150 mm)'], ['code' => 'A4', 'name' => 'A4 sheet'], ['code' => 'A6', 'name' => 'A6 (105 × 148 mm)']];

    /** Pallet's reasons why goods leave the country ({@see ShipmentRequest::EXPORT_REASONS}) as DHL names them: [its type, the word on the invoice]. */
    public const EXPORT_REASONS = [
        'sale'   => ['commercial_purpose_or_sale', 'Sale'], 'gift' => ['gift', 'Gift'], 'sample' => ['sample', 'Sample'], 'return' => ['return', 'Return'],
        'repair' => ['temporary', 'Repair'], 'personal' => ['personal_belongings_or_personal_use', 'Personal use'], 'other' => ['permanent', 'Permanent export'],
    ];

    /** Goods move without a customs declaration between these. */
    private const EU = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE'];

    /** DHL's checkpoint codes and what each means for Pallet. A code that is not here is "on its way". */
    public const CHECKPOINTS = [
        'PU' => TrackingStatus::IN_TRANSIT, 'PL' => TrackingStatus::IN_TRANSIT, 'DF' => TrackingStatus::IN_TRANSIT, 'AF' => TrackingStatus::IN_TRANSIT, 'AR' => TrackingStatus::IN_TRANSIT, 'TR' => TrackingStatus::IN_TRANSIT,
        'CC' => TrackingStatus::IN_TRANSIT, 'CR' => TrackingStatus::IN_TRANSIT, 'IC' => TrackingStatus::IN_TRANSIT, 'RR' => TrackingStatus::IN_TRANSIT, 'FD' => TrackingStatus::IN_TRANSIT, 'AD' => TrackingStatus::IN_TRANSIT,
        'PD' => TrackingStatus::IN_TRANSIT, 'WC' => TrackingStatus::OUT_FOR_DELIVERY,
        'OK' => TrackingStatus::DELIVERED, 'DD' => TrackingStatus::DELIVERED,
        'OH' => TrackingStatus::EXCEPTION, 'NH' => TrackingStatus::EXCEPTION, 'BA' => TrackingStatus::EXCEPTION, 'CA' => TrackingStatus::EXCEPTION, 'RD' => TrackingStatus::EXCEPTION, 'UD' => TrackingStatus::EXCEPTION,
        'CD' => TrackingStatus::EXCEPTION, 'ND' => TrackingStatus::EXCEPTION, 'CM' => TrackingStatus::EXCEPTION, 'SS' => TrackingStatus::EXCEPTION, 'MS' => TrackingStatus::EXCEPTION, 'DM' => TrackingStatus::EXCEPTION, 'TD' => TrackingStatus::EXCEPTION,
        'RT' => TrackingStatus::RETURNED,
    ];

    /** The carrier's mark as a square image, read once from the extension's own assets. */
    private static function logo(): ?string
    {
        static $logo = false;
        if ($logo === false) {
            $bytes = @file_get_contents(__DIR__ . '/../../assets/dhl-icon.svg');
            $logo  = $bytes ? 'data:image/svg+xml;base64,' . base64_encode($bytes) : null;
        }

        return $logo;
    }

    public function profile(): CarrierProfile
    {
        return new CarrierProfile(
            key: self::KEY,
            name: 'DHL Express',
            kind: CarrierProfile::PARCEL,
            logo: self::logo(),
            capabilities: [Capability::RATES, Capability::BOOK, Capability::LABELS, Capability::TRACK, Capability::PICKUP, Capability::PICKUP_CANCEL, Capability::RETURNS, Capability::ADDRESS, Capability::PROOF, Capability::CUSTOMS, Capability::MULTI_PARCEL],
            fields: [
                Field::text('api_key', 'API key')->required()->help('The MyDHL API key DHL issued (its "username").'),
                Field::secret('api_secret', 'API secret')->required(),
                Field::text('account_number', 'Export account number')->required()->placeholder('9 digits')->help('The DHL Express account outgoing shipments are billed to.'),
                Field::text('import_account_number', 'Import account number')->help('Needed for return labels: DHL bills a return to an import account. Leave empty if you have none.'),
            ],
            // DHL's global product codes; the rates name each product as DHL does for the lane
            services: [
                ['code' => 'P', 'name' => 'Express Worldwide'], ['code' => 'D', 'name' => 'Express Worldwide (documents)'], ['code' => 'U', 'name' => 'Express Worldwide (EU)'], ['code' => 'N', 'name' => 'Express Domestic'],
                ['code' => 'Y', 'name' => 'Express 12:00'], ['code'     => 'T', 'name' => 'Express 12:00 (documents)'], ['code' => 'E', 'name' => 'Express 9:00'], ['code' => 'K', 'name' => 'Express 9:00 (documents)'],
                ['code' => 'H', 'name' => 'Economy Select'], ['code'    => 'W', 'name' => 'Economy Select (EU)'], ['code' => '1', 'name' => 'Express Domestic 12:00'], ['code' => 'I', 'name' => 'Express Domestic 9:00'], ['code' => 'G', 'name' => 'Domestic Economy Select'],
            ],
            // postcodes are not asked for: Hong Kong, the Emirates and others have none
            requires: [Requirement::PARCEL_WEIGHT, Requirement::PARCEL_DIMENSIONS, Requirement::FROM_CITY, Requirement::FROM_PHONE, Requirement::TO_CITY, Requirement::TO_PHONE],
            labelFormats: [Label::PDF, Label::ZPL],
            labelSizes: self::SIZES,
            hasSandbox: true,
            description: 'International and domestic express parcels, with labels, customs papers and tracking.',
            help: 'DHL issues MyDHL API keys to account holders: ask your DHL Express account manager or apply on developer.dhl.com. Test keys work only with test mode on.',
            helpUrl: 'https://developer.dhl.com/api-reference/dhl-express-mydhl-api',
            timeout: 25,
        );
    }

    /* ── Talking to DHL ───────────────────────────────────────────────── */

    public function client(Account $account): MyDhlClient
    {
        $key    = trim((string) $account->credential('api_key', ''));
        $secret = (string) $account->credential('api_secret', '');
        if ($key === '' || $secret === '') {
            throw CarrierException::credentials('This DHL Express account has no API key and secret.');
        }

        return new MyDhlClient($key, $secret, $account->isSandbox, $account->timeout);
    }

    private static function number(Account $account, bool $isImport = false): string
    {
        $number = preg_replace('/\s+/', '', (string) $account->credential($isImport ? 'import_account_number' : 'account_number', ''));
        if ($number === '') {
            throw $isImport ? CarrierException::refused('DHL bills a return to an import account, and this account has none. Add the import account number to the DHL Express account.') : CarrierException::credentials('This DHL Express account has no account number.');
        }

        return $number;
    }

    /** DHL's failures in the words and kinds Pallet shows. */
    public static function refusal(DhlException $failed): CarrierException
    {
        $context = ['status' => $failed->status, 'details' => $failed->details];
        if ($failed->isCredentials()) {
            return CarrierException::credentials($failed->status === 403 ? 'DHL does not allow these keys to do this. Ask DHL whether the API key is active for this account.' : 'DHL did not accept the API key and secret. Check them, and whether test mode fits the keys.', $context);
        }
        if ($failed->isTemporary()) {
            return CarrierException::unavailable($failed->status === 429 ? 'DHL is asked too often right now. Try again in a minute.' : 'DHL did not answer. Try again in a moment.', $context, $failed);
        }
        // DHL's own sentence, then the lines that name the field; its numbering ("998: ") says nothing to a person
        $clean = fn (string $line) => trim(preg_replace('/^\s*#?\/?[\w\/\.\[\]]*:\s*(?=\S)|^\d{3,6}:\s*/', '', $line) ?: $line);
        $lines = array_values(array_unique(array_filter(array_map($clean, array_slice($failed->details, 0, 4)))));
        $said  = rtrim($clean($failed->getMessage()), '. ');
        $said  = $said === '' || str_starts_with($said, 'HTTP ') || stripos($said, 'Please check your payload') !== false || stripos($said, 'Multiple problems found') !== false ? '' : $said;

        return CarrierException::refused('DHL refused: ' . (implode('; ', array_filter([$said, ...$lines])) ?: "the request (HTTP {$failed->status})") . '.', $context);
    }

    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private function ask(callable $call): mixed
    {
        try {
            return $call();
        } catch (DhlException $failed) {
            throw self::refusal($failed);
        }
    }

    /* ── The account ──────────────────────────────────────────────────── */

    /**
     * Asks DHL something harmless. The MyDHL API has no "who am I": a place DHL certainly delivers to is looked up,
     * which proves the key and secret. The account number is only proven by the first rate.
     */
    public function test(Account $account): ?string
    {
        $client = $this->client($account);
        $number = self::number($account);
        try {
            $client->validateAddress('delivery', 'DE', '53113', 'Bonn');
        } catch (DhlException $failed) {
            if ($failed->isCredentials() || $failed->isTemporary()) {
                throw self::refusal($failed);
            }
            // the keys were read and the question refused: the keys are fine
        }

        return "Account {$number}" . ($account->isSandbox ? ' · test mode' : '');
    }

    /* ── What a shipment is, for DHL ──────────────────────────────────── */

    public static function isDeclarable(Address $from, Address $to): bool
    {
        $one   = strtoupper((string) $from->country);
        $other = strtoupper((string) $to->country);

        return $one !== '' && $other !== '' && $one !== $other && !(in_array($one, self::EU, true) && in_array($other, self::EU, true));
    }

    /** When the parcels are ready, in the sender's own time: DHL refuses a time that has passed. */
    private static function planned(ShipmentRequest $request): Carbon
    {
        $zone  = $request->from->timezone ?: config('app.timezone', 'UTC');
        $soon  = Carbon::now($zone)->addMinutes(15);
        $asked = $request->readyFrom?->copy()->setTimezone($zone);
        if (!$asked && $request->shipOn) {
            $day   = $request->shipOn->copy()->setTimezone($zone);
            $asked = $day->isSameDay($soon) || $day->lt($soon) ? null : $day->setTime(10, 0);
        }

        return $asked && $asked->gt($soon) ? $asked : $soon;
    }

    /** @return array<int, array{weight: float, dimensions: array{length: float, width: float, height: float}}> */
    private static function packages(ShipmentRequest $request, bool $hasReferences = false): array
    {
        return array_values(array_map(fn (Parcel $parcel) => [
            'weight'     => max(0.01, round((float) $parcel->weight, 3)),
            'dimensions' => ['length' => max(1, round((float) $parcel->length, 1)), 'width' => max(1, round((float) $parcel->width, 1)), 'height' => max(1, round((float) $parcel->height, 1))],
        ] + ($hasReferences ? ['customerReferences' => [['value' => Str::limit($parcel->reference, 35, ''), 'typeCode' => 'CU']], 'description' => Str::limit((string) ($parcel->description ?: $parcel->reference), 70, '')] : []), $request->parcels));
    }

    private static function place(Address $address): array
    {
        return ['postalCode' => (string) $address->postcode, 'cityName' => (string) ($address->city ?: $address->state ?: ''), 'countryCode' => strtoupper((string) $address->country)];
    }

    /** An address with its contact, as a shipment and a pickup want it. DHL takes 45 characters a line. */
    private static function party(Address $address): array
    {
        $lines = array_values(array_filter(explode("\n", wordwrap(trim((string) $address->line1), 45, "\n", true))));
        $more  = array_values(array_filter(array_merge(array_slice($lines, 1), explode("\n", wordwrap(trim((string) $address->line2), 45, "\n", true)))));
        $name  = (string) ($address->name ?: $address->company ?: 'Unknown');

        return [
            'postalAddress' => array_filter([
                'addressLine1' => $lines[0] ?? '-', 'addressLine2' => $more[0] ?? null, 'addressLine3' => $more[1] ?? null,
                'cityName'     => (string) ($address->city ?: $address->state ?: ''), 'provinceCode' => $address->state && strlen($address->state) <= 3 ? strtoupper($address->state) : null, 'countryCode' => strtoupper((string) $address->country),
            ], fn ($value) => $value !== null) + ['postalCode' => (string) $address->postcode],
            'contactInformation' => array_filter(['phone' => (string) $address->phone, 'companyName' => Str::limit((string) ($address->company ?: $name), 100, ''), 'fullName' => Str::limit($name, 255, ''), 'email' => $address->email ?: null], fn ($value) => $value !== null),
        ];
    }

    /* ── Rates ────────────────────────────────────────────────────────── */

    /** The price DHL bills in: its `BILLC` line, else the first line that has a price. */
    private function price(array $lines): ?array
    {
        $lines = array_values(array_filter($lines, fn ($line) => is_array($line) && is_numeric($line['price'] ?? null) && (float) $line['price'] > 0 && !empty($line['priceCurrency'])));
        $line  = collect($lines)->firstWhere('currencyType', 'BILLC') ?? ($lines[0] ?? null);

        return $line ? [$this->minor($line['price'], (string) $line['priceCurrency']), strtoupper((string) $line['priceCurrency'])] : null;
    }

    public function rates(Account $account, ShipmentRequest $request): array
    {
        $client       = $this->client($account);
        $isDeclarable = self::isDeclarable($request->from, $request->to);
        $body         = [
            'customerDetails'             => ['shipperDetails' => self::place($request->from), 'receiverDetails' => self::place($request->to)],
            'accounts'                    => [['typeCode' => 'shipper', 'number' => self::number($account, $request->isReturn)]],
            'plannedShippingDateAndTime'  => MyDhlClient::time(self::planned($request)),
            'unitOfMeasurement'           => 'metric',
            'isCustomsDeclarable'         => $isDeclarable,
            // a time after today's cut-off gets tomorrow's products instead of none
            'nextBusinessDay'              => true,
            'returnStandardProductsOnly'   => false,
            'requestAllValueAddedServices' => false,
            'packages'                     => self::packages($request),
        ];
        if ($isDeclarable && $request->value() > 0) {
            $body['monetaryAmount'] = [['typeCode' => 'declaredValue', 'value' => $this->major($request->value(), $request->currency), 'currency' => strtoupper($request->currency)]];
        }
        $answer = $this->ask(fn () => $client->rates($body));
        $rates  = [];
        foreach ((array) ($answer['products'] ?? []) as $product) {
            $price = is_array($product) ? $this->price((array) ($product['totalPrice'] ?? [])) : null;
            if (!$price || empty($product['productCode'])) {
                continue;
            }
            $arrives = rescue(fn () => empty($product['deliveryCapabilities']['estimatedDeliveryDateAndTime']) ? null : Carbon::parse($product['deliveryCapabilities']['estimatedDeliveryDateAndTime'], $request->to->timezone), null, false);
            $days    = data_get($product, 'deliveryCapabilities.totalTransitDays');
            $rates[] = new Rate(
                service: (string) $product['productCode'],
                serviceName: Str::of((string) ($product['productName'] ?? ''))->lower()->title()->replace('Dhl', 'DHL')->toString() ?: ($this->profile()->serviceName((string) $product['productCode']) ?? "DHL product {$product['productCode']}"),
                amount: $price[0],
                currency: $price[1],
                arrivesAt: $arrives,
                transitDays: is_numeric($days) ? (int) $days : null,
                note: $isDeclarable ? 'Duties and taxes are not in this price' : null,
                meta: ['local_product' => $product['localProductCode'] ?? null, 'is_declarable' => $isDeclarable],
            );
        }
        usort($rates, fn (Rate $one, Rate $other) => $one->amount <=> $other->amount);
        if (!$rates) {
            throw CarrierException::refused('DHL Express has no product for these parcels between these two places on that day.');
        }

        return $rates;
    }

    /* ── Booking ──────────────────────────────────────────────────────── */

    /**
     * The export declaration DHL prints the commercial invoice from. Customs wants, for each kind of goods, what it is,
     * what it is worth, where it was made and its tariff code; what is missing is said by product, with where to add it.
     */
    private function declaration(Account $account, ShipmentRequest $request): array
    {
        /** @var ParcelItem[] $items */
        $items = [];
        foreach ($request->parcels as $parcel) {
            foreach ($parcel->items as $item) {
                if ($item instanceof ParcelItem && $item->quantity > 0) {
                    $key         = implode('|', [$item->sku, $item->name, $item->unitValue, $item->hsCode, $item->origin]);
                    $items[$key] = isset($items[$key]) ? new ParcelItem($item->name, $items[$key]->quantity + $item->quantity, $item->sku, $item->unitValue, $item->weight, $item->hsCode, $item->origin, $item->description) : $item;
                }
            }
        }
        if (!$items) {
            throw CarrierException::refused('This shipment crosses a customs border, and its cartons do not say what is in them. Pack the order line by line so DHL can declare the goods.');
        }
        $lacking = ['tariff (HS) code' => [], 'country of origin' => [], 'price' => []];
        foreach ($items as $item) {
            $name                                                                                         = $item->sku ? "{$item->name} ({$item->sku})" : $item->name;
            !preg_match('/^[\d\.\s]{4,14}$/', (string) $item->hsCode) && $lacking['tariff (HS) code'][]   = $name;
            !preg_match('/^[A-Za-z]{2}$/', (string) $item->origin) && $lacking['country of origin'][]     = $name;
            !$request->isReturn && !($item->unitValue > 0) && $lacking['price'][]                         = $name;
        }
        // a return is not held up by a product that lacks code or origin: what is known is declared
        if ($request->isReturn) {
            $lacking = ['price' => []];
        }
        $said = [];
        foreach (array_filter($lacking) as $what => $names) {
            $said[] = implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ' and ' . (count($names) - 5) . ' more' : '') . (count($names) > 1 ? ' have' : ' has') . " no {$what}";
        }
        if ($said) {
            throw CarrierException::refused('DHL needs customs data for this shipment: ' . implode('; ', $said) . '. Add ' . ($lacking['price'] && count(array_filter($lacking)) === 1 ? 'the price on the order' : 'them on the product (customs fields)') . ', then get rates again.');
        }
        [$reason, $word] = self::EXPORT_REASONS[strtolower((string) ($request->exportReason ?: ($request->isReturn ? 'return' : 'sale')))] ?? self::EXPORT_REASONS['sale'];
        $total           = max(1, array_sum(array_map(fn (ParcelItem $item) => $item->quantity, $items)));
        $weight          = (float) $request->weight();
        $lines           = [];
        foreach (array_values($items) as $index => $item) {
            $kilos   = max(0.001, round($item->weight > 0 ? $item->weight * $item->quantity : $weight * $item->quantity / $total, 3));
            $lines[] = array_filter([
                'number'              => $index + 1,
                'description'         => Str::limit($item->description ?: $item->name, 512, ''),
                'price'               => $this->major((int) $item->unitValue, $request->currency),
                'quantity'            => ['value' => $item->quantity, 'unitOfMeasurement' => 'PCS'],
                'commodityCodes'      => $item->hsCode ? [['typeCode' => 'outbound', 'value' => preg_replace('/[^\d]/', '', (string) $item->hsCode)]] : null,
                'exportReasonType'    => $reason,
                'manufacturerCountry' => strtoupper((string) ($item->origin ?: $request->to->country)),
                'weight'              => ['netValue' => $kilos, 'grossValue' => $kilos],
                'customerReferences'  => $item->sku ? [['typeCode' => 'PAN', 'value' => Str::limit($item->sku, 35, '')]] : null,
            ], fn ($value) => $value !== null);
        }

        return [
            'lineItems'        => $lines,
            'invoice'          => ['number' => Str::limit($request->number, 35, ''), 'date' => Carbon::now($request->from->timezone ?: null)->format('Y-m-d'), 'signatureName' => Str::limit((string) ($request->from->company ?: $request->from->name ?: 'Shipper'), 35, '')],
            'exportReason'     => $word,
            'exportReasonType' => $reason,
            'shipmentType'     => 'commercial',
            'placeOfIncoterm'  => Str::limit((string) ($request->to->city ?: $request->to->country), 25, ''),
        ];
    }

    private function body(Account $account, ShipmentRequest $request, string $product, ?string $localProduct): array
    {
        $isDeclarable = self::isDeclarable($request->from, $request->to);
        $format       = strtolower((string) $request->labelFormat) === Label::ZPL ? Label::ZPL : Label::PDF;
        $incoterm     = strtoupper((string) ($request->incoterm ?: 'DAP'));
        $described    = array_values(array_unique(array_filter(array_map(fn (Parcel $parcel) => $parcel->description, $request->parcels))));
        $value        = $request->value();
        $number       = self::number($account, $request->isReturn);
        $content      = [
            'packages'            => self::packages($request, true),
            'isCustomsDeclarable' => $isDeclarable,
            'description'         => Str::limit(implode(', ', $described) ?: 'Goods', 70, ''),
            'incoterm'            => in_array($incoterm, ShipmentRequest::INCOTERMS, true) ? $incoterm : 'DAP',
            'unitOfMeasurement'   => 'metric',
        ];
        if ($isDeclarable) {
            $content['exportDeclaration']     = $this->declaration($account, $request);
            $content['declaredValue']         = $this->major(max(1, $value), $request->currency);
            $content['declaredValueCurrency'] = strtoupper($request->currency);
        }
        $services = [];
        if ($request->insured > 0) {
            $services[] = ['serviceCode' => 'II', 'value' => $this->major($request->insured, $request->currency), 'currency' => strtoupper($request->currency)];
        }
        if ($request->proof === 'signature') {
            $services[] = ['serviceCode' => 'SF'];
        }

        return array_filter([
            'plannedShippingDateAndTime' => MyDhlClient::time(self::planned($request)),
            'pickup'                     => ['isRequested' => false],
            'productCode'                => $product,
            'localProductCode'           => $localProduct ?: null,
            'getRateEstimates'           => true,
            // a return travels on the receiver's (the warehouse's) import account
            'accounts'                   => [['typeCode' => 'shipper', 'number' => $number]],
            'valueAddedServices'         => $services ?: null,
            'outputImageProperties'      => [
                'printerDPI'     => $format === Label::ZPL ? 200 : 300,
                'encodingFormat' => $format,
                'imageOptions'   => array_values(array_filter([
                    ['typeCode' => 'label', 'templateName' => self::TEMPLATES[$request->labelSize] ?? self::TEMPLATES['4x6'], 'isRequested' => true],
                    ['typeCode' => 'waybillDoc', 'isRequested' => false],
                    $isDeclarable ? ['typeCode' => 'invoice', 'templateName' => 'COMMERCIAL_INVOICE_P_10', 'isRequested' => true, 'invoiceType' => $request->isReturn ? 'returns' : 'commercial'] : null,
                ])),
                'splitTransportAndWaybillDocLabels' => true,
                'allDocumentsInOneImage'            => false,
            ],
            'customerDetails'            => ['shipperDetails' => self::party($request->from), 'receiverDetails' => self::party($request->to)],
            'content'                    => $content,
            'customerReferences'         => [['value' => Str::limit($request->number, 35, ''), 'typeCode' => 'CU']],
        ], fn ($value) => $value !== null);
    }

    /** What the booking needs of the request, kept with DHL's answer so `find()` can give the booking again. */
    private function kept(ShipmentRequest $request, string $product): array
    {
        return ['cartons' => array_values(array_map(fn (Parcel $parcel) => $parcel->reference, $request->parcels)), 'product' => $product, 'is_declarable' => self::isDeclarable($request->from, $request->to), 'is_return' => $request->isReturn];
    }

    /** DHL's answer as Pallet's booking: one waybill, a tracking number a piece, the label and the customs invoice. */
    private function booking(array $answer, array $kept): Booking
    {
        $waybill = (string) ($answer['shipmentTrackingNumber'] ?? '');
        $cartons = array_values(array_map('strval', (array) ($kept['cartons'] ?? [])));
        $product = (string) ($kept['product'] ?? 'P');
        $pieces  = [];
        foreach (array_values(array_filter((array) ($answer['packages'] ?? []), 'is_array')) as $index => $piece) {
            if (!empty($piece['trackingNumber']) && isset($cartons[$index])) {
                $pieces[$cartons[$index]] = (string) $piece['trackingNumber'];
            }
        }
        $labels = [];
        foreach ((array) ($answer['documents'] ?? []) as $paper) {
            $content = is_array($paper) ? base64_decode((string) ($paper['content'] ?? ''), true) : false;
            $kind    = strtolower((string) ($paper['typeCode'] ?? ''));
            if ($content === false || $content === '' || !in_array($kind, ['label', 'invoice'], true)) {
                continue;
            }
            $format = strtolower((string) ($paper['imageFormat'] ?? 'pdf'));
            if ($kind === 'invoice') {
                $labels[] = new Label($format === Label::ZPL ? Label::ZPL : Label::PDF, $content, null, null, $waybill, Label::CUSTOMS);
                continue;
            }
            // ZPL is one block a piece, so each carton gets its own label; a PDF is one file with a page a piece
            $blocks = $format === Label::ZPL ? array_values(array_filter(array_map('trim', preg_split('/(?<=\^XZ)/', $content) ?: []))) : [];
            if (count($cartons) > 1 && count($blocks) === count($cartons) && count($pieces) === count($cartons)) {
                foreach ($blocks as $index => $block) {
                    $labels[] = new Label(Label::ZPL, $block, null, $cartons[$index], $pieces[$cartons[$index]], Label::LABEL);
                }
                continue;
            }
            $labels[] = new Label($format === Label::ZPL ? Label::ZPL : Label::PDF, $content, null, count($cartons) === 1 ? $cartons[0] : null, count($cartons) === 1 ? ($pieces[$cartons[0]] ?? $waybill) : $waybill, Label::LABEL);
        }
        $price   = $this->price((array) data_get($answer, 'shipmentCharges', []));
        $arrives = rescue(fn () => empty($answer['estimatedDeliveryDate']['estimatedDeliveryDate']) ? null : Carbon::parse($answer['estimatedDeliveryDate']['estimatedDeliveryDate']), null, false);

        return new Booking(
            reference: $waybill,
            trackingNumber: $waybill,
            trackingUrl: $this->trackingUrl($waybill),
            labels: $labels,
            amount: $price[0] ?? null,
            currency: $price[1] ?? null,
            service: $product,
            arrivesAt: $arrives,
            meta: [
                'product'       => $product,
                'is_declarable' => (bool) ($kept['is_declarable'] ?? false),
                'is_return'     => (bool) ($kept['is_return'] ?? false),
                'warnings'      => array_values(array_filter(array_map('strval', (array) ($answer['warnings'] ?? [])))),
            ],
            // the piece number of each carton: with a PDF, the one file cannot say which page is whose
            parcels: $pieces,
        );
    }

    private function shipment(Account $account, ShipmentRequest $request, string $product, ?string $localProduct): Booking
    {
        $client = $this->client($account);
        // the same reference never becomes a second shipment
        $known = Shipments::find($account->companyUuid, $request->reference);
        if ($known && $known->state === Shipments::BOOKED && ($answer = Shipments::answer($known))) {
            return $this->booking($answer, (array) ($answer['_kept'] ?? $this->kept($request, $product)));
        }
        if ($known) {
            // DHL cannot be asked by a sender's reference, so only a person can say whether it took the first try
            throw CarrierException::refused("An earlier try to book this with DHL got no answer, so there may be a shipment already. Look for reference {$request->number} in MyDHL+ and cancel it there if it exists; then cancel this shipment and ship the order again.");
        }
        $body = $this->body($account, $request, $product, $localProduct);
        Shipments::booking($account->companyUuid, $request->reference, $account->isSandbox);
        try {
            $answer = $client->shipment($body);
        } catch (DhlException $failed) {
            if ($failed->isTemporary()) {
                Shipments::unknown($account->companyUuid, $request->reference);

                throw CarrierException::unavailable("DHL did not answer, so it is not known whether the shipment was booked. Look for reference {$request->number} in MyDHL+ before shipping again.", ['status' => $failed->status], $failed);
            }
            Shipments::forget($account->companyUuid, $request->reference);

            throw self::refusal($failed);
        }
        if (empty($answer['shipmentTrackingNumber'])) {
            Shipments::unknown($account->companyUuid, $request->reference);

            throw CarrierException::unavailable("DHL answered without a waybill number. Look for reference {$request->number} in MyDHL+ before shipping again.");
        }
        $kept = $this->kept($request, $product);
        Shipments::booked($account->companyUuid, $request->reference, (string) $answer['shipmentTrackingNumber'], $answer + ['_kept' => $kept]);

        return $this->booking($answer, $kept);
    }

    /**
     * The booking DHL answered for a reference, when that answer reached this server and Pallet never heard of it.
     * DHL itself cannot be asked by a sender's reference: a try it never answered stays unknown, and `book()` says so.
     */
    public function find(Account $account, string $reference): ?Booking
    {
        $known  = Shipments::find($account->companyUuid, $reference);
        $answer = $known && $known->state === Shipments::BOOKED ? Shipments::answer($known) : [];

        return $answer && isset($answer['_kept']) ? $this->booking($answer, (array) $answer['_kept']) : null;
    }

    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking
    {
        return $this->shipment($account, $request, $rate->service, $rate->meta['local_product'] ?? null);
    }

    /**
     * A label for goods coming back: the customer is the shipper, the warehouse the receiver, and DHL bills the
     * warehouse's import account. Without a service, the cheapest product DHL offers for the way back is taken.
     */
    public function returnLabel(Account $account, ShipmentRequest $request, ?string $service = null): Booking
    {
        self::number($account, true);
        $local = null;
        if (!$service && !Shipments::find($account->companyUuid, $request->reference)) {
            $rate    = $this->rates($account, $request)[0];
            $service = $rate->service;
            $local   = $rate->meta['local_product'] ?? null;
        }

        return $this->shipment($account, $request, (string) ($service ?: 'P'), $local);
    }

    /* ── Tracking ─────────────────────────────────────────────────────── */

    private static function at(array $event): Carbon
    {
        $offset = preg_match('/^[+-]\d{2}:\d{2}$/', (string) ($event['GMTOffset'] ?? '')) ? $event['GMTOffset'] : '+00:00';

        return rescue(fn () => Carbon::parse(trim(($event['date'] ?? '') . 'T' . ($event['time'] ?? '00:00:00')) . $offset), Carbon::now(), false);
    }

    public function track(Account $account, Booking $booking): Tracking
    {
        $client = $this->client($account);
        try {
            $answer = $client->tracking($booking->reference);
        } catch (DhlException $failed) {
            if ($failed->isNotFound()) {
                // DHL knows nothing of a shipment until its data arrived, some time after the label was made
                return new Tracking(TrackingStatus::PENDING, reference: $booking->reference, trackingNumber: $booking->reference);
            }

            throw self::refusal($failed);
        }
        $shipment = collect((array) ($answer['shipments'] ?? []))->first(fn ($one) => is_array($one) && (string) ($one['shipmentTrackingNumber'] ?? '') === $booking->reference) ?? ((array) ($answer['shipments'] ?? []))[0] ?? [];
        $events   = [];
        $signed   = null;
        $seen     = [];
        $read     = function (array $list, ?string $piece) use (&$events, &$signed, &$seen, $booking) {
            foreach ($list as $event) {
                if (!is_array($event) || empty($event['typeCode'])) {
                    continue;
                }
                $at   = self::at($event);
                $code = strtoupper((string) $event['typeCode']);
                $key  = "{$at->timestamp}:{$code}";
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $area       = collect((array) ($event['serviceArea'] ?? []))->first(fn ($one) => is_array($one) && !empty($one['description']));
                $signed     = trim((string) ($event['signedBy'] ?? '')) ?: $signed;
                $events[]   = new TrackingEvent(self::CHECKPOINTS[$code] ?? TrackingStatus::IN_TRANSIT, Str::of((string) ($event['description'] ?? $code))->squish()->toString(), $at, $code, $area ? Str::of((string) $area['description'])->squish()->toString() : null, $piece, "{$booking->reference}:{$key}");
            }
        };
        $read((array) ($shipment['events'] ?? []), null);
        // DHL lists what happened to single pieces apart; only what the shipment's own list does not say is added
        foreach ((array) ($shipment['pieces'] ?? []) as $piece) {
            is_array($piece) && $read((array) ($piece['events'] ?? []), ($piece['trackingNumber'] ?? null) ?: null);
        }
        usort($events, fn (TrackingEvent $one, TrackingEvent $other) => $one->occurredAt->timestamp <=> $other->occurredAt->timestamp);
        $codes  = array_map(fn (TrackingEvent $event) => $event->code, $events);
        $status = match (true) {
            !$events                                                   => TrackingStatus::PENDING,
            in_array('OK', $codes, true), in_array('DD', $codes, true) => TrackingStatus::DELIVERED,
            default                                                    => end($events)->status,
        };
        $arrives = rescue(fn () => empty($shipment['estimatedDeliveryDate']) ? null : Carbon::parse((string) $shipment['estimatedDeliveryDate']), null, false);
        // the signed paper, once it is there; DHL not having it yet is no reason to lose the status
        $paper = $status === TrackingStatus::DELIVERED ? rescue(fn () => $this->proofOfDelivery($account, $booking->reference), null, false) : null;

        return new Tracking(
            status: $status,
            events: $events,
            arrivesAt: $arrives,
            proof: $status === TrackingStatus::DELIVERED && $signed ? ['signed_by' => $signed] : null,
            trackingUrl: $this->trackingUrl($booking->reference),
            reference: $booking->reference,
            trackingNumber: $booking->reference,
            documents: $paper ? [new Label(Label::PDF, $paper, null, null, $booking->reference, Label::PROOF)] : [],
        );
    }

    public function trackingUrl(string $trackingNumber, ?Account $account = null): ?string
    {
        return $trackingNumber === '' ? null : 'https://www.dhl.com/global-en/home/tracking/tracking-express.html?submit=1&tracking-id=' . rawurlencode($trackingNumber);
    }

    /* ── A pickup ─────────────────────────────────────────────────────── */

    public function schedulePickup(Account $account, Address $from, array $bookings, Carbon $readyFrom, Carbon $readyUntil, ?string $note = null): Pickup
    {
        $client = $this->client($account);
        $zone   = $from->timezone ?: $readyFrom->getTimezone();
        $ready  = $readyFrom->copy()->setTimezone($zone);
        $until  = $readyUntil->copy()->setTimezone($zone);
        if ($ready->lt(Carbon::now($zone))) {
            throw CarrierException::refused('The time the parcels are ready has passed. Choose a time from now on.');
        }
        if (!$until->isSameDay($ready)) {
            throw CarrierException::refused('DHL collects within one day: let the window end on the day it starts.');
        }
        $details = [];
        foreach ($bookings as $booking) {
            if (!$booking instanceof Booking) {
                continue;
            }
            $asked    = $booking->request;
            $packages = $asked ? self::packages($asked) : [];
            if (!$packages) {
                throw CarrierException::refused("The booking {$booking->reference} does not say how heavy its parcels are, so DHL cannot be asked to collect it from here. Book the pickup in MyDHL+.");
            }
            $details[] = array_filter([
                'productCode'            => (string) ($booking->meta['product'] ?? $booking->service ?? 'P'),
                'isCustomsDeclarable'    => (bool) ($booking->meta['is_declarable'] ?? false),
                'declaredValue'          => $asked && ($booking->meta['is_declarable'] ?? false) ? $this->major(max(1, $asked->value()), $asked->currency) : null,
                'declaredValueCurrency'  => $asked && ($booking->meta['is_declarable'] ?? false) ? strtoupper($asked->currency) : null,
                'unitOfMeasurement'      => 'metric',
                'shipmentTrackingNumber' => $booking->reference,
                'packages'               => $packages,
            ], fn ($value) => $value !== null);
        }
        if (!$details) {
            throw CarrierException::refused('There is no booking to collect.');
        }
        $answer = $this->ask(fn () => $client->pickup(array_filter([
            'plannedPickupDateAndTime' => MyDhlClient::time($ready),
            'closeTime'                => $until->format('H:i'),
            'location'                 => Str::limit((string) ($from->name ?: 'Reception'), 80, ''),
            'locationType'             => 'business',
            'accounts'                 => [['typeCode' => 'shipper', 'number' => self::number($account)]],
            'specialInstructions'      => $note ? [['value' => Str::limit($note, 80, '')]] : null,
            'remark'                   => $note ? Str::limit($note, 80, '') : null,
            'customerDetails'          => ['shipperDetails' => self::party($from), 'pickupDetails' => self::party($from)],
            'shipmentDetails'          => $details,
        ], fn ($value) => $value !== null)));
        $number = (string) (((array) ($answer['dispatchConfirmationNumbers'] ?? []))[0] ?? ($answer['dispatchConfirmationNumber'] ?? ''));
        if ($number === '') {
            throw CarrierException::unavailable('DHL answered without a pickup confirmation number. Look in MyDHL+ before booking the pickup again.');
        }
        $said  = array_values(array_filter(array_map('strval', (array) ($answer['warnings'] ?? []))));
        $from_ = rescue(fn () => empty($answer['readyByTime']) ? null : Carbon::parse($ready->format('Y-m-d') . ' ' . $answer['readyByTime'], $zone), null, false);

        return new Pickup($number, $from_ ?? $ready, $until, implode(' ', array_filter([$note, ...$said])) ?: null);
    }

    /** Capability::PICKUP_CANCEL. DHL wants the name of who asks and a reason: the sender's name, and a plain one. */
    public function cancelPickup(Account $account, Pickup $pickup, Booking $booking): void
    {
        $client = $this->client($account);
        $who    = $booking->request?->from->name ?: $booking->request?->from->company ?: $account->name ?: 'Warehouse';
        $this->ask(fn () => $client->cancelPickup($pickup->reference, Str::limit($who, 45, ''), 'Not needed any more'));
    }

    /* ── An address ───────────────────────────────────────────────────── */

    /** Whether DHL Express delivers there. It checks postcode and city against its service areas, not the street. */
    public function validateAddress(Account $account, Address $address): AddressCheck
    {
        $client = $this->client($account);
        if (!$address->country || (!$address->postcode && !$address->city)) {
            return new AddressCheck(false, ['DHL needs the country and a postcode or city to say whether it delivers there.']);
        }
        try {
            $answer = $client->validateAddress('delivery', $address->country, $address->postcode, $address->city);
        } catch (DhlException $failed) {
            if ($failed->isCredentials() || $failed->isTemporary()) {
                throw self::refusal($failed);
            }

            return new AddressCheck(false, [self::refusal($failed)->getMessage()]);
        }
        $found = array_values(array_filter((array) ($answer['address'] ?? []), 'is_array'));
        if (!$found) {
            return new AddressCheck(false, ['DHL Express does not know this postcode and city together.']);
        }
        $same  = fn (?string $one, ?string $other) => Str::of((string) $one)->lower()->replace([' ', '-'], '')->toString() === Str::of((string) $other)->lower()->replace([' ', '-'], '')->toString();
        $exact = collect($found)->first(fn (array $one) => $same($one['postalCode'] ?? $address->postcode, $address->postcode) && $same($one['cityName'] ?? $address->city, $address->city));
        $said  = array_values(array_filter(array_map('strval', (array) ($answer['warnings'] ?? []))));
        if ($exact || (!$address->city || !$address->postcode)) {
            return new AddressCheck(true, $said);
        }
        $best = $found[0];

        return new AddressCheck(true, ['DHL writes this place as ' . trim(($best['postalCode'] ?? '') . ' ' . Str::of((string) ($best['cityName'] ?? ''))->lower()->title()) . '.', ...$said], new Address(
            $address->name, $address->company, $address->line1, $address->line2, Str::of((string) ($best['cityName'] ?? $address->city))->lower()->title()->toString(), $address->state, (string) ($best['postalCode'] ?? $address->postcode), strtoupper((string) ($best['countryCode'] ?? $address->country)), $address->phone, $address->email, $address->lat, $address->lng, $address->timezone,
        ));
    }

    /* ── Proof of delivery ────────────────────────────────────────────── */

    /**
     * DHL's electronic proof of delivery as a PDF, once the shipment is delivered. `track()` hands it to Pallet as a
     * paper of the shipment.
     *
     * @return ?string the PDF's bytes
     */
    public function proofOfDelivery(Account $account, string $waybill): ?string
    {
        $client = $this->client($account);
        try {
            $answer = $client->proofOfDelivery($waybill, self::number($account));
        } catch (DhlException $failed) {
            if ($failed->isNotFound()) {
                return null;
            }

            throw self::refusal($failed);
        }
        $paper   = collect((array) ($answer['documents'] ?? []))->first(fn ($one) => is_array($one) && !empty($one['content']));
        $content = $paper ? base64_decode((string) $paper['content'], true) : false;

        return $content === false || $content === '' ? null : $content;
    }
}

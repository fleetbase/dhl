<?php

use Fleetbase\Carriers\Account;
use Fleetbase\Carriers\Address;
use Fleetbase\Carriers\Booking;
use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\Carriers;
use Fleetbase\Carriers\Label;
use Fleetbase\Carriers\Parcel;
use Fleetbase\Carriers\ParcelItem;
use Fleetbase\Carriers\Rate;
use Fleetbase\Carriers\ShipmentRequest;
use Fleetbase\Dhl\Api\DhlException;
use Fleetbase\Dhl\Api\MyDhlClient;
use Fleetbase\Dhl\Carrier\DhlExpressCarrier;
use Fleetbase\Dhl\Support\Shipments;
use Fleetbase\Dhl\Tests\Fakes\FakeDhl;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CarrierDocument;
use Fleetbase\Pallet\Models\CarrierEvent;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\CarrierAccounts;
use Fleetbase\Pallet\Support\CarrierShipping;
use Fleetbase\Pallet\Support\CarrierTracking;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Packing;
use Fleetbase\Pallet\Support\Picking;
use Fleetbase\Pallet\Support\SalesReturns;
use Fleetbase\Pallet\Support\Shipping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/Fakes/FakeDhl.php';

/*
 * The DHL Express carrier inside Pallet, end to end: Pallet's own ship sheet, booking, labels, tracking, pickup and
 * return label run against a fake of the MyDHL API (see Fakes/FakeDhl.php). Nothing is sent anywhere.
 */
beforeEach(function () {
    Mail::fake();
    Notification::fake();
    peopleTables();
    config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
    Cache::flush();
    Carriers::forget();
    Extensions::forget();
    CarrierAccounts::flush();
    Shipments::flush();
    $server = dirname((new ReflectionClass(DhlExpressCarrier::class))->getFileName(), 3);
    Schema::dropIfExists('dhl_express_shipments');
    (require $server . '/migrations/2026_12_18_000002_create_dhl_express_shipments_table.php')->up();
    if (!Schema::hasColumn('places', 'phone')) {
        Schema::table('places', fn ($table) => $table->string('phone')->nullable());
    }
    Carriers::register(DhlExpressCarrier::class);
    $this->api     = (new FakeDhl())->install();
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->place = (string) Str::uuid();
    DB::table('places')->insert(['uuid' => $this->place, 'company_uuid' => $this->company, 'name' => 'Ship DC', 'street1' => '1 Dock Road', 'city' => 'Singapore', 'postal_code' => '608838', 'country' => 'SG', 'phone' => '+6561234567', 'created_at' => now()]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Ship DC', 'code' => 'C' . Str::random(6), 'status' => 'active', 'timezone' => 'Asia/Singapore']);
    DB::table('pallet_warehouses')->where('uuid', $this->warehouse->uuid)->update(['place_uuid' => $this->place]);
    $this->warehouse->refresh();
    // an order picked and packed into one carton with a weight and a size; the product has its customs data
    $this->packed = function (array $shipTo = [], array $customs = ['hs_code' => '8473.30', 'country_of_origin' => 'MY'], array $size = ['length' => 40, 'width' => 30, 'height' => 20]) {
        $product = Product::create(['company_uuid' => $this->company, 'name' => 'Part ' . Str::random(4), 'sku' => 'DH-' . Str::random(8), 'weight' => 2, 'weight_unit' => 'kg', 'unit_cost' => 300, 'meta' => $customs]);
        $bin     = BinLocation::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_number' => 'B-' . Str::random(4), 'barcode' => 'BIN-' . Str::random(6)]);
        $row     = Inventory::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_location_uuid' => $bin->uuid, 'quantity' => 8, 'reserved_quantity' => 0, 'available_quantity' => 8, 'status' => 'active', 'unit_cost' => 300]);
        $order   = SalesOrder::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'currency' => 'SGD', 'status' => 'confirmed', 'allow_partial' => true, 'order_number' => 'SO-' . Str::upper(Str::random(8)),
            'ship_to'                                 => $shipTo + ['name' => 'Erika Muster', 'company' => 'Muster GmbH', 'line' => 'Invalidenstrasse 116', 'city' => 'Berlin', 'postcode' => '10115', 'country' => 'DE', 'phone' => '+493012345678', 'email' => 'erika@example.com']]);
        SalesOrderItem::create(['company_uuid' => $this->company, 'sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => 5, 'quantity_fulfilled' => 0, 'unit_price' => 1000, 'status' => 'pending']);
        $list = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
        Picking::start($list);
        foreach ($list->fresh()->items as $item) {
            $item->update(['located_at' => now(), 'scanned_at' => now()]);
            Picking::pick($list->fresh(), $item->uuid, (int) $item->quantity_requested);
        }
        Picking::complete($list->fresh());
        Packing::start($order->fresh());
        $show = Packing::show($order->fresh());
        foreach ($show['lines'] as $line) {
            Packing::set($order, $show['cartons'][0]['uuid'], $line['key'], $line['picked']);
        }
        $carton = Packing::show($order->fresh())['cartons'][0];
        Packing::edit($order, $carton['uuid'], ['weight' => $carton['expected'], 'status' => 'closed'] + $size);
        Packing::finish($order);

        return [$order->fresh(), $row, $product];
    };
    $this->connect = fn (array $more = [], array $values = []) => CarrierAccounts::save($more + ['carrier' => 'dhl-express', 'is_sandbox' => true, 'values' => $values + ['api_key' => 'dhl_key', 'api_secret' => 'dhl_secret', 'account_number' => '123456789']]);
    $this->rates   = fn (SalesOrder $order, array $data = []) => CarrierShipping::rates($order, Shipping::ready($order), $data);
    $this->ship    = function (SalesOrder $order, string $service = 'P', array $data = []) {
        $rate = collect(($this->rates)($order, $data)['rates'])->firstWhere('service', $service);

        return Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id']] + $data);
    };
    // the driver on its own, for what does not need a shipment
    $this->driver  = Carriers::get('dhl-express');
    $this->account = fn (array $credentials = [], bool $isSandbox = true, array $options = []) => new Account('carrier_account_x', 'dhl-express', $this->company, 'DHL Express', $credentials + ['api_key' => 'dhl_key', 'api_secret' => 'dhl_secret', 'account_number' => '123456789', 'import_account_number' => '951234567'], $isSandbox, $options);
    $this->item    = fn (string $name = 'Laptop stand', int $quantity = 2, ?string $hs = '8473.30', ?string $origin = 'MY', ?int $value = 4500) => new ParcelItem($name, $quantity, 'SKU-' . Str::slug($name), $value, 1.2, $hs, $origin);
    $this->request = fn (array $more = []) => new ShipmentRequest(...$more + [
        'reference' => (string) Str::uuid(), 'number' => 'SO-1001',
        'from'      => Address::fromArray(['name' => 'Ship DC', 'company' => 'Acme Pte Ltd', 'line1' => '1 Dock Road', 'city' => 'Singapore', 'postcode' => '608838', 'country' => 'SG', 'phone' => '+6561234567', 'timezone' => 'Asia/Singapore']),
        'to'        => Address::fromArray(['name' => 'Erika Muster', 'company' => 'Muster GmbH', 'line1' => 'Invalidenstrasse 116', 'city' => 'Berlin', 'postcode' => '10115', 'country' => 'DE', 'phone' => '+493012345678', 'email' => 'erika@example.com']),
        'parcels'   => [new Parcel('CTN-1', 2.5, 40, 30, 20, 9000, 'Laptop stand', [($this->item)()])],
        'currency'  => 'SGD', 'labelFormat' => 'pdf', 'labelSize' => '4x6',
    ]);
    $this->caught = function (callable $call): ?CarrierException {
        try {
            $call();
        } catch (CarrierException $said) {
            return $said;
        }

        return null;
    };
});

afterEach(fn () => Carriers::forget());

/* ── The carrier and its account ─────────────────────────────────────── */

test('dhl: it is a parcel carrier with labels, customs papers, pickups and returns, and no cancelling or calls', function () {
    $profile = $this->driver->profile();
    $page    = CarrierAccounts::page()['carriers'][0];
    expect($profile->key)->toBe('dhl-express')->and($profile->isCourier())->toBeFalse()
        ->and(array_map(fn (string $can) => $profile->can($can), ['rates', 'book', 'labels', 'track', 'pickup', 'returns', 'address_validation', 'proof_of_delivery', 'customs', 'multi_parcel']))->toBe(array_fill(0, 10, true))
        // the MyDHL API can neither cancel a shipment nor call when one moves
        ->and($profile->can('cancel'))->toBeFalse()->and($profile->can('webhooks'))->toBeFalse()
        ->and($profile->serves('SG'))->toBeTrue()->and($profile->serves('BR'))->toBeTrue()
        ->and($profile->labelFormats)->toBe(['pdf', 'zpl'])->and($profile->sizeCodes())->toBe(['4x6', 'A4', 'A6'])
        ->and(array_column($page['fields'], 'type', 'key'))->toBe(['api_key' => 'text', 'api_secret' => 'secret', 'account_number' => 'text', 'import_account_number' => 'text'])
        ->and($page)->kind->toBe('parcel')->has_sandbox->toBeTrue()->and($profile->serviceName('P'))->toBe('Express Worldwide');
});

test('dhl: connecting an account proves the key and secret with DHL, on the test system when test mode is on', function () {
    $account = ($this->connect)();
    expect($account->status)->toBe('connected')->and($account->status_message)->toBe('Account 123456789 · test mode')
        ->and($this->api->calls)->toHaveCount(1)->and($this->api->calls[0])->toMatchArray([0 => 'GET', 1 => 'address-validate', 4 => true])
        ->and(DB::table('carrier_accounts')->where('uuid', $account->uuid)->value('credentials'))->not->toContain('dhl_secret')->and(json_encode(CarrierAccounts::shape($account)))->not->toContain('dhl_secret');
    Http::assertSent(fn ($request) => $request->hasHeader('x-version', MyDhlClient::VERSION) && Str::isUuid($request->header('Message-Reference')[0]) && $request->header('Authorization')[0] === 'Basic ' . base64_encode('dhl_key:dhl_secret'));

    $wrong = CarrierAccounts::save(['values' => ['api_secret' => 'nope']], $account->public_id);
    expect($wrong->status)->toBe('failed')->and($wrong->status_message)->toContain('did not accept the API key and secret');
    // live keys go to the live system; DHL being down is not "wrong keys"
    $live = ($this->connect)(['name' => 'Live', 'is_sandbox' => false]);
    expect($live->status_message)->toBe('Account 123456789')->and(end($this->api->calls)[4])->toBeFalse();
    $this->api->fails['GET address-validate'] = [503, []];
    expect(CarrierAccounts::test($live))->toBeFalse()->and($live->fresh()->status_message)->toContain('DHL did not answer')
        ->and(fn () => CarrierAccounts::save(['carrier' => 'dhl-express', 'name' => 'Half', 'values' => ['api_key' => 'k', 'api_secret' => 's']]))->toThrow(RuntimeException::class, 'Export account number is needed');
});

/* ── Rates ───────────────────────────────────────────────────────────── */

test('dhl: rates are DHL’s products for the lane, in the currency DHL bills, with the day each arrives', function () {
    $account = ($this->connect)();
    [$order] = ($this->packed)();
    $found   = ($this->rates)($order);
    expect($found['failures'])->toBe([])->and(array_column($found['rates'], 'service'))->toBe(['P', 'Y'])->and(array_column($found['rates'], 'service_name'))->toBe(['Express Worldwide', 'Express 12:00'])
        ->and(array_column($found['rates'], 'price'))->toBe([8450, 11225])->and(array_column($found['rates'], 'currency'))->toBe(['SGD', 'SGD'])
        ->and($found['rates'][0])->transit_days->toBe(2)->kind->toBe('parcel')->has_labels->toBeTrue()->note->toBe('Duties and taxes are not in this price')->and($found['rates'][0]['arrives_at'])->not->toBeNull();
    $asked = $this->api->called('POST rates')[0][2];
    expect($asked)->isCustomsDeclarable->toBeTrue()->unitOfMeasurement->toBe('metric')->nextBusinessDay->toBeTrue()
        ->and($asked['accounts'])->toBe([['typeCode' => 'shipper', 'number' => '123456789']])
        ->and($asked['customerDetails'])->toBe(['shipperDetails' => ['postalCode' => '608838', 'cityName' => 'Singapore', 'countryCode' => 'SG'], 'receiverDetails' => ['postalCode' => '10115', 'cityName' => 'Berlin', 'countryCode' => 'DE']])
        ->and($asked['packages'])->toBe([['weight' => 10.2, 'dimensions' => ['length' => 40, 'width' => 30, 'height' => 20]]])
        ->and($asked['monetaryAmount'])->toBe([['typeCode' => 'declaredValue', 'value' => 50, 'currency' => 'SGD']])
        // the warehouse's own time, never in the past
        ->and($asked['plannedShippingDateAndTime'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2} GMT\+08:00$/')
        ->and(Carbon\Carbon::parse(str_replace(' GMT', '', $asked['plannedShippingDateAndTime']))->gt(now()))->toBeTrue()
        ->and($found['rates'][0]['account']['id'])->toBe($account->public_id);
});

test('dhl: several parcels are one request, inside the EU nothing is declared, and no product is said in words', function () {
    $two   = [new Parcel('CTN-1', 2.5, 40, 30, 20, 5000), new Parcel('CTN-2', 11.25, 60.4, 40, 40, 4000)];
    $rates = $this->driver->rates(($this->account)(), ($this->request)(['parcels' => $two]));
    expect($rates)->toHaveCount(2)->and($rates[0])->service->toBe('P')->amount->toBe(8450)->and($rates[0]->meta)->toBe(['local_product' => 'P', 'is_declarable' => true])
        ->and($this->api->called('POST rates')[0][2]['packages'])->toBe([['weight' => 2.5, 'dimensions' => ['length' => 40, 'width' => 30, 'height' => 20]], ['weight' => 11.25, 'dimensions' => ['length' => 60.4, 'width' => 40, 'height' => 40]]]);

    $eu = ['from' => Address::fromArray(['name' => 'Lager', 'line1' => 'Hafenstrasse 1', 'city' => 'Hamburg', 'postcode' => '20457', 'country' => 'DE', 'phone' => '+4940123456']), 'to' => Address::fromArray(['name' => 'Jean', 'line1' => '1 Rue de Rivoli', 'city' => 'Paris', 'postcode' => '75001', 'country' => 'FR', 'phone' => '+33123456789'])];
    $this->driver->rates(($this->account)(), ($this->request)($eu));
    $asked = $this->api->called('POST rates')[1][2];
    expect($asked['isCustomsDeclarable'])->toBeFalse()->and($asked)->not->toHaveKey('monetaryAmount')
        ->and(DhlExpressCarrier::isDeclarable($eu['from'], $eu['to']))->toBeFalse()
        ->and(DhlExpressCarrier::isDeclarable($eu['from'], Address::fromArray(['country' => 'CH'])))->toBeTrue()->and(DhlExpressCarrier::isDeclarable($eu['from'], Address::fromArray(['country' => 'de'])))->toBeFalse();

    // a place without postcodes is asked with an empty one
    $this->driver->rates(($this->account)(), ($this->request)(['to' => Address::fromArray(['name' => 'Wong', 'line1' => '1 Queen’s Road', 'city' => 'Hong Kong', 'country' => 'HK', 'phone' => '+85221234567'])]));
    expect($this->api->called('POST rates')[2][2]['customerDetails']['receiverDetails'])->toBe(['postalCode' => '', 'cityName' => 'Hong Kong', 'countryCode' => 'HK']);

    $this->api->products = [];
    expect(($this->caught)(fn () => $this->driver->rates(($this->account)(), ($this->request)())))->kind->toBe('refused')->getMessage()->toContain('not available based on your search criteria');
    $this->api->products = [['productName' => 'EXPRESS EASY', 'productCode' => '8', 'localProductCode' => '8', 'price' => 0, 'days' => 1]];
    expect(($this->caught)(fn () => $this->driver->rates(($this->account)(), ($this->request)())))->getMessage()->toBe('DHL Express has no product for these parcels between these two places on that day.');
});

test('dhl: rates are refused in plain words when something DHL needs is missing', function () {
    ($this->connect)();
    [$order] = ($this->packed)(['phone' => null, 'city' => null], [], ['length' => null, 'width' => null, 'height' => null]);
    $said    = ($this->rates)($order)['failures'][0];
    expect($said['kind'])->toBe('missing')->and($said['message'])->toContain('has no length, width and height')->toContain('The ship-to address has no city')->toContain('has no phone number')->and($this->api->called('POST rates'))->toBe([]);
    // the warehouse without a phone number
    [$fine] = ($this->packed)();
    DB::table('places')->where('uuid', $this->place)->update(['phone' => null]);
    expect(($this->rates)($fine->fresh())['failures'][0])->kind->toBe('missing')->message->toContain('phone number');
});

/* ── Booking ─────────────────────────────────────────────────────────── */

test('dhl: booking a rate makes the shipment at DHL once, with waybill, label, invoice, price and tracking page', function () {
    ($this->connect)();
    [$order, $row] = ($this->packed)();
    $shipment      = ($this->ship)($order);
    $shown         = Shipping::show($shipment)['booking'];
    $sent          = $this->api->called('POST shipments');
    $body          = $sent[0][2];
    expect($shipment)->status->toBe('shipped')->carrier->toBe('DHL Express')->service->toBe('Express Worldwide')->currency->toBe('SGD')->carrier_kind->toBe('parcel')->carrier_state->toBe('booked')->carrier_status->toBe('pending')
        // what DHL charged, not what it quoted
        ->and((int) $shipment->price)->toBe(8610)->and($shipment->carrier_reference)->toBe('1234567891')->and($shipment->tracking_number)->toBe('1234567891')
        ->and($shipment->tracking_url)->toBe('https://www.dhl.com/global-en/home/tracking/tracking-express.html?submit=1&tracking-id=1234567891')->and($shipment->expected_at)->not->toBeNull()
        ->and((int) $row->fresh()->quantity)->toBe(3)
        ->and(array_column($shown['documents'], 'kind'))->toBe(['label', 'customs'])->and($shown['documents'][0])->format->toBe('pdf')->and($shown['can_void'])->toBeFalse()->and($shown['can_pickup'])->toBeTrue()->and($shown['tracking_numbers'])->toBe(['1234567891', 'JD01460000351001'])
        ->and($sent)->toHaveCount(1);
    $label = CarrierShipping::file(CarrierShipping::document($shown['documents'][0]['id'], $shipment), $shipment->number);
    expect($label['content'])->toBe('%PDF-1.4 label 1234567891 1 pages')->and($label['type'])->toBe('application/pdf');

    // what DHL was told
    expect($body)->productCode->toBe('P')->localProductCode->toBe('P')->getRateEstimates->toBeTrue()->and($body['pickup'])->toBe(['isRequested' => false])->and($body['accounts'])->toBe([['typeCode' => 'shipper', 'number' => '123456789']])
        ->and($body['customerReferences'])->toBe([['value' => $order->order_number, 'typeCode' => 'CU']])
        ->and($body['customerDetails']['shipperDetails'])->toBe(['postalAddress' => ['addressLine1' => '1 Dock Road', 'cityName' => 'Singapore', 'countryCode' => 'SG', 'postalCode' => '608838'], 'contactInformation' => ['phone' => '+6561234567', 'companyName' => 'Ship DC', 'fullName' => 'Ship DC']])
        ->and($body['customerDetails']['receiverDetails']['postalAddress'])->toBe(['addressLine1' => 'Invalidenstrasse 116', 'cityName' => 'Berlin', 'countryCode' => 'DE', 'postalCode' => '10115'])
        ->and($body['customerDetails']['receiverDetails']['contactInformation'])->toBe(['phone' => '+493012345678', 'companyName' => 'Erika Muster', 'fullName' => 'Erika Muster', 'email' => 'erika@example.com'])
        ->and($body['outputImageProperties'])->encodingFormat->toBe('pdf')->printerDPI->toBe(300)
        ->and($body['outputImageProperties']['imageOptions'])->toBe([['typeCode' => 'label', 'templateName' => 'ECOM26_84_001', 'isRequested' => true], ['typeCode' => 'waybillDoc', 'isRequested' => false], ['typeCode' => 'invoice', 'templateName' => 'COMMERCIAL_INVOICE_P_10', 'isRequested' => true, 'invoiceType' => 'commercial']])
        ->and($body['content'])->isCustomsDeclarable->toBeTrue()->incoterm->toBe('DAP')->unitOfMeasurement->toBe('metric')->declaredValue->toBe(50)->declaredValueCurrency->toBe('SGD')
        ->and($body['content']['packages'][0])->toMatchArray(['weight' => 10.2, 'dimensions' => ['length' => 40, 'width' => 30, 'height' => 20]])->and($body['content']['packages'][0]['customerReferences'][0]['value'])->toStartWith('CTN-');
    $line = $body['content']['exportDeclaration']['lineItems'][0];
    expect($body['content']['exportDeclaration']['lineItems'])->toHaveCount(1)->and($line)->toMatchArray(['number' => 1, 'price' => 10, 'quantity' => ['value' => 5, 'unitOfMeasurement' => 'PCS'], 'manufacturerCountry' => 'MY', 'exportReasonType' => 'commercial_purpose_or_sale', 'weight' => ['netValue' => 10, 'grossValue' => 10], 'commodityCodes' => [['typeCode' => 'outbound', 'value' => '847330']]])
        ->and($body['content']['exportDeclaration'])->exportReasonType->toBe('commercial_purpose_or_sale')->shipmentType->toBe('commercial')->and($body['content']['exportDeclaration']['invoice'])->toMatchArray(['number' => $order->order_number, 'date' => now('Asia/Singapore')->format('Y-m-d')]);

    // again: Pallet asks nobody; the driver, asked with the same reference, gives the shipment it made, labels and all
    CarrierShipping::book($shipment->fresh());
    $again = $this->driver->book(($this->account)(), ($this->request)(['reference' => $shipment->uuid]), new Rate('P', 'Express Worldwide', 8450, 'SGD'));
    expect($again->reference)->toBe('1234567891')->and($again->labels)->toHaveCount(2)->and($again->labels[0]->content)->toBe('%PDF-1.4 label 1234567891 1 pages')->and($this->api->called('POST shipments'))->toHaveCount(1)
        // and its own memory holds DHL's answer encrypted: the label carries a name and an address
        ->and(DB::table('dhl_express_shipments')->value('answer'))->not->toContain('1234567891')->and(DB::table('dhl_express_shipments')->value('waybill'))->toBe('1234567891');
    // asked for the booking of a reference (Pallet does, after a try nobody answered), it gives the one it has
    $found = $this->driver->find(($this->account)(), $shipment->uuid);
    expect($found)->reference->toBe('1234567891')->service->toBe('P')->and($found->labels)->toHaveCount(2)->and($this->driver->find(($this->account)(), 'never-booked'))->toBeNull()->and($this->api->called('POST shipments'))->toHaveCount(1);
});

test('dhl: several parcels get one waybill and a number each, and on ZPL a label each', function () {
    $two     = [new Parcel('CTN-1', 2.5, 40, 30, 20, 5000, 'Laptop stand', [($this->item)()]), new Parcel('CTN-2', 3.0, 40, 30, 20, 4000, 'Cable', [($this->item)('Cable', 10, '8544.42', 'CN', 400)])];
    $account = ($this->account)();
    $pdf     = $this->driver->book($account, ($this->request)(['parcels' => $two, 'labelSize' => 'A4', 'insured' => 9000, 'proof' => 'signature', 'incoterm' => 'DDP', 'exportReason' => 'sample']), new Rate('Y', 'Express 12:00', 11225, 'SGD', meta: ['local_product' => 'Y']));
    $body    = $this->api->called('POST shipments')[0][2];
    expect($pdf)->reference->toBe('1234567891')->trackingNumber->toBe('1234567891')->amount->toBe(8610)->currency->toBe('SGD')->service->toBe('Y')
        // with one PDF for both, the number of each carton is said apart
        ->and($pdf->parcels)->toBe(['CTN-1' => 'JD01460000351001', 'CTN-2' => 'JD01460000351002'])->and($pdf->trackingNumbers())->toBe(['1234567891', 'JD01460000351001', 'JD01460000351002'])
        // a PDF is one file for the shipment, a page a piece
        ->and(array_map(fn (Label $label) => [$label->kind, $label->format, $label->parcel, $label->trackingNumber], $pdf->labels))->toBe([['label', 'pdf', null, '1234567891'], ['customs', 'pdf', null, '1234567891']])
        ->and($body['content'])->incoterm->toBe('DDP')->description->toBe('Laptop stand, Cable')->and($body['content']['exportDeclaration']['lineItems'])->toHaveCount(2)->and($body['content']['exportDeclaration']['exportReasonType'])->toBe('sample')
        ->and($body['content']['exportDeclaration']['lineItems'][1])->toMatchArray(['number' => 2, 'description' => 'Cable', 'price' => 4, 'manufacturerCountry' => 'CN', 'quantity' => ['value' => 10, 'unitOfMeasurement' => 'PCS']])
        ->and($body['valueAddedServices'])->toBe([['serviceCode' => 'II', 'value' => 90, 'currency' => 'SGD'], ['serviceCode' => 'SF']])
        ->and($body['outputImageProperties']['imageOptions'][0]['templateName'])->toBe('ECOM26_84_A4_001');

    $zpl = $this->driver->book($account, ($this->request)(['parcels' => $two, 'labelFormat' => 'zpl']), new Rate('P', 'Express Worldwide', 8450, 'SGD'));
    expect($this->api->called('POST shipments')[1][2]['outputImageProperties'])->encodingFormat->toBe('zpl')->printerDPI->toBe(200)
        ->and(array_map(fn (Label $label) => [$label->kind, $label->format, $label->parcel, $label->trackingNumber], $zpl->labels))->toBe([['label', 'zpl', 'CTN-1', 'JD01460000352001'], ['label', 'zpl', 'CTN-2', 'JD01460000352002'], ['customs', 'pdf', null, '1234567892']])
        ->and($zpl->labels[0]->content)->toBe('^XA^FO50,50^FDJD01460000352001^FS^XZ')->and($zpl->trackingNumbers())->toContain('JD01460000352001', 'JD01460000352002');
    // Pallet's reasons in DHL's words; without one it is a sale, the receiver paying the duties
    $this->driver->book($account, ($this->request)(['incoterm' => 'dap', 'exportReason' => 'repair']), new Rate('P', 'Express Worldwide', 8450, 'SGD'));
    $this->driver->book($account, ($this->request)(), new Rate('P', 'Express Worldwide', 8450, 'SGD'));
    expect($this->api->called('POST shipments')[2][2]['content'])->incoterm->toBe('DAP')->and($this->api->called('POST shipments')[2][2]['content']['exportDeclaration'])->exportReasonType->toBe('temporary')->exportReason->toBe('Repair')
        ->and($this->api->called('POST shipments')[3][2]['content'])->incoterm->toBe('DAP')->and($this->api->called('POST shipments')[3][2]['content']['exportDeclaration']['exportReasonType'])->toBe('commercial_purpose_or_sale');
});

test('dhl: a shipment that crosses a customs border is refused, by product, while its customs data is missing', function () {
    $rate   = new Rate('P', 'Express Worldwide', 8450, 'SGD');
    $parcel = fn (array $items) => ['parcels' => [new Parcel('CTN-1', 2.5, 40, 30, 20, 9000, 'Things', $items)]];
    $said   = ($this->caught)(fn () => $this->driver->book(($this->account)(), ($this->request)($parcel([($this->item)('Laptop stand', 2, null), ($this->item)('Cable', 1, '8544.42', null), ($this->item)('Sticker', 1, '4911.99', 'SG', 0)])), $rate));
    expect($said)->kind->toBe('refused')->and($said->getMessage())->toBe('DHL needs customs data for this shipment: Laptop stand (SKU-laptop-stand) has no tariff (HS) code; Cable (SKU-cable) has no country of origin; Sticker (SKU-sticker) has no price. Add them on the product (customs fields), then get rates again.')
        ->and(($this->caught)(fn () => $this->driver->book(($this->account)(), ($this->request)($parcel([])), $rate))->getMessage())->toContain('do not say what is in them')
        ->and($this->api->called('POST shipments'))->toBe([])->and(DB::table('dhl_express_shipments')->count())->toBe(0);

    // inside one country, or inside the EU, nothing of this is asked and no invoice is made
    $home = ['to' => Address::fromArray(['name' => 'Ada Tan', 'line1' => '10 Bayfront Avenue', 'city' => 'Singapore', 'postcode' => '018956', 'country' => 'SG', 'phone' => '+6591234567'])];
    $done = $this->driver->book(($this->account)(), ($this->request)($home + $parcel([($this->item)('Laptop stand', 2, null, null)])), new Rate('N', 'Express Domestic', 1200, 'SGD'));
    $body = $this->api->called('POST shipments')[0][2];
    expect($done->labels)->toHaveCount(1)->and($body['content'])->isCustomsDeclarable->toBeFalse()->not->toHaveKey('exportDeclaration')->not->toHaveKey('declaredValue')->and(array_column($body['outputImageProperties']['imageOptions'], 'typeCode'))->toBe(['label', 'waybillDoc']);

    // through Pallet: the product has no customs data, and the person reads what to add
    ($this->connect)();
    [$order] = ($this->packed)([], []);
    expect(fn () => ($this->ship)($order))->toThrow(RuntimeException::class, 'DHL Express: DHL needs customs data for this shipment')->and(Shipment::first())->carrier_state->toBe('failed')->status->toBe('cancelled');
});

test('dhl: a long street is spread over DHL’s lines, and what DHL refuses is said with the field it names', function () {
    $long = Address::fromArray(['name' => 'Erika Muster', 'line1' => 'Gewerbepark Am Alten Flugplatz Halle 7 Tor 3, Industriestrasse 1234', 'line2' => 'c/o Wareneingang, 3. Obergeschoss links', 'city' => 'Berlin', 'state' => 'BE', 'postcode' => '10115', 'country' => 'de', 'phone' => '+493012345678']);
    $this->driver->book(($this->account)(), ($this->request)(['to' => $long]), new Rate('P', 'Express Worldwide', 8450, 'SGD'));
    $address = $this->api->called('POST shipments')[0][2]['customerDetails']['receiverDetails']['postalAddress'];
    expect($address)->toMatchArray(['addressLine1' => 'Gewerbepark Am Alten Flugplatz Halle 7 Tor 3,', 'addressLine2' => 'Industriestrasse 1234', 'addressLine3' => 'c/o Wareneingang, 3. Obergeschoss links', 'provinceCode' => 'BE', 'countryCode' => 'DE'])
        ->and($this->api->called('POST shipments')[0][2]['customerDetails']['receiverDetails']['contactInformation'])->toMatchArray(['companyName' => 'Erika Muster', 'fullName' => 'Erika Muster']);

    $this->api->fails['POST shipments'] = FakeDhl::error(422, 'Multiple problems found, see Additional Details', ['#/customerDetails/receiverDetails/postalAddress/postalCode: expected minLength: 1, actual: 0', '8009: Requested product(s) not available at destination']);
    $said                               = ($this->caught)(fn () => $this->driver->book(($this->account)(), ($this->request)(), new Rate('P', 'Express Worldwide', 8450, 'SGD')));
    expect($said)->kind->toBe('refused')->and($said->getMessage())->toBe('DHL refused: expected minLength: 1, actual: 0; Requested product(s) not available at destination.')
        ->and($said->context['details'][0])->toContain('postalCode')->and(DB::table('dhl_express_shipments')->where('state', '!=', 'booked')->count())->toBe(0);
});

test('dhl: when DHL does not answer a booking, nobody says "booked" and the same shipment is not booked blindly again', function () {
    $request                            = ($this->request)();
    $rate                               = new Rate('P', 'Express Worldwide', 8450, 'SGD');
    $this->api->fails['POST shipments'] = 'timeout';
    $said                               = ($this->caught)(fn () => $this->driver->book(($this->account)(), $request, $rate));
    expect($said)->kind->toBe('unavailable')->and($said->getMessage())->toContain('not known whether the shipment was booked')->and(DB::table('dhl_express_shipments')->value('state'))->toBe('unknown');
    $this->api->fails = [];
    expect(($this->caught)(fn () => $this->driver->book(($this->account)(), $request, $rate))->getMessage())->toContain('An earlier try to book this with DHL got no answer')->and($this->api->shipments)->toBe([])
        ->and($this->driver->book(($this->account)(), ($this->request)(), $rate)->reference)->toBe('1234567891');

    // through Pallet: a refusal books nothing and the cartons wait; then it works
    ($this->connect)();
    [$order, $row]                      = ($this->packed)();
    $this->api->fails['POST shipments'] = FakeDhl::error(400, '998: The account number supplied is invalid or not allowed for this request');
    expect(fn () => ($this->ship)($order))->toThrow(RuntimeException::class, 'DHL Express: DHL refused: The account number supplied is invalid or not allowed for this request.')->and((int) $row->fresh()->quantity)->toBe(8);
    $this->api->fails = [];
    expect(($this->ship)($order->fresh()))->carrier_state->toBe('booked')->status->toBe('shipped');
});

test('dhl: a booking cannot be cancelled through DHL’s API, and Pallet says what to do instead', function () {
    ($this->connect)();
    [$order]  = ($this->packed)();
    $shipment = ($this->ship)($order);
    expect(fn () => CarrierShipping::void($shipment->fresh()))->toThrow(RuntimeException::class, 'DHL Express does not cancel bookings from here. Cancel it with DHL Express, then say here that it was cancelled.')
        ->and(($this->caught)(fn () => $this->driver->cancel(($this->account)(), new Booking('1234567891'))))->kind->toBe('unsupported');
    // somebody cancelled it with DHL and says so: the labels go, the cartons wait
    $did = CarrierShipping::void($shipment->fresh(), true);
    expect($did['shipment']->fresh())->carrier_state->toBe('voided')->and(CarrierDocument::where('shipment_uuid', $shipment->uuid)->count())->toBe(0)->and($this->api->called('DELETE'))->toBe([]);
});

/* ── Tracking ────────────────────────────────────────────────────────── */

test('dhl: each checkpoint code has one meaning in Pallet', function (string $code, string $status) {
    $this->api->tracking['900'] = ['shipmentTrackingNumber' => '900', 'status' => 'Success', 'events' => [FakeDhl::event($code, 'Something happened', '2026-12-18', '09:00:00')]];
    $tracking                   = $this->driver->track(($this->account)(), new Booking('900'));
    expect($tracking->status)->toBe($status)->and($tracking->events[0])->code->toBe($code)->status->toBe($status)->id->toBe('900:' . Carbon\Carbon::parse('2026-12-18T09:00:00+08:00')->timestamp . ":{$code}");
})->with([
    ['PU', 'in_transit'], ['PL', 'in_transit'], ['DF', 'in_transit'], ['AF', 'in_transit'], ['AR', 'in_transit'], ['CC', 'in_transit'], ['CR', 'in_transit'], ['TR', 'in_transit'], ['ZZ', 'in_transit'],
    ['WC', 'out_for_delivery'], ['OK', 'delivered'], ['DD', 'delivered'], ['OH', 'exception'], ['NH', 'exception'], ['BA', 'exception'], ['CA', 'exception'], ['RD', 'exception'], ['UD', 'exception'], ['RT', 'returned'],
]);

test('dhl: asking DHL follows the shipment from the label to the signature', function () {
    ($this->connect)();
    [$order]  = ($this->packed)();
    $shipment = ($this->ship)($order);
    $awb      = $shipment->carrier_reference;
    // DHL knows nothing yet: that is "not handed over", not an error
    expect(CarrierTracking::poll($shipment->fresh(), false))->carrier_status->toBe('pending')->and($this->api->called("GET shipments/{$awb}/tracking")[0][3])->toMatchArray(['trackingView' => 'all-checkpoints', 'levelOfDetail' => 'all', 'requestGMTOffsetPerEvent' => 'true']);

    $this->api->tracking[$awb] = ['shipmentTrackingNumber' => $awb, 'status' => 'Success', 'events' => [
        FakeDhl::event('PU', 'Shipment picked up', '2026-12-18', '16:05:00'),
        FakeDhl::event('PL', 'Processed at SINGAPORE - SINGAPORE', '2026-12-18', '19:30:00'),
    ], 'pieces' => [['number' => 1, 'trackingNumber' => 'JD014600003511', 'events' => [FakeDhl::event('PU', 'Shipment picked up', '2026-12-18', '16:05:00'), FakeDhl::event('PL', 'Processed at SINGAPORE - SINGAPORE', '2026-12-18', '19:30:00')]]]];
    $moving = CarrierTracking::poll($shipment->fresh(), false);
    $events = CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('source', 'poll')->orderBy('occurred_at')->get();
    expect($moving->carrier_status)->toBe('in_transit')->and($events->pluck('code')->all())->toBe(['PU', 'PL'])->and($events[0])->description->toBe('Shipment picked up')->location->toBe('SINGAPORE - SINGAPORE')
        // DHL's local time with its offset
        ->and($events[0]->occurred_at->toIso8601String())->toBe('2026-12-18T08:05:00+00:00');

    // a problem, then on the van, then signed for; asked twice, nothing is counted twice
    $this->api->tracking[$awb]['events'][] = FakeDhl::event('OH', 'Shipment on hold', '2026-12-19', '07:00:00', 'LEIPZIG - GERMANY', '+01:00');
    expect(CarrierTracking::poll($shipment->fresh(), false)->carrier_status)->toBe('exception');
    $this->api->tracking[$awb]['events'][] = FakeDhl::event('WC', 'Shipment is out with courier for delivery', '2026-12-20', '08:10:00', 'BERLIN - GERMANY', '+01:00');
    expect(CarrierTracking::poll($shipment->fresh(), false)->carrier_status)->toBe('out_for_delivery');
    $this->api->tracking[$awb]['events'][] = FakeDhl::event('OK', 'Delivered', '2026-12-20', '11:42:00', 'BERLIN - GERMANY', '+01:00', 'E MUSTER');
    $done                                  = CarrierTracking::poll($shipment->fresh(), false);
    CarrierTracking::poll($shipment->fresh(), false);
    expect($done)->carrier_status->toBe('delivered')->status->toBe('delivered')->and(data_get($done->carrier_data, 'proof.signed_by'))->toBe('E MUSTER')
        ->and(CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('source', 'poll')->count())->toBe(5);

    // DHL's signed proof of delivery is kept with the shipment's papers, once
    expect(CarrierShipping::documents($shipment->fresh()))->toHaveCount(3)->and(collect(CarrierShipping::documents($shipment->fresh()))->where('kind', 'proof')->values()->all())->toHaveCount(1);
    expect($this->driver->proofOfDelivery(($this->account)(), $awb))->toBe("%PDF-1.4 epod {$awb}")->and($this->driver->proofOfDelivery(($this->account)(), '000'))->toBeNull()
        ->and($this->api->called("GET shipments/{$awb}/proof-of-delivery")[0][3])->toMatchArray(['shipperAccountNumber' => '123456789']);

    // DHL down while asking: said in words
    [$other]                             = ($this->packed)();
    $second                              = ($this->ship)($other);
    $this->api->fails['GET shipments/*'] = [500, []];
    expect(fn () => CarrierTracking::poll($second->fresh(), false))->toThrow(RuntimeException::class, 'DHL Express: DHL did not answer. Try again in a moment.');
});

/* ── A pickup ────────────────────────────────────────────────────────── */

test('dhl: a pickup is asked for with what the booking kept about its parcels', function () {
    ($this->connect)();
    [$order]  = ($this->packed)();
    $shipment = ($this->ship)($order);
    $from     = now('Asia/Singapore')->addDay()->setTime(14, 0);
    $with     = CarrierShipping::pickup($shipment->fresh(), ['from' => $from->toIso8601String(), 'until' => $from->copy()->setTime(18, 0)->toIso8601String(), 'note' => 'Ring at dock 2']);
    $body     = $this->api->called('POST pickups')[0][2];
    expect(data_get($with->fresh()->carrier_data, 'pickup.reference'))->toBe('PRG261218002')->and(data_get($with->fresh()->carrier_data, 'pickup.note'))->toContain('Ring at dock 2')->toContain('next business day')
        ->and($body)->plannedPickupDateAndTime->toBe($from->format('Y-m-d\T14:00:00') . ' GMT+08:00')->closeTime->toBe('18:00')->locationType->toBe('business')->remark->toBe('Ring at dock 2')
        ->and($body['accounts'])->toBe([['typeCode' => 'shipper', 'number' => '123456789']])->and($body['customerDetails']['shipperDetails']['postalAddress']['cityName'])->toBe('Singapore')
        ->and($body['shipmentDetails'])->toBe([['productCode' => 'P', 'isCustomsDeclarable' => true, 'declaredValue' => 50, 'declaredValueCurrency' => 'SGD', 'unitOfMeasurement' => 'metric', 'shipmentTrackingNumber' => $shipment->carrier_reference, 'packages' => [['weight' => 10.2, 'dimensions' => ['length' => 40, 'width' => 30, 'height' => 20]]]]]);

    $zone = 'Asia/Singapore';
    $here = Address::fromArray(['name' => 'Ship DC', 'line1' => '1 Dock Road', 'city' => 'Singapore', 'postcode' => '608838', 'country' => 'SG', 'phone' => '+6561234567', 'timezone' => $zone]);
    $kept = new Booking('1234567891', meta: ['product' => 'P'], request: ($this->request)());
    expect(($this->caught)(fn () => $this->driver->schedulePickup(($this->account)(), $here, [$kept], now($zone)->subHour(), now($zone)->addHour()))->getMessage())->toContain('has passed')
        ->and(($this->caught)(fn () => $this->driver->schedulePickup(($this->account)(), $here, [$kept], now($zone)->addDay()->setTime(16, 0), now($zone)->addDays(2)->setTime(9, 0)))->getMessage())->toContain('within one day')
        ->and(($this->caught)(fn () => $this->driver->schedulePickup(($this->account)(), $here, [new Booking('1')], now($zone)->addDay()->setTime(10, 0), now($zone)->addDay()->setTime(16, 0)))->getMessage())->toContain('does not say how heavy its parcels are');
    // a collection is taken back in the name of the sender
    $this->driver->cancelPickup(($this->account)(), new Fleetbase\Carriers\Pickup('PRG261218002'), new Booking('1234567891', request: new ShipmentRequest('r-1', 'SO-1', $here, $here, [], 'SGD')));
    expect($this->api->called('DELETE pickups/PRG261218002')[0][3])->toBe(['requestorName' => 'Ship DC', 'reason' => 'Not needed any more']);
});

/* ── A return label ──────────────────────────────────────────────────── */

test('dhl: a return label sends the goods from the customer to the warehouse on the import account', function () {
    $account = ($this->connect)([], ['import_account_number' => '951234567']);
    [$order] = ($this->packed)();
    Shipping::ship($order, ['method' => 'pickup']);
    $line   = SalesReturns::form($order->fresh())['lines'][0];
    $return = SalesReturns::create($order->fresh(), ['lines' => [['item_uuid' => $line['item_uuid'], 'lot' => $line['lot'], 'quantity' => 2, 'reason' => 'faulty']]]);
    expect(fn () => CarrierShipping::returnLabel($return, ['account' => $account->public_id, 'parcels' => [['weight' => 1.5]]]))->toThrow(RuntimeException::class, 'RTN-1 has no length, width and height. Give it here.');
    $return = CarrierShipping::returnLabel($return, ['account' => $account->public_id, 'parcels' => [['weight' => 4, 'length' => 40, 'width' => 30, 'height' => 20]]]);
    $label  = SalesReturns::show($return)['carrier_label']['label'];
    $body   = $this->api->called('POST shipments')[0][2];
    expect($label)->carrier->toBe('DHL Express')->tracking_number->toBe('1234567891')->reference->toBe('1234567891')->price->toBe(8610)->and(array_column($label['documents'], 'kind'))->toBe(['label', 'customs'])
        // no service was chosen: the cheapest product DHL offers for the way back
        ->and($this->api->called('POST rates'))->toHaveCount(1)->and($body['productCode'])->toBe('P')
        ->and($body['accounts'])->toBe([['typeCode' => 'shipper', 'number' => '951234567']])
        ->and($body['customerDetails']['shipperDetails']['postalAddress'])->toMatchArray(['cityName' => 'Berlin', 'countryCode' => 'DE'])->and($body['customerDetails']['receiverDetails']['postalAddress'])->toMatchArray(['cityName' => 'Singapore', 'countryCode' => 'SG'])
        ->and($body['content']['exportDeclaration'])->exportReasonType->toBe('return')->and($body['content']['exportDeclaration']['lineItems'][0])->toMatchArray(['price' => 10, 'quantity' => ['value' => 2, 'unitOfMeasurement' => 'PCS']])
        ->and(collect($body['outputImageProperties']['imageOptions'])->firstWhere('typeCode', 'invoice')['invoiceType'])->toBe('returns');
    // asked again, nothing new is made
    CarrierShipping::returnLabel($return->fresh(), ['account' => $account->public_id, 'parcels' => [['weight' => 4, 'length' => 40, 'width' => 30, 'height' => 20]]]);
    expect($this->api->called('POST shipments'))->toHaveCount(1);

    // without an import account DHL is not asked at all
    expect(($this->caught)(fn () => $this->driver->returnLabel(($this->account)(['import_account_number' => '']), ($this->request)(['isReturn' => true]))))->kind->toBe('refused')->getMessage()->toContain('bills a return to an import account');
});

/* ── An address ──────────────────────────────────────────────────────── */

test('dhl: an address is checked against the places DHL delivers to', function () {
    $check = fn (array $address) => $this->driver->validateAddress(($this->account)(), Address::fromArray($address + ['name' => 'A', 'line1' => 'Somewhere 1']));
    expect($check(['city' => 'Berlin', 'postcode' => '10115', 'country' => 'DE']))->isValid->toBeTrue()->suggestion->toBeNull()->messages->toBe([])
        ->and($check(['city' => 'Berlin Mitte', 'postcode' => '10115', 'country' => 'DE']))->isValid->toBeTrue()->messages->toBe(['DHL writes this place as 10115 Berlin.'])
        ->and($check(['city' => 'Berlin Mitte', 'postcode' => '10115', 'country' => 'DE'])->suggestion)->city->toBe('Berlin')->postcode->toBe('10115')->line1->toBe('Somewhere 1')
        ->and($check(['city' => 'Atlantis', 'postcode' => '00000', 'country' => 'DE']))->isValid->toBeFalse()->and($check(['city' => 'Atlantis', 'postcode' => '00000', 'country' => 'DE'])->messages[0])->toContain('No matching address found')
        ->and($check(['country' => 'DE']))->isValid->toBeFalse()
        ->and($this->api->called('GET address-validate')[0][3])->toMatchArray(['type' => 'delivery', 'countryCode' => 'DE', 'postalCode' => '10115', 'cityName' => 'Berlin']);
    $this->api->fails['GET address-validate'] = [401, ['reasons' => [['msg' => 'Invalid Credentials']]]];
    expect(($this->caught)(fn () => $check(['city' => 'Berlin', 'postcode' => '10115', 'country' => 'DE'])))->kind->toBe('credentials');
});

/* ── What DHL's refusals become ──────────────────────────────────────── */

test('dhl: DHL’s errors become Pallet’s kinds, in words a person can act on', function (int $status, array|string $body, string $kind, string $words) {
    $this->api->fails['POST rates'] = is_string($body) ? $body : [$status, $body];
    $said                           = ($this->caught)(fn () => $this->driver->rates(($this->account)(), ($this->request)()));
    expect($said)->not->toBeNull()->and($said->kind)->toBe($kind)->and($said->getMessage())->toContain($words)->and($said->getMessage())->not->toContain('dhl_secret');
})->with([
    'wrong keys'            => [401, ['reasons' => [['msg' => 'Invalid Credentials']]], 'credentials', 'did not accept the API key and secret'],
    'keys not allowed'      => [403, ['detail' => 'Forbidden'], 'credentials', 'does not allow these keys'],
    'a business refusal'    => [400, ['detail' => '8009: Requested product(s) not available at destination', 'status' => '400'], 'refused', 'DHL refused: Requested product(s) not available at destination.'],
    'a wrong field'         => [422, ['detail' => 'Multiple problems found, see Additional Details', 'additionalDetails' => ['#/packages/0/weight: 0 is not greater or equal to 0.001']], 'refused', 'DHL refused: 0 is not greater or equal to 0.001.'],
    'nothing said'          => [400, [], 'refused', 'DHL refused: the request (HTTP 400).'],
    'asked too often'       => [429, ['detail' => 'Too many requests'], 'unavailable', 'asked too often'],
    'down'                  => [503, ['title' => 'Service Unavailable'], 'unavailable', 'did not answer'],
    'no answer'             => [0, 'timeout', 'unavailable', 'did not answer'],
]);

test('dhl: the client writes times as DHL wants them and tells temporary from final', function () {
    expect(MyDhlClient::time(Carbon\Carbon::parse('2026-12-18 14:00:00', 'Asia/Singapore')))->toBe('2026-12-18T14:00:00 GMT+08:00')
        ->and(MyDhlClient::time(Carbon\Carbon::parse('2026-07-01 09:30:00', 'America/New_York')))->toBe('2026-07-01T09:30:00 GMT-04:00')
        ->and((new MyDhlClient('k', 's', true))->base())->toBe('https://express.api.dhl.com/mydhlapi/test')->and((new MyDhlClient('k', 's'))->base())->toBe('https://express.api.dhl.com/mydhlapi')
        ->and((new DhlException('x', 0))->isTemporary())->toBeTrue()->and((new DhlException('x', 502))->isTemporary())->toBeTrue()->and((new DhlException('x', 400))->isTemporary())->toBeFalse()
        ->and((new DhlException('x', 401))->isCredentials())->toBeTrue()->and((new DhlException('x', 404))->isNotFound())->toBeTrue();
});

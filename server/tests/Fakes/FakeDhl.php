<?php

namespace Fleetbase\Dhl\Tests\Fakes;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The MyDHL API as its specification (3.x) describes it, for tests: nothing leaves the machine. It checks the key and
 * secret, the headers and the fields DHL requires, books "shipments" with a waybill and a number per piece, and can
 * be told to fail a call. The answers have the shapes of DHL's, with made-up numbers.
 */
class FakeDhl
{
    /** @var array<int, array{0: string, 1: string, 2: array, 3: array, 4: bool}> method, path, body, query, test system? */
    public array $calls = [];
    /** @var array<string, array{0: int, 1: array}|string> "METHOD path" (a * ends a prefix) → [status, body] or 'timeout' */
    public array $fails = [];
    /** @var array<string, array> waybill → the shipment as booked */
    public array $shipments = [];
    /** @var array<string, array> waybill → what the tracking call answers */
    public array $tracking = [];
    public array $products = [
        ['productName' => 'EXPRESS WORLDWIDE', 'productCode' => 'P', 'localProductCode' => 'P', 'price' => 84.5, 'days' => 2],
        ['productName' => 'EXPRESS 12:00', 'productCode' => 'Y', 'localProductCode' => 'Y', 'price' => 112.25, 'days' => 2],
        ['productName' => 'EXPRESS EASY', 'productCode' => '8', 'localProductCode' => '8', 'price' => 0, 'days' => 2],
    ];
    public int $next = 0;

    public function __construct(public string $key = 'dhl_key', public string $secret = 'dhl_secret', public array $accounts = ['123456789', '951234567'])
    {
    }

    public function install(): static
    {
        Http::fake(fn (Request $request) => $this->answer($request));

        return $this;
    }

    public static function error(int $status, string $detail, array $more = []): array
    {
        return [$status, ['instance' => '/expressapi/x', 'detail' => $detail, 'title' => $status === 404 ? 'Not Found' : 'Bad request', 'message' => 'Bad request', 'status' => (string) $status] + ($more ? ['additionalDetails' => $more] : [])];
    }

    /** @return array<int, array> */
    public function called(string $what): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => str_starts_with("{$call[0]} {$call[1]}", $what)));
    }

    private function answer(Request $request)
    {
        $url    = parse_url($request->url());
        $isTest = str_starts_with((string) ($url['path'] ?? ''), '/mydhlapi/test/');
        $path   = (string) preg_replace('#^/mydhlapi(/test)?/#', '', (string) ($url['path'] ?? ''));
        $method = strtoupper($request->method());
        $body   = (array) (json_decode((string) $request->body(), true) ?? []);
        parse_str((string) ($url['query'] ?? ''), $query);
        if (($url['host'] ?? '') !== 'express.api.dhl.com' || ($url['scheme'] ?? '') !== 'https') {
            return Http::response(['message' => 'not DHL'], 599);
        }
        $this->calls[] = [$method, $path, $body, $query, $isTest];
        if (($request->header('Authorization')[0] ?? '') !== 'Basic ' . base64_encode("{$this->key}:{$this->secret}")) {
            return Http::response(['reasons' => [['msg' => 'Invalid Credentials']], 'details' => ['msgId' => 'x']], 401);
        }
        if (empty($request->header('Message-Reference')[0]) || strlen($request->header('Message-Reference')[0]) < 28 || !preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/', (string) ($request->header('Message-Reference-Date')[0] ?? ''))) {
            return Http::response(self::error(400, 'Message-Reference headers are missing or malformed')[1], 400);
        }
        foreach ($this->fails as $what => $fail) {
            if ("{$method} {$path}" === $what || (str_ends_with($what, '*') && str_starts_with("{$method} {$path}", rtrim($what, '*')))) {
                if ($fail === 'timeout') {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                return Http::response($fail[1], $fail[0]);
            }
        }

        return match (true) {
            $method === 'GET' && $path === 'address-validate'                                           => $this->place($query),
            $method === 'POST' && $path === 'rates'                                                     => $this->rates($body),
            $method === 'POST' && $path === 'shipments'                                                 => $this->book($body),
            $method === 'POST' && $path === 'pickups'                                                   => $this->pickup($body),
            $method === 'DELETE' && preg_match('#^pickups/([^/]+)$#', $path) === 1                      => empty($query['requestorName']) || empty($query['reason']) ? Http::response(self::error(400, 'requestorName and reason are required')[1], 400) : Http::response('', 200),
            $method === 'GET' && preg_match('#^shipments/([^/]+)/tracking$#', $path, $m) === 1          => isset($this->tracking[$m[1]]) ? Http::response(['shipments' => [$this->tracking[$m[1]]]], 200) : Http::response(self::error(404, 'No Shipments Found for the Shipment Number ' . $m[1])[1], 404),
            $method === 'GET' && preg_match('#^shipments/([^/]+)/proof-of-delivery$#', $path, $m) === 1 => isset($this->tracking[$m[1]]) ? Http::response(['documents' => [['encodingFormat' => 'PDF', 'content' => base64_encode("%PDF-1.4 epod {$m[1]}"), 'typeCode' => 'POD']]], 200) : Http::response(self::error(404, 'No Shipments Found')[1], 404),
            default                                                                                     => Http::response(self::error(404, 'Resource not found')[1], 404),
        };
    }

    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2} ?GMT[+-]\d{2}:\d{2}$/';

    /** @return string[] what DHL would say is wrong with the pieces */
    private static function pieces(array $packages, string $at): array
    {
        $wrong = [];
        foreach (array_values($packages) as $index => $one) {
            if (!is_numeric($one['weight'] ?? null) || $one['weight'] <= 0) {
                $wrong[] = "#/{$at}/{$index}/weight: required key [weight] not found";
            }
            foreach (['length', 'width', 'height'] as $side) {
                if (!is_numeric($one['dimensions'][$side] ?? null) || $one['dimensions'][$side] < 1) {
                    $wrong[] = "#/{$at}/{$index}/dimensions/{$side}: is not greater or equal to 1";
                }
            }
        }

        return $packages ? $wrong : ["#/{$at}: expected minimum item count: 1, found: 0"];
    }

    private function place(array $query)
    {
        if (!in_array($query['type'] ?? '', ['pickup', 'delivery'], true) || empty($query['countryCode'])) {
            return Http::response(self::error(400, 'type and countryCode are required')[1], 400);
        }
        $known = ['53113' => ['DE', 'BONN'], '018956' => ['SG', 'SINGAPORE'], '10115' => ['DE', 'BERLIN']];
        $found = [];
        foreach ($known as $postcode => [$country, $city]) {
            if ($country === $query['countryCode'] && (($query['postalCode'] ?? '') === (string) $postcode || (empty($query['postalCode']) && strtoupper((string) ($query['cityName'] ?? '')) === $city))) {
                $found[] = ['countryCode' => $country, 'postalCode' => (string) $postcode, 'cityName' => $city, 'serviceArea' => ['code' => substr($city, 0, 3), 'description' => "{$city}-{$country}", 'GMTOffset' => '+01:00']];
            }
        }

        return $found ? Http::response(['address' => $found, 'warnings' => []], 200) : Http::response(self::error(400, 'No matching address found', ['3020: Address not found'])[1], 400);
    }

    private function rates(array $body)
    {
        $wrong                                                                                     = self::pieces((array) ($body['packages'] ?? []), 'packages');
        !preg_match(self::TIME, (string) ($body['plannedShippingDateAndTime'] ?? '')) && $wrong[]  = '#/plannedShippingDateAndTime: string does not match pattern';
        !is_bool($body['isCustomsDeclarable'] ?? null) && $wrong[]                                 = '#/isCustomsDeclarable: required key not found';
        ($body['unitOfMeasurement'] ?? '') !== 'metric' && $wrong[]                                = '#/unitOfMeasurement: is not a valid enum value';
        foreach (['shipperDetails', 'receiverDetails'] as $who) {
            (!isset($body['customerDetails'][$who]['postalCode']) || empty($body['customerDetails'][$who]['cityName']) || empty($body['customerDetails'][$who]['countryCode'])) && $wrong[] = "#/customerDetails/{$who}: required key [cityName] not found";
        }
        if ($wrong) {
            return Http::response(self::error(422, 'Multiple problems found, see Additional Details', $wrong)[1], 422);
        }
        if (!in_array($body['accounts'][0]['number'] ?? '', $this->accounts, true)) {
            return Http::response(self::error(400, '998: The account number supplied is invalid or not allowed for this request')[1], 400);
        }
        $weight   = array_sum(array_column($body['packages'], 'weight'));
        $products = array_map(fn (array $one) => [
            'productName'          => $one['productName'], 'productCode' => $one['productCode'], 'localProductCode' => $one['localProductCode'], 'networkTypeCode' => 'TD', 'isCustomerAgreement' => false,
            'weight'               => ['volumetric' => 0, 'provided' => $weight, 'unitOfMeasurement' => 'metric'],
            'totalPrice'           => [['currencyType' => 'BILLC', 'priceCurrency' => 'SGD', 'price' => $one['price']], ['currencyType' => 'PULCL', 'priceCurrency' => 'SGD', 'price' => $one['price']], ['currencyType' => 'BASEC', 'priceCurrency' => 'EUR', 'price' => round($one['price'] * 0.7, 2)]],
            'deliveryCapabilities' => ['deliveryTypeCode' => 'QDDC', 'estimatedDeliveryDateAndTime' => now()->addDays($one['days'])->format('Y-m-d\T23:59:00'), 'destinationServiceAreaCode' => 'BER', 'totalTransitDays' => (string) $one['days']],
            'pricingDate'          => now()->format('Y-m-d'),
        ], $this->products);

        return $products ? Http::response(['products' => $products], 200) : Http::response(self::error(404, '996: The requested product(s) not available based on your search criteria.')[1], 404);
    }

    private function book(array $body)
    {
        $content                                                                                                                               = (array) ($body['content'] ?? []);
        $wrong                                                                                                                                 = self::pieces((array) ($content['packages'] ?? []), 'content/packages');
        !preg_match(self::TIME, (string) ($body['plannedShippingDateAndTime'] ?? '')) && $wrong[]                                              = '#/plannedShippingDateAndTime: string does not match pattern';
        empty($body['productCode']) && $wrong[]                                                                                                = '#/productCode: required key not found';
        !in_array($content['incoterm'] ?? '', ['EXW', 'FCA', 'CPT', 'CIP', 'DPU', 'DAP', 'DDP', 'FAS', 'FOB', 'CFR', 'CIF'], true) && $wrong[] = '#/content/incoterm: is not a valid enum value';
        (($content['description'] ?? '') === '' || strlen($content['description']) > 70) && $wrong[]                                           = '#/content/description: expected length 1 to 70';
        !is_bool($content['isCustomsDeclarable'] ?? null) && $wrong[]                                                                          = '#/content/isCustomsDeclarable: required key not found';
        foreach (['shipperDetails', 'receiverDetails'] as $who) {
            $address                                                                                                                   = (array) ($body['customerDetails'][$who]['postalAddress'] ?? []);
            $contact                                                                                                                   = (array) ($body['customerDetails'][$who]['contactInformation'] ?? []);
            (($address['addressLine1'] ?? '') === '' || strlen($address['addressLine1']) > 45) && $wrong[]                             = "#/customerDetails/{$who}/postalAddress/addressLine1: expected length 1 to 45";
            (!isset($address['postalCode']) || empty($address['cityName']) || empty($address['countryCode'])) && $wrong[]              = "#/customerDetails/{$who}/postalAddress: required key not found";
            (empty($contact['phone']) || empty($contact['companyName']) || empty($contact['fullName'])) && $wrong[]                    = "#/customerDetails/{$who}/contactInformation: required key [phone] not found";
        }
        if (!empty($content['isCustomsDeclarable'])) {
            $lines                                                                                                   = (array) ($content['exportDeclaration']['lineItems'] ?? []);
            !$lines && $wrong[]                                                                                      = '#/content/exportDeclaration: required for a customs declarable shipment';
            (!is_numeric($content['declaredValue'] ?? null) || empty($content['declaredValueCurrency'])) && $wrong[] = '#/content/declaredValue: required key not found';
            foreach ($lines as $index => $line) {
                (!isset($line['number'], $line['description'], $line['price'], $line['quantity']['value'], $line['quantity']['unitOfMeasurement'], $line['manufacturerCountry'], $line['weight']['netValue'], $line['weight']['grossValue']) || strlen((string) $line['manufacturerCountry']) !== 2) && $wrong[] = "#/content/exportDeclaration/lineItems/{$index}: required key not found";
            }
            (empty($content['exportDeclaration']['invoice']['number']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($content['exportDeclaration']['invoice']['date'] ?? ''))) && $wrong[] = '#/content/exportDeclaration/invoice: required key not found';
        }
        if ($wrong) {
            return Http::response(self::error(422, 'Multiple problems found, see Additional Details', $wrong)[1], 422);
        }
        if (!in_array($body['accounts'][0]['number'] ?? '', $this->accounts, true)) {
            return Http::response(self::error(400, '998: The account number supplied is invalid or not allowed for this request')[1], 400);
        }
        $n       = ++$this->next;
        $waybill = (string) (1234567890 + $n);
        $pieces  = array_map(fn (int $index) => ['referenceNumber' => $index + 1, 'trackingNumber' => 'JD0146000035' . $n . sprintf('%03d', $index + 1), 'trackingUrl' => 'https://express.api.dhl.com/mydhlapi/shipments/' . $waybill . '/tracking?pieceTrackingNumber=x'], array_keys(array_values($content['packages'])));
        $format  = strtolower((string) ($body['outputImageProperties']['encodingFormat'] ?? 'pdf'));
        $wanted  = array_column(array_filter((array) ($body['outputImageProperties']['imageOptions'] ?? []), fn ($one) => ($one['isRequested'] ?? true) !== false), null, 'typeCode');
        $papers  = [['imageFormat' => strtoupper($format), 'content' => base64_encode($format === 'zpl' ? implode("\n", array_map(fn (array $piece) => "^XA^FO50,50^FD{$piece['trackingNumber']}^FS^XZ", $pieces)) : "%PDF-1.4 label {$waybill} " . count($pieces) . ' pages'), 'typeCode' => 'label']];
        if (isset($wanted['invoice'])) {
            $papers[] = ['imageFormat' => 'PDF', 'content' => base64_encode("%PDF-1.4 invoice {$waybill}"), 'typeCode' => 'invoice'];
        }
        if (isset($wanted['waybillDoc'])) {
            $papers[] = ['imageFormat' => 'PDF', 'content' => base64_encode("%PDF-1.4 waybill {$waybill}"), 'typeCode' => 'waybillDoc'];
        }
        $this->shipments[$waybill] = $body;

        return Http::response(array_filter([
            'shipmentTrackingNumber' => $waybill, 'trackingUrl' => "https://express.api.dhl.com/mydhlapi/shipments/{$waybill}/tracking", 'packages' => $pieces, 'documents' => $papers,
            'shipmentCharges'        => !empty($body['getRateEstimates']) ? [['currencyType' => 'BILLC', 'priceCurrency' => 'SGD', 'price' => 86.1, 'serviceBreakdown' => []], ['currencyType' => 'BASEC', 'priceCurrency' => 'EUR', 'price' => 60.2]] : null,
            'estimatedDeliveryDate'  => ['estimatedDeliveryDate' => now()->addDays(2)->format('Y-m-d\T23:59:00\Z'), 'estimatedDeliveryType' => 'QDDC'],
            'warnings'               => [],
        ], fn ($value) => $value !== null), 201);
    }

    private function pickup(array $body)
    {
        $wrong                                                                                     = [];
        !preg_match(self::TIME, (string) ($body['plannedPickupDateAndTime'] ?? '')) && $wrong[]    = '#/plannedPickupDateAndTime: string does not match pattern';
        !preg_match('/^\d{2}:\d{2}$/', (string) ($body['closeTime'] ?? '')) && $wrong[]            = '#/closeTime: string does not match pattern';
        empty($body['customerDetails']['shipperDetails']['postalAddress']['cityName']) && $wrong[] = '#/customerDetails/shipperDetails: required key not found';
        foreach ((array) ($body['shipmentDetails'] ?? [[]]) as $index => $one) {
            (empty($one['productCode']) || !is_bool($one['isCustomsDeclarable'] ?? null) || ($one['unitOfMeasurement'] ?? '') !== 'metric') && $wrong[] = "#/shipmentDetails/{$index}: required key not found";
            $wrong                                                                                                                                      = [...$wrong, ...self::pieces((array) ($one['packages'] ?? []), "shipmentDetails/{$index}/packages")];
        }
        if ($wrong) {
            return Http::response(self::error(422, 'Multiple problems found, see Additional Details', $wrong)[1], 422);
        }

        return Http::response(['dispatchConfirmationNumbers' => ['PRG26121800' . (++$this->next)], 'readyByTime' => '12:00', 'nextPickupDate' => now()->addDay()->format('Y-m-d'), 'warnings' => ['Pickup has been scheduled for the next business day']], 201);
    }

    /** One checkpoint as the tracking call lists it. */
    public static function event(string $code, string $text, string $date, string $time, string $area = 'SINGAPORE - SINGAPORE', string $offset = '+08:00', ?string $signedBy = null): array
    {
        return array_filter(['date' => $date, 'time' => $time, 'GMTOffset' => $offset, 'typeCode' => $code, 'description' => $text, 'serviceArea' => [['code' => 'SIN', 'description' => $area]], 'signedBy' => $signedBy], fn ($value) => $value !== null);
    }
}

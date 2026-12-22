<?php

namespace Fleetbase\Dhl\Api;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The MyDHL API (DHL Express), as its specification 3.x describes it: HTTP Basic with the API key and secret, JSON
 * both ways. It knows nothing of Pallet, so another product can use it too.
 *
 * The same paths exist under `/test` for the test system, which takes the same kind of keys and books nothing real.
 */
class MyDhlClient
{
    public const HOST    = 'https://express.api.dhl.com/mydhlapi';
    public const TEST    = 'https://express.api.dhl.com/mydhlapi/test';
    public const VERSION = '3.3.1';

    /** @var string[] the Message-Reference of every call made, for DHL's support */
    public array $references = [];

    public function __construct(private readonly string $key, private readonly string $secret, public readonly bool $isSandbox = false, private readonly int $timeout = 20)
    {
    }

    public function base(): string
    {
        return $this->isSandbox ? self::TEST : self::HOST;
    }

    /** A time as DHL wants it: local time with its distance from GMT, "2026-12-18T14:00:00 GMT+08:00". */
    public static function time(\DateTimeInterface $at): string
    {
        return $at->format('Y-m-d\TH:i:s') . ' GMT' . $at->format('P');
    }

    /**
     * @param array<string, scalar|null> $query
     *
     * @throws DhlException
     */
    public function call(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $reference          = (string) Str::uuid();
        $this->references[] = $reference;
        $request            = Http::withBasicAuth($this->key, $this->secret)->timeout($this->timeout)->connectTimeout(min(5, $this->timeout))->acceptJson()->withHeaders([
            'Message-Reference'      => $reference,
            'Message-Reference-Date' => gmdate('D, d M Y H:i:s') . ' GMT',
            'x-version'              => self::VERSION,
        ]);
        $query = array_filter($query, fn ($value) => $value !== null && $value !== '');
        $url   = $this->base() . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query(array_map(fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : $value, $query)) : '');
        try {
            $response = $body === null ? $request->send(strtoupper($method), $url) : $request->send(strtoupper($method), $url, ['json' => $body]);
        } catch (ConnectionException $failed) {
            throw new DhlException('DHL did not answer.', 0, [], $failed);
        }
        if ($response->failed()) {
            throw self::failure($response);
        }

        return (array) ($response->json() ?? []);
    }

    /** DHL's errors: `{title, detail, status, additionalDetails: [...]}`; a gateway's: `{reasons: [{msg}]}` or text. */
    private static function failure(Response $response): DhlException
    {
        $answer  = (array) ($response->json() ?? []);
        $details = array_values(array_filter(array_map(fn ($line) => is_string($line) ? trim($line) : (is_array($line) ? trim((string) ($line['msg'] ?? $line['message'] ?? '')) : ''), (array) ($answer['additionalDetails'] ?? $answer['reasons'] ?? []))));
        $text    = trim((string) ($answer['detail'] ?? $answer['message'] ?? $answer['title'] ?? ''));

        return new DhlException($text !== '' ? $text : "HTTP {$response->status()}", $response->status(), $details);
    }

    /** Prices and transit times of the products that can carry these pieces. */
    public function rates(array $body): array
    {
        return $this->call('POST', 'rates', [], $body);
    }

    /** Books a shipment: the waybill number, a tracking number per piece and the papers. */
    public function shipment(array $body): array
    {
        return $this->call('POST', 'shipments', [], $body);
    }

    /** Every checkpoint of a shipment and of its pieces. 404 until DHL has the data of a new shipment. */
    public function tracking(string $waybill): array
    {
        return $this->call('GET', 'shipments/' . rawurlencode($waybill) . '/tracking', ['trackingView' => 'all-checkpoints', 'levelOfDetail' => 'all', 'requestGMTOffsetPerEvent' => true]);
    }

    public function pickup(array $body): array
    {
        return $this->call('POST', 'pickups', [], $body);
    }

    public function cancelPickup(string $confirmationNumber, string $requestor, string $reason): void
    {
        $this->call('DELETE', 'pickups/' . rawurlencode($confirmationNumber), ['requestorName' => $requestor, 'reason' => $reason]);
    }

    /** Whether DHL collects (`pickup`) or delivers (`delivery`) at a place, and how it writes the place. */
    public function validateAddress(string $type, string $country, ?string $postcode, ?string $city): array
    {
        return $this->call('GET', 'address-validate', ['type' => $type, 'countryCode' => strtoupper($country), 'postalCode' => $postcode, 'cityName' => $city, 'strictValidation' => false]);
    }

    /** The electronic proof of delivery as a PDF (base64 in `documents`), once the shipment is delivered. */
    public function proofOfDelivery(string $waybill, ?string $account = null): array
    {
        return $this->call('GET', 'shipments/' . rawurlencode($waybill) . '/proof-of-delivery', ['shipperAccountNumber' => $account, 'content' => 'epod-summary']);
    }
}

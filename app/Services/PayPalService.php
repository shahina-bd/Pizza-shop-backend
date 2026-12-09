<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PayPalService
{
    protected string $mode;
    protected string $clientId;
    protected string $clientSecret;
    protected string $currency;
    protected string $baseUrl;

    public function __construct()
    {
        $config = config('services.paypal', []);

        $this->mode         = strtolower((string) ($config['mode'] ?? 'sandbox'));
        $this->clientId     = trim((string) ($config['client_id'] ?? ''));
        $this->clientSecret = trim((string) ($config['client_secret'] ?? ''));
        $this->currency     = strtoupper(trim((string) ($config['currency'] ?? 'EUR'))) ?: 'EUR';
        $this->baseUrl      = $this->mode === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }

    public function isConfigured(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '';
    }

    /**
     * Request an OAuth2 access token from PayPal
     */
    protected function getAccessToken(): ?string
    {
        $response = Http::withBasicAuth($this->clientId, $this->clientSecret)
            ->asForm()
            ->timeout(15)
            ->post("{$this->baseUrl}/v1/oauth2/token", [
                'grant_type' => 'client_credentials',
            ]);

        if ($response->successful()) {
            return $response->json('access_token');
        }

        $this->logError('[PayPal] OAuth token request failed: ' . $response->body());
        return null;
    }

    /**
     * Create a PayPal Checkout Order (REST API v2) and return approval URL
     *
     * @return array{ok: bool, paypal_order_id: ?string, approve_url: ?string, error: ?string}
     */
    public function createOrder(Order $order, string $returnUrl, string $cancelUrl): array
    {
        if (!$this->isConfigured()) {
            return [
                'ok'              => false,
                'paypal_order_id' => null,
                'approve_url'     => null,
                'error'           => 'PayPal credentials (PAYPAL_CLIENT_ID & PAYPAL_CLIENT_SECRET) are not set yet.',
            ];
        }

        try {
            $accessToken = $this->getAccessToken();
            if (!$accessToken) {
                return [
                    'ok'              => false,
                    'paypal_order_id' => null,
                    'approve_url'     => null,
                    'error'           => 'Failed to authenticate with PayPal. Please check your PayPal Client ID and Secret.',
                ];
            }

            $amountValue = number_format((float) $order->total, 2, '.', '');

            $payload = [
                'intent' => 'CAPTURE',
                'purchase_units' => [
                    [
                        'reference_id' => 'ORDER-' . $order->id,
                        'custom_id'    => (string) $order->id,
                        'description'  => 'Pizza Napoli Order #' . $order->id,
                        'amount'       => [
                            'currency_code' => $this->currency,
                            'value'         => $amountValue,
                        ],
                    ],
                ],
                'application_context' => [
                    'brand_name'          => 'Pizza Napoli',
                    'landing_page'        => 'LOGIN',
                    'shipping_preference' => 'NO_SHIPPING',
                    'user_action'         => 'PAY_NOW',
                    'return_url'          => $returnUrl,
                    'cancel_url'          => $cancelUrl,
                ],
            ];

            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(15)
                ->post("{$this->baseUrl}/v2/checkout/orders", $payload);

            if (!$response->successful()) {
                $this->logError('[PayPal] Create order failed: ' . $response->body());
                $msg = $response->json('details.0.description')
                    ?? $response->json('message')
                    ?? 'PayPal could not create the payment session.';
                return [
                    'ok'              => false,
                    'paypal_order_id' => null,
                    'approve_url'     => null,
                    'error'           => $msg,
                ];
            }

            $data = $response->json();
            $approveUrl = null;
            foreach ($data['links'] ?? [] as $link) {
                if (in_array($link['rel'] ?? '', ['approve', 'payer-action'], true)) {
                    $approveUrl = $link['href'] ?? null;
                    break;
                }
            }

            if (!$approveUrl) {
                return [
                    'ok'              => false,
                    'paypal_order_id' => $data['id'] ?? null,
                    'approve_url'     => null,
                    'error'           => 'PayPal did not return a checkout approval URL.',
                ];
            }

            return [
                'ok'              => true,
                'paypal_order_id' => $data['id'] ?? null,
                'approve_url'     => $approveUrl,
                'error'           => null,
            ];
        } catch (\Throwable $e) {
            $this->logError('[PayPal] Create order exception: ' . $e->getMessage());
            return [
                'ok'              => false,
                'paypal_order_id' => null,
                'approve_url'     => null,
                'error'           => 'PayPal connection error: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Capture an approved PayPal Checkout Order
     *
     * @return array{ok: bool, status: ?string, data: ?array, error: ?string}
     */
    public function captureOrder(string $paypalOrderId): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'status' => null, 'data' => null, 'error' => 'PayPal not configured'];
        }

        try {
            $accessToken = $this->getAccessToken();
            if (!$accessToken) {
                return ['ok' => false, 'status' => null, 'data' => null, 'error' => 'PayPal OAuth failed'];
            }

            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->withBody('{}', 'application/json')
                ->timeout(15)
                ->post("{$this->baseUrl}/v2/checkout/orders/{$paypalOrderId}/capture");

            if (!$response->successful()) {
                $this->logError('[PayPal] Capture failed: ' . $response->body());
                return [
                    'ok'     => false,
                    'status' => null,
                    'data'   => $response->json(),
                    'error'  => $response->json('message') ?? 'Capture failed',
                ];
            }

            $data   = $response->json();
            $status = strtoupper((string) ($data['status'] ?? ''));

            return [
                'ok'     => $status === 'COMPLETED',
                'status' => $status,
                'data'   => $data,
                'error'  => $status === 'COMPLETED' ? null : "Unexpected PayPal status: {$status}",
            ];
        } catch (\Throwable $e) {
            $this->logError('[PayPal] Capture exception: ' . $e->getMessage());
            return ['ok' => false, 'status' => null, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    protected function logError(string $message): void
    {
        try {
            Log::error($message);
        } catch (\Throwable) {
            // ignore file lock
        }
    }
}

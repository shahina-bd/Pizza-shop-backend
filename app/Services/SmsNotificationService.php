<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsNotificationService
{
    protected bool $enabled;
    protected string $provider;
    protected string $from;
    protected string $apiKey;
    protected string $apiSecret;
    protected string $apiUrl;
    protected string $twilioSid;
    protected string $twilioToken;
    protected string $twilioFrom;
    protected string $defaultCountryCode;

    public function __construct()
    {
        $config = config('services.sms', []);

        $this->enabled            = (bool) ($config['enabled'] ?? false);
        $this->provider           = strtolower((string) ($config['provider'] ?? 'twilio'));
        $this->from               = (string) ($config['from'] ?? 'PizzaNapoli');
        $this->apiKey             = (string) ($config['api_key'] ?? '');
        $this->apiSecret          = (string) ($config['api_secret'] ?? '');
        $this->apiUrl             = rtrim((string) ($config['api_url'] ?? ''), '/');
        $this->twilioSid          = (string) ($config['twilio_sid'] ?? '');
        $this->twilioToken        = (string) ($config['twilio_token'] ?? '');
        $this->twilioFrom         = (string) ($config['twilio_from'] ?? '');
        $this->defaultCountryCode = preg_replace('/[^0-9]/', '', (string) ($config['default_country_code'] ?? '49')) ?: '49';
    }

    /**
     * Check whether SMS sending is enabled and has required credentials configured.
     */
    public function isConfigured(): bool
    {
        if (!$this->enabled) {
            return false;
        }

        return match ($this->provider) {
            'twilio'    => $this->twilioSid !== '' && $this->twilioToken !== '' && ($this->twilioFrom !== '' || $this->from !== ''),
            'seven'     => $this->apiKey !== '',
            'vonage'    => $this->apiKey !== '' && $this->apiSecret !== '',
            'bulksmsbd' => $this->apiKey !== '' && $this->from !== '',
            'custom'    => $this->apiUrl !== '',
            default     => false,
        };
    }

    /**
     * Normalize mobile number to E.164 format (+4922175958098)
     */
    public function formatE164(string $number): string
    {
        $trimmed = trim($number);
        $hasPlus = str_starts_with($trimmed, '+');
        $digits  = preg_replace('/[^0-9]/', '', $trimmed);

        if ($digits === '') {
            return '';
        }

        if ($hasPlus) {
            return '+' . $digits;
        }

        if (str_starts_with($digits, '00')) {
            return '+' . substr($digits, 2);
        }

        // Local Bangladesh mobile format (01XXXXXXXXX, 11 digits)
        if (str_starts_with($digits, '01') && strlen($digits) === 11) {
            return '+88' . $digits;
        }

        // Local national format starting with 0 (e.g., German 0221... -> +49221...)
        if (str_starts_with($digits, '0') && strlen($digits) >= 8) {
            return '+' . $this->defaultCountryCode . substr($digits, 1);
        }

        return '+' . $digits;
    }

    /**
     * Mask a phone number for safe UI display (e.g. +49•••••••098)
     */
    public function maskPhoneNumber(string $number): string
    {
        $e164 = $this->formatE164($number);
        $len  = strlen($e164);

        if ($len <= 6) {
            return $e164;
        }

        $prefix = substr($e164, 0, 3);
        $suffix = substr($e164, -3);
        $masked = str_repeat('•', max(3, $len - 6));

        return $prefix . $masked . $suffix;
    }

    /**
     * Send an Admin Login OTP SMS
     */
    public function sendOtp(string $recipientPhone, string $otp, int $validMinutes = 5): array
    {
        $message = "Your Pizza Napoli Admin login OTP is: {$otp}. Valid for {$validMinutes} minutes. Do not share this code.";
        return $this->sendSms($recipientPhone, $message);
    }

    /**
     * Dispatch an SMS via the configured provider
     *
     * @return array{sent: bool, configured: bool, provider: string, to: string, error: ?string}
     */
    public function sendSms(string $recipientPhone, string $message): array
    {
        $to = $this->formatE164($recipientPhone);

        if (!$this->isConfigured()) {
            $this->logInfo("[SMS] Gateway not configured (enabled={$this->enabled}, provider={$this->provider}). Skipped SMS to {$to}.");
            return [
                'sent'       => false,
                'configured' => false,
                'provider'   => $this->provider,
                'to'         => $to,
                'error'      => 'SMS gateway credentials are not configured.',
            ];
        }

        if ($to === '') {
            return [
                'sent'       => false,
                'configured' => true,
                'provider'   => $this->provider,
                'to'         => '',
                'error'      => 'Invalid recipient mobile number.',
            ];
        }

        try {
            $result = match ($this->provider) {
                'twilio'    => $this->sendViaTwilio($to, $message),
                'seven'     => $this->sendViaSeven($to, $message),
                'vonage'    => $this->sendViaVonage($to, $message),
                'bulksmsbd' => $this->sendViaBulkSmsBd($to, $message),
                'custom'    => $this->sendViaCustom($to, $message),
                default     => ['ok' => false, 'error' => "Unsupported SMS provider: {$this->provider}"],
            };

            if ($result['ok']) {
                $this->logInfo("[SMS] Sent successfully to {$to} via {$this->provider}.");
                return [
                    'sent'       => true,
                    'configured' => true,
                    'provider'   => $this->provider,
                    'to'         => $to,
                    'error'      => null,
                ];
            }

            $this->logError("[SMS] Send failed via {$this->provider} to {$to}: " . ($result['error'] ?? 'Unknown error'));
            return [
                'sent'       => false,
                'configured' => true,
                'provider'   => $this->provider,
                'to'         => $to,
                'error'      => $result['error'] ?? 'SMS provider rejected the request.',
            ];
        } catch (\Throwable $e) {
            $this->logError("[SMS] Exception sending via {$this->provider}: " . $e->getMessage());
            return [
                'sent'       => false,
                'configured' => true,
                'provider'   => $this->provider,
                'to'         => $to,
                'error'      => $e->getMessage(),
            ];
        }
    }

    /**
     * Twilio REST API (Global + Germany +49)
     */
    protected function sendViaTwilio(string $to, string $message): array
    {
        $from     = $this->twilioFrom !== '' ? $this->twilioFrom : $this->from;
        $endpoint = "https://api.twilio.com/2010-04-01/Accounts/{$this->twilioSid}/Messages.json";

        $response = Http::withBasicAuth($this->twilioSid, $this->twilioToken)
            ->asForm()
            ->timeout(12)
            ->post($endpoint, [
                'From' => $from,
                'To'   => $to,
                'Body' => $message,
            ]);

        if ($response->successful()) {
            return ['ok' => true, 'error' => null];
        }

        $body = $response->json();
        return [
            'ok'    => false,
            'error' => $body['message'] ?? $response->body(),
        ];
    }

    /**
     * seven.io SMS API (Germany-native, ideal for +49 numbers)
     */
    protected function sendViaSeven(string $to, string $message): array
    {
        $response = Http::withHeaders([
            'X-Api-Key' => $this->apiKey,
            'Accept'    => 'application/json',
        ])
            ->timeout(12)
            ->post('https://gateway.seven.io/api/sms', [
                'to'   => $to,
                'text' => $message,
                'from' => $this->from,
            ]);

        if ($response->successful()) {
            $data = $response->json();
            $code = (string) ($data['success'] ?? '');
            if ($code === '100' || $code === '101') {
                return ['ok' => true, 'error' => null];
            }
            return ['ok' => false, 'error' => 'seven.io error code: ' . ($code ?: $response->body())];
        }

        return ['ok' => false, 'error' => $response->body()];
    }

    /**
     * Vonage (Nexmo) REST API
     */
    protected function sendViaVonage(string $to, string $message): array
    {
        $response = Http::timeout(12)
            ->post('https://rest.nexmo.com/sms/json', [
                'api_key'    => $this->apiKey,
                'api_secret' => $this->apiSecret,
                'from'       => $this->from,
                'to'         => ltrim($to, '+'),
                'text'       => $message,
            ]);

        if ($response->successful()) {
            $msgStatus = $response->json('messages.0.status');
            if ((string) $msgStatus === '0') {
                return ['ok' => true, 'error' => null];
            }
            $err = $response->json('messages.0.error-text') ?? $response->body();
            return ['ok' => false, 'error' => $err];
        }

        return ['ok' => false, 'error' => $response->body()];
    }

    /**
     * BulkSMSBD API (Bangladesh)
     */
    protected function sendViaBulkSmsBd(string $to, string $message): array
    {
        $response = Http::timeout(12)
            ->get('http://bulksmsbd.net/api/smsapi', [
                'api_key'  => $this->apiKey,
                'type'     => 'text',
                'number'   => ltrim($to, '+'),
                'senderid' => $this->from,
                'message'  => $message,
            ]);

        if ($response->successful()) {
            $code = (int) ($response->json('response_code') ?? 0);
            if ($code === 202) {
                return ['ok' => true, 'error' => null];
            }
            return ['ok' => false, 'error' => $response->json('error_message') ?? $response->body()];
        }

        return ['ok' => false, 'error' => $response->body()];
    }

    /**
     * Custom HTTP SMS Webhook
     */
    protected function sendViaCustom(string $to, string $message): array
    {
        $request = Http::timeout(12);
        if ($this->apiKey !== '') {
            $request = $request->withToken($this->apiKey);
        }

        $response = $request->post($this->apiUrl, [
            'to'      => $to,
            'from'    => $this->from,
            'message' => $message,
        ]);

        if ($response->successful()) {
            return ['ok' => true, 'error' => null];
        }

        return ['ok' => false, 'error' => $response->body()];
    }

    protected function logInfo(string $msg): void
    {
        try {
            Log::info($msg);
        } catch (\Throwable) {
            // ignore file lock
        }
    }

    protected function logError(string $msg): void
    {
        try {
            Log::error($msg);
        } catch (\Throwable) {
            // ignore file lock
        }
    }
}

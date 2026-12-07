<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppNotificationService
{
    protected bool $enabled;
    protected string $provider;
    protected string $apiUrl;
    protected string $instanceId;
    protected string $token;
    protected string $adminNumber;
    protected string $phoneNumberId;
    protected string $currencySymbol;

    public function __construct()
    {
        $config = config('services.whatsapp', []);

        $this->enabled        = (bool) ($config['enabled'] ?? true);
        $this->provider       = strtolower((string) ($config['provider'] ?? 'ultramsg'));
        $this->apiUrl         = rtrim((string) ($config['api_url'] ?? 'https://api.ultramsg.com'), '/');
        $this->instanceId     = (string) ($config['instance_id'] ?? '');
        $this->token          = (string) ($config['token'] ?? '');
        $this->adminNumber    = $this->resolveSetting('whatsapp_number', (string) ($config['admin_number'] ?? '4922175958098'));
        $this->currencySymbol = $this->resolveSetting('currency_symbol', '€');
        $this->phoneNumberId  = (string) ($config['phone_number_id'] ?? '');
    }

    /**
     * Resolves a dynamic setting from storage/app/settings.json with fallback
     */
    protected function resolveSetting(string $key, string $fallback): string
    {
        $settingsPath = storage_path('app/settings.json');
        if (File::exists($settingsPath)) {
            $settings = json_decode(File::get($settingsPath), true);
            if (!empty($settings[$key])) {
                return (string) $settings[$key];
            }
        }
        return $fallback;
    }

    /**
     * Normalize phone numbers to E.164 digits-only format (e.g. Germany 4922175958098)
     */
    public function formatPhoneNumber(string $number): string
    {
        $trimmed = trim($number);
        $hasPlus = str_starts_with($trimmed, '+');
        $cleaned = preg_replace('/[^0-9]/', '', $trimmed);

        if ($hasPlus) {
            return $cleaned;
        }

        // Convert international 00 prefix (e.g. 0049...) to digits without 00
        if (str_starts_with($cleaned, '00')) {
            return substr($cleaned, 2);
        }

        // Convert local German numbers starting with 0 (e.g. 022175958098 -> 4922175958098)
        if (str_starts_with($cleaned, '0') && strlen($cleaned) >= 9) {
            return '49' . substr($cleaned, 1);
        }

        return $cleaned;
    }

    protected function logInfo(string $message): void
    {
        try {
            Log::info($message);
        } catch (\Throwable $e) {
            // Silently ignore if log file is locked by Apache
        }
    }

    protected function logWarning(string $message): void
    {
        try {
            Log::warning($message);
        } catch (\Throwable $e) {
            // Silently ignore if log file is locked by Apache
        }
    }

    protected function logError(string $message): void
    {
        try {
            Log::error($message);
        } catch (\Throwable $e) {
            // Silently ignore if log file is locked by Apache
        }
    }

    /**
     * Send message via configured provider
     */
    public function sendMessage(string $recipientPhone, string $message): bool
    {
        if (!$this->enabled) {
            $this->logInfo('[WhatsApp] Service is disabled in configuration.');
            return false;
        }

        $to = $this->formatPhoneNumber($recipientPhone);
        if (empty($to)) {
            $this->logWarning('[WhatsApp] Cannot send message: recipient phone is empty.');
            return false;
        }

        // Check if token/credentials are provided
        if (empty($this->token)) {
            $this->logWarning("[WhatsApp Mock/Preview] Token not configured. Simulated message to {$to}:\n{$message}");
            return true;
        }

        try {
            if ($this->provider === 'meta') {
                return $this->sendViaMetaCloud($to, $message);
            }

            // Default: UltraMsg or compatible REST Gateway
            return $this->sendViaUltraMsg($to, $message);
        } catch (\Throwable $e) {
            $this->logError('[WhatsApp] Exception while sending message: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * UltraMsg / Standard Gateway Dispatch
     */
    protected function sendViaUltraMsg(string $to, string $message): bool
    {
        $instance = !empty($this->instanceId) ? $this->instanceId : 'instance';
        $endpoint = "{$this->apiUrl}/{$instance}/messages/chat";

        $response = Http::asForm()->timeout(10)->post($endpoint, [
            'token' => $this->token,
            'to'    => $to,
            'body'  => $message,
        ]);

        if ($response->successful()) {
            $this->logInfo("[WhatsApp] Message successfully sent to {$to} via UltraMsg.");
            return true;
        }

        $this->logError("[WhatsApp] UltraMsg send failed: " . $response->body());
        return false;
    }

    /**
     * Official Meta WhatsApp Cloud API Dispatch
     */
    protected function sendViaMetaCloud(string $to, string $message): bool
    {
        $phoneId = $this->phoneNumberId;
        if (empty($phoneId)) {
            $this->logError('[WhatsApp] Meta Phone Number ID is required.');
            return false;
        }

        $endpoint = "https://graph.facebook.com/v19.0/{$phoneId}/messages";

        $response = Http::withToken($this->token)
            ->timeout(10)
            ->post($endpoint, [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $to,
                'type'              => 'text',
                'text'              => [
                    'preview_url' => false,
                    'body'        => $message,
                ],
            ]);

        if ($response->successful()) {
            $this->logInfo("[WhatsApp] Message successfully sent to {$to} via Meta Cloud API.");
            return true;
        }

        $this->logError("[WhatsApp] Meta API send failed: " . $response->body());
        return false;
    }

    /**
     * 1. Alert Restaurant Admin about a New Order
     */
    public function notifyAdminNewOrder(Order $order): void
    {
        $customer = $order->user;
        $customerName  = $customer->name ?? 'Guest Customer';
        $customerPhone = $customer->mobile ?? 'Not provided';
        $paymentStatus = strtoupper($order->payment_status ?? 'PENDING');
        $address       = $order->address ?? 'Dine-in / Pickup';

        $currency = $this->currencySymbol;
        $itemsSummary = '';
        foreach ($order->items as $item) {
            $pizzaName = $item->pizza->name ?? 'Pizza';
            $itemsSummary .= "• {$pizzaName} x{$item->quantity} - {$currency}{$item->price}\n";

            if (!empty($item->extras) && is_array($item->extras)) {
                foreach ($item->extras as $extra) {
                    $extraName  = $extra['name'] ?? '';
                    $extraPrice = $extra['price'] ?? 0;
                    if ($extraName) {
                        $itemsSummary .= "   + {$extraName} ({$currency}{$extraPrice})\n";
                    }
                }
            }
        }

        $now = now()->setTimezone('Europe/Berlin')->format('d M Y, h:i A');

        $message =
"🍕 *NEW ORDER RECEIVED! (#{$order->id})*
━━━━━━━━━━━━━━━━━━━━
👤 *Customer:* {$customerName}
📞 *Phone:* {$customerPhone}
📍 *Delivery Address:* {$address}
💰 *Total Amount:* {$currency} {$order->total}
💳 *Payment Status:* {$paymentStatus}
━━━━━━━━━━━━━━━━━━━━
*Items Ordered:*
{$itemsSummary}━━━━━━━━━━━━━━━━━━━━
🕒 *Time:* {$now}
_Please log in to your admin dashboard to prepare this order._";

        $this->sendMessage($this->adminNumber, $message);
    }

    /**
     * 2. Send Order Confirmation Ticket to Customer
     */
    public function notifyCustomerOrderPlaced(Order $order): void
    {
        $customer = $order->user;
        if (!$customer || empty($customer->mobile)) {
            return;
        }

        $customerName = $customer->name ?? 'Customer';
        $totalFormatted = number_format((float) $order->total, 2);
        $currency = $this->currencySymbol;

        $message =
"🍕 *Hello {$customerName}!*
Thank you for ordering with Pizza Napoli!

Your order *#{$order->id}* for *{$currency}{$totalFormatted}* has been received and confirmed.

📍 *Delivery to:* {$order->address}
⏱️ *Estimated Delivery:* 30 - 45 Minutes

_We will notify you on WhatsApp as soon as your pizza is on the way!_";

        $this->sendMessage($customer->mobile, $message);
    }

    /**
     * 3. Send Status Change Alerts (Processing, Shipped, Completed)
     */
    public function notifyCustomerStatusUpdate(Order $order, string $newStatus): void
    {
        $customer = $order->user;
        if (!$customer || empty($customer->mobile)) {
            return;
        }

        $statusText = match ($newStatus) {
            'processing' => '👩‍🍳 Your pizza is now in the wood-fired oven being baked to perfection!',
            'shipped'    => '🛵 Great news! The delivery rider is on the way with your hot pizza!',
            'completed'  => '🎉 Your order has been delivered! Enjoy your meal, and thank you for ordering with us!',
            'cancelled'  => '❌ Your order #{$order->id} has been cancelled. If you have questions, please reach out to us.',
            default      => "Your order status has been updated to: *{$newStatus}*"
        };

        $message =
"🍕 *PIZZA ORDER UPDATE (#{$order->id})*
━━━━━━━━━━━━━━━━━━━━
{$statusText}
━━━━━━━━━━━━━━━━━━━━
_Thank you for choosing Pizza Delicious!_";

        $this->sendMessage($customer->mobile, $message);
    }
}

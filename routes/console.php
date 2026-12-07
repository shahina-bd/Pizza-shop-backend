<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('whatsapp:test {phone? : The phone number to test with}', function (?string $phone = null) {
    $wa = app(\App\Services\WhatsAppNotificationService::class);
    $target = $phone ?: config('services.whatsapp.admin_number', '4922175958098');

    $this->info("Sending test WhatsApp message to: {$target}...");
    $success = $wa->sendMessage($target, "🍕 *Pizza Delicious Test Alert*\n━━━━━━━━━━━━━━━━━━━━\nHello! Your WhatsApp API integration is connected and working perfectly! 🎉\nTime: " . now()->toDayDateTimeString());

    if ($success) {
        $this->info("✅ Message dispatched successfully!");
    } else {
        $this->error("❌ Message dispatch failed. Check your storage/logs/laravel.log.");
    }
})->purpose('Test automated WhatsApp message sending via API');

Artisan::command('sms:test {phone : The mobile number to send a test OTP SMS to}', function (string $phone) {
    $sms = app(\App\Services\SmsNotificationService::class);
    $otp = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);

    $this->info("Sending test SMS OTP ({$otp}) to: " . $sms->formatE164($phone) . "...");
    $result = $sms->sendOtp($phone, $otp);

    if ($result['sent']) {
        $this->info("✅ SMS dispatched successfully via {$result['provider']}!");
    } else {
        $this->error("❌ SMS not sent ({$result['provider']}): " . ($result['error'] ?? 'Unknown error'));
    }
})->purpose('Test Admin Login SMS OTP delivery');

Artisan::command('mail:test {email : The email address to send a test OTP email to}', function (string $email) {
    $otp = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
    $this->info("Sending test OTP email ({$otp}) to: {$email} using mailer: " . config('mail.default') . "...");
    try {
        \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\OtpMail($otp, 'Admin'));
        $this->info("✅ Test OTP email sent successfully!");
    } catch (\Throwable $e) {
        $this->error("❌ Failed to send email: " . $e->getMessage());
    }
})->purpose('Test Admin Login Email OTP delivery');

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\OtpMail;
use App\Models\User;
use App\Services\SmsNotificationService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AuthController extends Controller
{
    /**
     * Find admin/user by mobile number OR email address
     */
    protected function findUserByIdentifier(string $identifier): ?User
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            return null;
        }

        // Direct email lookup if input looks like an email
        if (str_contains($trimmed, '@')) {
            return User::where('email', $trimmed)->first();
        }

        $user = User::where('mobile', $trimmed)->first();
        if ($user) {
            return $user;
        }

        $digitsOnly = preg_replace('/[^0-9]/', '', $trimmed);
        if ($digitsOnly === '') {
            return null;
        }

        $candidates = array_unique(array_filter([
            $digitsOnly,
            '+' . $digitsOnly,
            str_starts_with($digitsOnly, '00') ? '+' . substr($digitsOnly, 2) : null,
            str_starts_with($digitsOnly, '49') ? '0' . substr($digitsOnly, 2) : null,
            str_starts_with($digitsOnly, '0') ? '+49' . substr($digitsOnly, 1) : null,
            str_starts_with($digitsOnly, '0') ? '49' . substr($digitsOnly, 1) : null,
            str_starts_with($digitsOnly, '880') ? '0' . substr($digitsOnly, 3) : null,
            str_starts_with($digitsOnly, '01') && strlen($digitsOnly) === 11 ? '+88' . $digitsOnly : null,
            str_starts_with($digitsOnly, '01') && strlen($digitsOnly) === 11 ? '88' . $digitsOnly : null,
        ]));

        return User::whereIn('mobile', $candidates)->first();
    }

    /**
     * Check whether a real outbound mailer (SMTP / sendmail / postmark / ses / resend) is configured
     */
    protected function isRealMailerConfigured(): bool
    {
        $mailer = (string) config('mail.default', 'log');
        if (in_array($mailer, ['log', 'array'], true)) {
            return false;
        }

        if ($mailer === 'smtp') {
            $host = (string) config('mail.mailers.smtp.host', '');
            $username = (string) config('mail.mailers.smtp.username', '');
            return $host !== '' && $host !== '127.0.0.1' && $username !== '';
        }

        return true;
    }

    /**
     * Mask email address for safe UI display (e.g. sh••••@gmail.com)
     */
    protected function maskEmail(?string $email): ?string
    {
        if (!$email || !str_contains($email, '@')) {
            return null;
        }
        [$local, $domain] = explode('@', $email, 2);
        $visible = substr($local, 0, min(2, strlen($local)));
        return $visible . str_repeat('•', max(3, strlen($local) - strlen($visible))) . '@' . $domain;
    }

    // Send OTP via Email (Free) and optional SMS
    public function sendOtp(Request $request, SmsNotificationService $smsService)
    {
        $request->validate([
            'mobile' => 'required|string|min:5|max:120',
        ]);

        $user = $this->findUserByIdentifier($request->mobile);
        if (!$user) {
            return response()->json([
                'message' => 'No admin account found with this mobile number or email.',
            ], 422);
        }

        $otp = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $validMinutes = 5;

        $user->update([
            'otp' => $otp,
            'otp_expire_at' => now()->addMinutes($validMinutes),
        ]);

        // 1. Send OTP via Email (100% Free when SMTP/Mail is configured)
        $mailConfigured = $this->isRealMailerConfigured();
        $emailSent = false;
        $mailError = null;
        $maskedEmail = $this->maskEmail($user->email);

        if ($user->email && $mailConfigured) {
            try {
                Mail::to($user->email)->send(new OtpMail($otp, $user->name));
                $emailSent = true;
            } catch (Exception $error) {
                $mailError = $error->getMessage();
                try {
                    Log::error('Failed to send OTP email: ' . $error->getMessage());
                } catch (\Throwable) {
                    // ignore log lock
                }
            }
        }

        // 2. Also send SMS OTP if an SMS gateway is enabled & configured
        $smsResult = ['sent' => false, 'configured' => false, 'error' => null];
        if ($smsService->isConfigured() && !empty($user->mobile)) {
            $smsResult = $smsService->sendOtp($user->mobile, $otp, $validMinutes);
        }

        $maskedMobile = !empty($user->mobile) ? $smsService->maskPhoneNumber($user->mobile) : null;

        // If Email OR SMS delivered successfully -> NEVER expose OTP in API response
        if ($emailSent || $smsResult['sent']) {
            $channels = [];
            if ($emailSent && $maskedEmail) {
                $channels[] = "email ({$maskedEmail})";
            }
            if ($smsResult['sent'] && $maskedMobile) {
                $channels[] = "SMS ({$maskedMobile})";
            }
            $destText = implode(' & ', $channels);

            return response()->json([
                'message' => "6-digit OTP sent to your {$destText}. Valid for {$validMinutes} minutes.",
                'email_sent' => $emailSent,
                'mail_configured' => $mailConfigured,
                'sms_sent' => $smsResult['sent'],
                'sms_configured' => $smsResult['configured'],
                'masked_email' => $maskedEmail,
                'masked_mobile' => $maskedMobile,
                'expires_in' => $validMinutes * 60,
                'resend_after' => 60,
            ]);
        }

        // If real Mailer WAS configured but failed to send (and no SMS succeeded)
        if ($mailConfigured && !$emailSent) {
            $msg = empty($user->email)
                ? 'This admin account has no email address set. Please add an email to receive OTP.'
                : 'Failed to send OTP email. Please check your SMTP mail configuration in laravel/.env.';

            return response()->json([
                'message' => $msg,
                'email_sent' => false,
                'mail_configured' => true,
                'sms_sent' => false,
                'mail_error' => config('app.debug') ? $mailError : null,
            ], 502);
        }

        // Fallback when neither real SMTP nor SMS is configured yet (prevents admin lockout)
        $response = [
            'message' => 'Email SMTP is not configured in laravel/.env yet.',
            'email_sent' => false,
            'mail_configured' => false,
            'sms_sent' => false,
            'sms_configured' => false,
            'masked_email' => $maskedEmail,
            'masked_mobile' => $maskedMobile,
            'expires_in' => $validMinutes * 60,
            'resend_after' => 30,
        ];

        if (config('services.sms.expose_otp_when_unconfigured', true)) {
            $response['otp'] = $otp;
        }

        return response()->json($response);
    }

    // Verify OTP & Login
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'mobile' => 'required|string|min:5|max:120',
            'otp' => 'required|string|size:6',
        ]);

        $matchedUser = $this->findUserByIdentifier($request->mobile);
        if (!$matchedUser) {
            return response()->json(['message' => 'Invalid or expired OTP'], 401);
        }

        $user = User::with('roles')
            ->where('id', $matchedUser->id)
            ->where('otp', $request->otp)
            ->where('otp_expire_at', '>', now())
            ->first();

        if (!$user) {
            return response()->json(['message' => 'Invalid or expired OTP'], 401);
        }

        $primaryRole = $user->roles->first()?->name;
        $updateData = ['otp' => null, 'otp_expire_at' => null];
        if ($primaryRole && $user->role !== $primaryRole) {
            $updateData['role'] = $primaryRole;
        }

        $user->update($updateData);
        $user->load('roles');
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'user' => $user,
            'token' => $token,
        ]);
    }

    // Get Profile
    public function profile(Request $request)
    {
        return response()->json($request->user()?->load('roles'));
    }

    // Update Profile
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $user->update($request->only(['name', 'email', 'address']));
        return response()->json(['message' => 'Profile updated', 'user' => $user]);
    }

    // Update FCM Token
    public function updateFcmToken(Request $request)
    {
        $request->validate(['fcm_token' => 'required|string']);

        $request->user()->update([
            'fcm_token' => $request->fcm_token,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'FCM token synced successfully.',
        ]);
    }
}

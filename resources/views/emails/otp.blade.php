<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pizza Napoli — Admin Login OTP</title>
</head>
<body style="font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1f2937; margin: 0; padding: 24px 12px; background-color: #f3f4f6;">
    <div style="max-width: 560px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 16px rgba(0,0,0,0.08);">
        <div style="background-color: #141414; padding: 28px 24px; text-align: center; border-bottom: 3px solid #fac564;">
            <h1 style="color: #fac564; margin: 0; font-size: 24px; letter-spacing: 0.5px;">Pizza Napoli</h1>
            <p style="color: #d1d5db; margin: 6px 0 0; font-size: 13px;">Admin Portal Security Verification</p>
        </div>

        <div style="padding: 32px 28px; text-align: center;">
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 20px;">Your One-Time Verification Code</h2>

            @if($userName)
                <p style="margin: 0 0 12px; color: #4b5563; font-size: 15px;">Hello <strong>{{ $userName }}</strong>,</p>
            @else
                <p style="margin: 0 0 12px; color: #4b5563; font-size: 15px;">Hello,</p>
            @endif

            <p style="margin: 0 0 22px; color: #4b5563; font-size: 14px;">
                Use the 6-digit verification code below to sign in to the Pizza Napoli Admin Dashboard:
            </p>

            <div style="display: inline-block; background-color: #141414; color: #fac564; font-size: 34px; font-weight: 700; letter-spacing: 8px; padding: 16px 32px; border-radius: 10px; font-family: 'Courier New', Courier, monospace; border: 1px solid #fac564;">
                {{ $otp }}
            </div>

            <p style="margin: 22px 0 8px; color: #374151; font-size: 14px;">
                This code expires in <strong>5 minutes</strong>.
            </p>
            <p style="margin: 0; color: #6b7280; font-size: 13px;">
                If you did not request this login code, you can safely ignore this email.
            </p>
        </div>

        <div style="background-color: #f9fafb; padding: 18px 24px; text-align: center; border-top: 1px solid #e5e7eb; font-size: 12px; color: #6b7280;">
            <p style="margin: 0 0 4px;">&copy; {{ date('Y') }} Pizza Napoli &bull; https://pizznapoli.de</p>
            <p style="margin: 0; color: #9ca3af;">Automated security message — please do not share this OTP with anyone.</p>
        </div>
    </div>
</body>
</html>

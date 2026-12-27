<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WhatsAppOtpService
{
    /**
     * Determine whether Meta WhatsApp Cloud API credentials are present.
     */
    public function hasApiCredentials(): bool
    {
        $token = Setting::get('whatsapp_access_token') ?: config('services.whatsapp.access_token');
        $phoneId = Setting::get('whatsapp_phone_number_id') ?: config('services.whatsapp.phone_number_id');

        return !empty($token) && !empty($phoneId);
    }

    /**
     * Determine whether WhatsApp OTP verification is active and fully configured for registration.
     */
    public function isConfigured(): bool
    {
        $enabled = (bool) Setting::get('whatsapp_otp_enabled', config('services.whatsapp.otp_enabled', false));

        return $enabled && $this->hasApiCredentials();
    }

    /**
     * Locate a registered user by 10-digit mobile number (tolerant of +91 / 91 prefixes).
     */
    public function findUserByMobile(string $mobile): ?User
    {
        $tenDigits = PhoneNumber::normalize($mobile);
        if (!$tenDigits || strlen($tenDigits) !== 10) {
            return null;
        }

        return User::whereIn('mobile', [
            $tenDigits,
            '91' . $tenDigits,
            '+91' . $tenDigits,
            '0' . $tenDigits,
        ])->first();
    }

    /**
     * Clean and format Indian mobile number to E.164 without leading plus.
     */
    public function formatMobileNumber(string $mobile): string
    {
        $digits = preg_replace('/\D/', '', $mobile);

        if (strlen($digits) === 10) {
            return '91' . $digits;
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '91' . substr($digits, 1);
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return $digits;
        }

        return $digits;
    }

    /**
     * Generate 6-digit OTP, cache it, and dispatch WhatsApp message via Meta Cloud API.
     */
    public function sendOtp(string $mobileNumber): array
    {
        $formattedMobile = $this->formatMobileNumber($mobileNumber);
        $otp = (string) random_int(100000, 999999);

        // Store OTP in cache for 5 minutes
        Cache::put("whatsapp_otp:{$formattedMobile}", $otp, now()->addMinutes(5));

        return $this->dispatchOtpMessage($formattedMobile, $otp);
    }

    /**
     * Send a dedicated 6-digit WhatsApp OTP for Forgot Password recovery.
     */
    public function sendPasswordResetOtp(string $mobileNumber): array
    {
        if (!$this->hasApiCredentials()) {
            return [
                'success' => false,
                'message' => 'WhatsApp OTP service is not configured yet. Please contact the administrator.',
            ];
        }

        $formattedMobile = $this->formatMobileNumber($mobileNumber);
        $cooldownUntil = (int) Cache::get("whatsapp_pwd_reset_cooldown:{$formattedMobile}", 0);
        $nowTs = now()->timestamp;

        if ($cooldownUntil > $nowTs) {
            $waitSeconds = $cooldownUntil - $nowTs;
            return [
                'success' => false,
                'message' => "Please wait {$waitSeconds} seconds before requesting another OTP.",
                'retry_after_seconds' => $waitSeconds,
            ];
        }

        $otp = (string) random_int(100000, 999999);

        Cache::put("whatsapp_pwd_reset_otp:{$formattedMobile}", $otp, now()->addMinutes(5));
        Cache::put("whatsapp_pwd_reset_attempts:{$formattedMobile}", 0, now()->addMinutes(5));

        $result = $this->dispatchOtpMessage($formattedMobile, $otp);

        if ($result['success']) {
            Cache::put("whatsapp_pwd_reset_cooldown:{$formattedMobile}", now()->addSeconds(30)->timestamp, now()->addSeconds(30));
            $result['message'] = 'A 6-digit verification code has been sent to your WhatsApp number.';
            $result['cooldown_seconds'] = 30;
        } else {
            Cache::forget("whatsapp_pwd_reset_otp:{$formattedMobile}");
            Cache::forget("whatsapp_pwd_reset_attempts:{$formattedMobile}");
        }

        return $result;
    }

    /**
     * Verify Forgot Password WhatsApp OTP and issue a single-use 10-minute reset token.
     */
    public function verifyPasswordResetOtp(string $mobileNumber, string $otp): ?string
    {
        $formattedMobile = $this->formatMobileNumber($mobileNumber);
        $cachedOtp = Cache::get("whatsapp_pwd_reset_otp:{$formattedMobile}");

        if (empty($cachedOtp)) {
            return null;
        }

        $attemptsKey = "whatsapp_pwd_reset_attempts:{$formattedMobile}";
        $attempts = (int) Cache::get($attemptsKey, 0);

        if ($attempts >= 5) {
            Cache::forget("whatsapp_pwd_reset_otp:{$formattedMobile}");
            Cache::forget($attemptsKey);
            return null;
        }

        if (!hash_equals((string) $cachedOtp, trim($otp))) {
            $attempts++;
            if ($attempts >= 5) {
                Cache::forget("whatsapp_pwd_reset_otp:{$formattedMobile}");
                Cache::forget($attemptsKey);
            } else {
                Cache::put($attemptsKey, $attempts, now()->addMinutes(5));
            }
            return null;
        }

        // Consume OTP and issue single-use cryptographic reset token
        Cache::forget("whatsapp_pwd_reset_otp:{$formattedMobile}");
        Cache::forget($attemptsKey);

        $resetToken = Str::random(64);
        Cache::put(
            "whatsapp_pwd_reset_token:{$formattedMobile}",
            hash('sha256', $resetToken),
            now()->addMinutes(10)
        );

        return $resetToken;
    }

    /**
     * Validate a single-use password reset token issued by verifyPasswordResetOtp().
     */
    public function validatePasswordResetToken(string $mobileNumber, string $resetToken): bool
    {
        if (trim($resetToken) === '') {
            return false;
        }

        $formattedMobile = $this->formatMobileNumber($mobileNumber);
        $cachedHash = Cache::get("whatsapp_pwd_reset_token:{$formattedMobile}");

        if (empty($cachedHash) || !is_string($cachedHash)) {
            return false;
        }

        return hash_equals($cachedHash, hash('sha256', trim($resetToken)));
    }

    /**
     * Clear all password reset OTP and token state after successful password update.
     */
    public function clearPasswordResetState(string $mobileNumber): void
    {
        $formattedMobile = $this->formatMobileNumber($mobileNumber);
        Cache::forget("whatsapp_pwd_reset_otp:{$formattedMobile}");
        Cache::forget("whatsapp_pwd_reset_attempts:{$formattedMobile}");
        Cache::forget("whatsapp_pwd_reset_cooldown:{$formattedMobile}");
        Cache::forget("whatsapp_pwd_reset_token:{$formattedMobile}");
    }

    /**
     * Dispatch OTP message over Meta WhatsApp Cloud API.
     */
    protected function dispatchOtpMessage(string $formattedMobile, string $otp): array
    {
        $token = Setting::get('whatsapp_access_token') ?: config('services.whatsapp.access_token');
        $phoneId = Setting::get('whatsapp_phone_number_id') ?: config('services.whatsapp.phone_number_id');
        $templateName = Setting::get('whatsapp_otp_template') ?: config('services.whatsapp.otp_template', 'otp_verification');

        if (empty($token) || empty($phoneId)) {
            return [
                'success' => false,
                'message' => 'WhatsApp Cloud API is not configured with Token and Phone Number ID.',
            ];
        }

        try {
            $endpoint = "https://graph.facebook.com/v20.0/{$phoneId}/messages";

            // If a template name is provided, send using standard Meta Authentication/Utility template payload
            if (!empty($templateName)) {
                $payload = [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $formattedMobile,
                    'type' => 'template',
                    'template' => [
                        'name' => $templateName,
                        'language' => [
                            'code' => 'en',
                        ],
                        'components' => [
                            [
                                'type' => 'body',
                                'parameters' => [
                                    [
                                        'type' => 'text',
                                        'text' => $otp,
                                    ],
                                ],
                            ],
                            [
                                'type' => 'button',
                                'sub_type' => 'url',
                                'index' => '0',
                                'parameters' => [
                                    [
                                        'type' => 'text',
                                        'text' => $otp,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ];
            } else {
                // Fallback direct text message with origin-bound @domain #otp last line
                $appName = config('app.name', 'iCard Maker');
                $host = parse_url((string) config('app.url', ''), PHP_URL_HOST);
                $body = "Your {$appName} verification OTP is: *{$otp}*. Valid for 5 minutes. Please do not share this code.";
                if (!empty($host)) {
                    $body .= "\n\n@{$host} #{$otp}";
                }
                $payload = [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $formattedMobile,
                    'type' => 'text',
                    'text' => [
                        'preview_url' => false,
                        'body' => $body,
                    ],
                ];
            }

            $response = Http::withToken($token)
                ->timeout(15)
                ->post($endpoint, $payload);

            if ($response->successful()) {
                Log::info("WhatsApp OTP dispatched to {$formattedMobile}");
                return [
                    'success' => true,
                    'message' => 'OTP sent successfully to your WhatsApp number.',
                    'expires_in_seconds' => 300,
                ];
            }

            // If template button sub_type caused an error (e.g. template without URL button), retry with body-only component
            if (!empty($templateName) && isset($payload['template']['components'][1])) {
                $fallbackPayload = $payload;
                $fallbackPayload['template']['components'] = [
                    [
                        'type' => 'body',
                        'parameters' => [
                            [
                                'type' => 'text',
                                'text' => $otp,
                            ],
                        ],
                    ],
                ];

                $retryResponse = Http::withToken($token)
                    ->timeout(15)
                    ->post($endpoint, $fallbackPayload);

                if ($retryResponse->successful()) {
                    return [
                        'success' => true,
                        'message' => 'OTP sent successfully to your WhatsApp number.',
                        'expires_in_seconds' => 300,
                    ];
                }
            }

            $errData = $response->json('error') ?? [];
            $errorMessage = $errData['message'] ?? 'Failed to send WhatsApp message via Meta API.';
            Log::error('WhatsApp Cloud API Error', ['response' => $response->body()]);

            return [
                'success' => false,
                'message' => $errorMessage,
            ];
        } catch (\Throwable $e) {
            Log::error('WhatsApp Dispatch Exception', ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => 'Network error while sending WhatsApp message: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Verify OTP code against cached value.
     */
    public function verifyOtp(string $mobileNumber, string $otp, bool $consume = true): bool
    {
        $formattedMobile = $this->formatMobileNumber($mobileNumber);
        $cachedOtp = Cache::get("whatsapp_otp:{$formattedMobile}");

        if (!empty($cachedOtp) && (string)$cachedOtp === trim($otp)) {
            if ($consume) {
                Cache::forget("whatsapp_otp:{$formattedMobile}");
            }
            // Mark mobile as verified for 15 minutes to allow registration completion
            Cache::put("whatsapp_otp_verified:{$formattedMobile}", true, now()->addMinutes(15));
            return true;
        }

        return false;
    }

    /**
     * Check if a mobile number was recently verified via WhatsApp OTP.
     */
    public function isMobileVerified(string $mobileNumber): bool
    {
        $formattedMobile = $this->formatMobileNumber($mobileNumber);
        return (bool) Cache::get("whatsapp_otp_verified:{$formattedMobile}", false);
    }

    /**
     * Consume/clear verification status after successful registration.
     */
    public function clearVerification(string $mobileNumber): void
    {
        $formattedMobile = $this->formatMobileNumber($mobileNumber);
        Cache::forget("whatsapp_otp:{$formattedMobile}");
        Cache::forget("whatsapp_otp_verified:{$formattedMobile}");
    }
}

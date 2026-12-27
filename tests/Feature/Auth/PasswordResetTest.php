<?php

namespace Tests\Feature\Auth;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function configureMockWhatsApp(): void
    {
        Setting::set('whatsapp_access_token', 'mock-wa-token', 'whatsapp', true);
        Setting::set('whatsapp_phone_number_id', '1234567890', 'whatsapp', false);
        Setting::set('whatsapp_otp_template', 'otp_verification', 'whatsapp', false);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.mock123']],
            ], 200),
        ]);
    }

    public function test_forgot_password_screen_renders_whatsapp_mobile_step(): void
    {
        $this->get('/forgot-password')
            ->assertOk()
            ->assertSeeVolt('pages.auth.forgot-password')
            ->assertSee('Forgot Password?')
            ->assertSee('Send WhatsApp OTP');
    }

    public function test_unregistered_mobile_is_rejected_on_forgot_password(): void
    {
        $this->configureMockWhatsApp();

        Volt::test('pages.auth.forgot-password')
            ->set('mobile', '9876543210')
            ->call('sendWhatsAppResetOtp')
            ->assertHasErrors(['mobile'])
            ->assertSet('step', 1);
    }

    public function test_web_forgot_password_three_step_whatsapp_otp_flow_updates_password(): void
    {
        $this->configureMockWhatsApp();

        $user = User::factory()->create([
            'mobile' => '9876501234',
            'password' => Hash::make('OldPassword123'),
        ]);

        // Step 1 -> Send WhatsApp OTP
        $component = Volt::test('pages.auth.forgot-password')
            ->set('mobile', '9876501234')
            ->call('sendWhatsAppResetOtp')
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $cachedOtp = Cache::get('whatsapp_pwd_reset_otp:919876501234');
        $this->assertNotEmpty($cachedOtp);

        // Wrong OTP stays on Step 2 with error
        $component->set('otp', '000000')
            ->call('verifyResetOtpStep')
            ->assertHasErrors(['otp'])
            ->assertSet('step', 2);

        // Valid OTP advances to Step 3 and consumes OTP
        $component->set('otp', (string) $cachedOtp)
            ->call('verifyResetOtpStep')
            ->assertHasNoErrors()
            ->assertSet('step', 3);

        $this->assertNull(Cache::get('whatsapp_pwd_reset_otp:919876501234'));

        // Step 3 -> Set new password & redirect to login
        $component->set('password', 'NewSecurePass456')
            ->call('completePasswordReset')
            ->assertHasNoErrors()
            ->assertRedirect(route('login', absolute: false));

        $this->assertTrue(Hash::check('NewSecurePass456', $user->fresh()->password));
    }

    public function test_api_forgot_password_whatsapp_otp_endpoints_and_brute_force_limit(): void
    {
        $this->configureMockWhatsApp();

        $user = User::factory()->create([
            'mobile' => '9876505678',
            'password' => Hash::make('InitialPass123'),
        ]);

        // 1. Send OTP via API
        $this->postJson('/api/forgot-password/send-otp', [
            'mobile' => '9876505678',
        ])->assertOk()->assertJsonPath('success', true);

        $otp = (string) Cache::get('whatsapp_pwd_reset_otp:919876505678');
        $this->assertSame(6, strlen($otp));

        // 2. Resend immediately hits 30s cooldown
        $this->postJson('/api/forgot-password/send-otp', [
            'mobile' => '9876505678',
        ])->assertStatus(422);

        // 3. Verify OTP -> receives reset_token
        $verify = $this->postJson('/api/forgot-password/verify-otp', [
            'mobile' => '9876505678',
            'otp' => $otp,
        ])->assertOk()->assertJsonPath('success', true);

        $resetToken = $verify->json('reset_token');
        $this->assertNotEmpty($resetToken);

        // 4. Tampered reset_token is rejected
        $this->postJson('/api/forgot-password/reset', [
            'mobile' => '9876505678',
            'reset_token' => str_repeat('x', 64),
            'password' => 'BrandNewPass789',
        ])->assertStatus(422);

        // 5. Valid reset_token updates password and cannot be reused
        $this->postJson('/api/forgot-password/reset', [
            'mobile' => '9876505678',
            'reset_token' => $resetToken,
            'password' => 'BrandNewPass789',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('BrandNewPass789', $user->fresh()->password));

        // Replay of the same reset_token fails
        $this->postJson('/api/forgot-password/reset', [
            'mobile' => '9876505678',
            'reset_token' => $resetToken,
            'password' => 'AnotherPass999',
        ])->assertStatus(422);
    }
}

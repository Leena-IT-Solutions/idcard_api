<?php

namespace Tests\Feature\Auth;

use App\Models\OrganizationPress;
use App\Models\PrintingPress;
use App\Models\PrintingPressUser;
use App\Models\Role;
use App\Models\School;
use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsAppOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\TestCase;

class RegistrationWizardTest extends TestCase
{
    use RefreshDatabase;

    public function test_parent_completes_clean_3_step_wizard_without_confirm_password(): void
    {
        $component = Volt::test('pages.auth.register')
            ->assertSet('step', 1)
            ->assertSet('accountType', '')
            ->call('chooseAccountType', 'parent')
            ->assertSet('step', 1)
            ->assertSet('accountType', 'parent')
            ->call('nextFromStep1')
            ->assertSet('step', 2)
            ->set('mobile', '9876509001')
            ->call('sendWhatsAppOtp')
            ->assertSet('step', 3)
            ->set('name', 'Anita Deshmukh')
            ->set('email', 'anita@parent.com')
            ->set('password', 'Password@123')
            ->call('submitCredentialsStep')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'anita@parent.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->hasRole('parent'));
    }

    public function test_organization_completes_4_step_wizard_with_whatsapp_otp_and_creates_workspace(): void
    {
        Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);
        $pressOwner = User::factory()->create(['mobile' => '9876509010']);
        $press = PrintingPress::create([
            'name' => 'Prime ID Press',
            'owner_user_id' => $pressOwner->id,
            'city' => 'Mumbai',
        ]);
        PrintingPressUser::create([
            'printing_press_id' => $press->id,
            'user_id' => $pressOwner->id,
            'role' => PrintingPressUser::ROLE_OWNER,
        ]);

        // Enable WhatsApp OTP in Settings
        Setting::set('whatsapp_otp_enabled', 1, 'whatsapp', false);
        Setting::set('whatsapp_access_token', 'test_meta_token', 'whatsapp', true);
        Setting::set('whatsapp_phone_number_id', '1234567890', 'whatsapp', false);
        Setting::set('organization_signup_bonus_credits', 75, 'partner', false);

        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test']]], 200),
        ]);

        $component = Volt::test('pages.auth.register')
            ->call('chooseAccountType', 'organization')
            ->assertSet('step', 1)
            ->call('nextFromStep1')
            ->assertSet('step', 2)
            ->set('mobile', '9876509002')
            ->call('sendWhatsAppOtp')
            ->assertSet('otpSent', true)
            ->assertSet('step', 2);

        // Wrong OTP stays on Step 2 with error
        $component
            ->set('otp', '000000')
            ->call('verifyMobileOtpStep')
            ->assertHasErrors(['otp'])
            ->assertSet('step', 2);

        // Read actual cached OTP and verify Step 2 -> Step 3
        $formatted = (new WhatsAppOtpService())->formatMobileNumber('9876509002');
        $realOtp = (string) Cache::get("whatsapp_otp:{$formatted}");
        $this->assertMatchesRegularExpression('/^\d{6}$/', $realOtp);

        $component
            ->set('otp', $realOtp)
            ->call('verifyMobileOtpStep')
            ->assertHasNoErrors()
            ->assertSet('isOtpVerified', true)
            ->assertSet('step', 3);

        // Step 3: Credentials -> advances to Step 4
        $component
            ->set('name', 'Kiran Kulkarni')
            ->set('email', 'kiran@techcorp.in')
            ->set('password', 'Password@123')
            ->call('submitCredentialsStep')
            ->assertHasNoErrors()
            ->assertSet('step', 4);

        // Step 4: Create Company Organization + link Press by code
        $component
            ->set('orgType', School::TYPE_COMPANY)
            ->set('orgName', 'TechCorp India Pvt Ltd')
            ->set('orgAddress', 'Hinjewadi, Pune')
            ->set('orgCode', 'TC-01')
            ->set('partnerPressCode', $press->invite_code)
            ->call('completeStep4Registration')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'kiran@techcorp.in')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->hasRole('school_admin'));

        $org = School::where('name', 'TechCorp India Pvt Ltd')->firstOrFail();
        $this->assertSame(School::TYPE_COMPANY, $org->type);
        $this->assertSame(75, $org->credits_balance);
        $this->assertSame($org->id, session('active_school_id'));

        $this->assertDatabaseHas('organization_press', [
            'school_id' => $org->id,
            'printing_press_id' => $press->id,
            'status' => OrganizationPress::STATUS_ACTIVE,
        ]);
    }

    public function test_step_2_immediately_rejects_already_registered_mobile_number(): void
    {
        User::factory()->create(['mobile' => '9876509099']);

        Volt::test('pages.auth.register')
            ->call('chooseAccountType', 'printing_press')
            ->assertSet('step', 1)
            ->call('nextFromStep1')
            ->assertSet('step', 2)
            ->set('mobile', '9876509099')
            ->call('sendWhatsAppOtp')
            ->assertHasErrors(['mobile'])
            ->assertSet('step', 2);
    }
}

<?php

namespace Tests\Feature;

use App\Models\PrintingPress;
use App\Models\PrintingPressUser;
use App\Models\Role;
use App\Models\School;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PrintingPressPhase1Test extends TestCase
{
    use RefreshDatabase;

    public function test_printing_press_can_self_register_with_free_account_and_invite_code(): void
    {
        $component = Volt::test('pages.auth.register')
            ->set('accountType', 'printing_press')
            ->set('pressName', 'Apex Card Printers')
            ->set('pressCity', 'Pune')
            ->set('pressGstin', '27abcde1234f1z5')
            ->set('name', 'Vikram Joshi')
            ->set('email', 'vikram@apexpress.com')
            ->set('mobile', '9876543201')
            ->set('password', 'Password@123')
            ->set('password_confirmation', 'Password@123')
            ->call('register');

        $component
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'vikram@apexpress.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->hasRole('printing_press'));

        $press = PrintingPress::where('owner_user_id', $user->id)->firstOrFail();
        $this->assertSame('Apex Card Printers', $press->name);
        $this->assertSame('Pune', $press->city);
        $this->assertSame('27ABCDE1234F1Z5', $press->gstin);
        $this->assertSame('active', $press->status);
        $this->assertStringStartsWith('PRS-', $press->invite_code);

        $this->assertDatabaseHas('printing_press_users', [
            'printing_press_id' => $press->id,
            'user_id' => $user->id,
            'role' => PrintingPressUser::ROLE_OWNER,
        ]);
    }

    public function test_organization_welcome_bonus_uses_configurable_setting(): void
    {
        Setting::set('organization_signup_bonus_credits', 120, 'partner', false);

        $school = School::create([
            'name' => 'Sunrise Academy',
            'address' => 'Nagpur',
            'contact_number' => '9876500001',
        ]);

        $this->assertSame(120, $school->fresh()->credits_balance);
        $this->assertDatabaseHas('credit_transactions', [
            'school_id' => $school->id,
            'type' => 'welcome_bonus',
            'credits' => 120,
        ]);

        // Zero starter credits disables welcome transaction
        Setting::set('organization_signup_bonus_credits', 0, 'partner', false);
        $zeroSchool = School::create([
            'name' => 'Zero Bonus Corp',
            'address' => 'Mumbai',
            'contact_number' => '9876500002',
        ]);
        $this->assertSame(0, $zeroSchool->fresh()->credits_balance);
    }

    public function test_press_owner_can_update_profile_and_manage_staff_logins(): void
    {
        Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);
        Role::firstOrCreate(['slug' => 'parent'], ['name' => 'Parent']);

        $owner = User::factory()->create(['mobile' => '9876511111']);
        $owner->assignRole('printing_press');

        $press = PrintingPress::create([
            'name' => 'Metro Cards',
            'owner_user_id' => $owner->id,
            'mobile' => '9876511111',
            'email' => $owner->email,
            'city' => 'Mumbai',
        ]);
        PrintingPressUser::create([
            'printing_press_id' => $press->id,
            'user_id' => $owner->id,
            'role' => PrintingPressUser::ROLE_OWNER,
        ]);

        $this->actingAs($owner);

        // Update press details
        Volt::test('press.profile')
            ->set('name', 'Metro ID Studio')
            ->set('city', 'Thane')
            ->set('state', 'Maharashtra')
            ->call('saveProfile')
            ->assertHasNoErrors();

        $this->assertSame('Metro ID Studio', $press->fresh()->name);
        $this->assertSame('Thane', $press->fresh()->city);

        // Create new staff login
        Volt::test('press.profile')
            ->set('staffMode', 'create')
            ->set('newStaffName', 'Rohan Operator')
            ->set('newStaffEmail', 'rohan@metroid.com')
            ->set('newStaffMobile', '9876522222')
            ->set('newStaffPassword', 'Password@123')
            ->call('addStaffMember')
            ->assertHasNoErrors();

        $staffUser = User::where('email', 'rohan@metroid.com')->firstOrFail();
        $this->assertTrue($staffUser->hasRole('printing_press'));

        $staffLink = PrintingPressUser::where('printing_press_id', $press->id)
            ->where('user_id', $staffUser->id)
            ->firstOrFail();
        $this->assertSame('staff', $staffLink->role);

        // Remove staff login
        Volt::test('press.profile')
            ->call('removeStaffMember', $staffLink->id)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('printing_press_users', ['id' => $staffLink->id]);
        $this->assertFalse($staffUser->fresh()->hasRole('printing_press'));
    }

    public function test_saas_admin_can_verify_and_suspend_presses(): void
    {
        Role::firstOrCreate(['slug' => 'saas_admin'], ['name' => 'SaaS Admin']);
        Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);

        $admin = User::factory()->create(['mobile' => '9876533333']);
        $admin->assignRole('saas_admin');

        $owner = User::factory()->create(['mobile' => '9876544444']);
        $press = PrintingPress::create([
            'name' => 'Star Printers',
            'owner_user_id' => $owner->id,
            'city' => 'Surat',
        ]);

        $this->actingAs($admin);

        Volt::test('presses.admin-index')
            ->call('toggleVerify', $press->id)
            ->assertHasNoErrors();

        $this->assertNotNull($press->fresh()->verified_at);

        Volt::test('presses.admin-index')
            ->call('toggleSuspend', $press->id)
            ->assertHasNoErrors();

        $this->assertSame(PrintingPress::STATUS_SUSPENDED, $press->fresh()->status);
    }
}

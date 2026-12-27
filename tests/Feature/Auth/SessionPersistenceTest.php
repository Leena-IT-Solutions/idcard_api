<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\School;
use App\Models\SchoolUserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class SessionPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_session_lifetime_and_remember_duration_are_extended(): void
    {
        $this->assertGreaterThanOrEqual(43200, config('session.lifetime'));
        $this->assertFalse(config('session.expire_on_close'));
        $this->assertSame(576000, config('auth.guards.web.remember'));
    }

    public function test_login_remembers_user_by_default(): void
    {
        $user = User::factory()->create([
            'mobile' => '9876543210',
            'remember_token' => null,
        ]);

        $component = Volt::test('pages.auth.login');
        $component->assertSet('form.remember', true);

        $component
            ->set('form.login', $user->email)
            ->set('form.password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->remember_token);
    }

    public function test_keep_alive_endpoint_returns_csrf_token_and_auth_state(): void
    {
        $guestResponse = $this->getJson(route('session.keep-alive'));
        $guestResponse
            ->assertOk()
            ->assertJson([
                'authenticated' => false,
            ])
            ->assertJsonStructure(['token', 'authenticated']);

        $user = User::factory()->create(['mobile' => '9876543211']);
        $authResponse = $this->actingAs($user)->getJson(route('session.keep-alive'));
        $authResponse
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
            ]);
    }

    public function test_active_school_context_is_restored_when_session_is_renewed(): void
    {
        $user = User::factory()->create(['mobile' => '9876543212']);
        $role = Role::firstOrCreate(
            ['slug' => 'school_admin'],
            ['name' => 'School Admin']
        );
        $user->roles()->syncWithoutDetaching([$role->id]);

        $school = School::create([
            'name' => 'Test Academy',
            'address' => 'Mumbai',
            'contact_number' => '9876543210',
        ]);

        SchoolUserRole::create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
        ]);

        // Simulate returning directly to /students with an empty session (as happens after Remember-Me re-auth)
        $response = $this->actingAs($user)->get('/students');

        $response->assertOk();
        $this->assertEquals($school->id, session('active_school_id'));
    }
}

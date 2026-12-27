<?php

namespace Tests\Feature;

use App\Models\OrganizationPress;
use App\Models\PrintingPress;
use App\Models\PrintingPressUser;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolUserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PrintingPressPhase3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUpRoles(): void
    {
        Role::firstOrCreate(['slug' => 'saas_admin'], ['name' => 'SaaS Admin']);
        Role::firstOrCreate(['slug' => 'school_admin'], ['name' => 'School Admin']);
        Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);
        Role::firstOrCreate(['slug' => 'parent'], ['name' => 'Parent']);
    }

    public function test_press_can_create_organization_invite_owner_and_enforce_boundaries(): void
    {
        $this->setUpRoles();

        $pressOwner = User::factory()->create(['mobile' => '9876501001']);
        $pressOwner->assignRole('printing_press');

        $press = PrintingPress::create([
            'name' => 'Royal Card Press',
            'owner_user_id' => $pressOwner->id,
            'city' => 'Nashik',
        ]);
        PrintingPressUser::create([
            'printing_press_id' => $press->id,
            'user_id' => $pressOwner->id,
            'role' => PrintingPressUser::ROLE_OWNER,
        ]);

        $clientAdmin = User::factory()->create([
            'mobile' => '9876501002',
            'email' => 'admin@royalclient.edu',
        ]);
        $clientAdmin->assignRole('parent');

        // Press creates a client organization and invites the client admin
        $this->actingAs($pressOwner);
        Volt::test('schools.index')
            ->set('type', School::TYPE_SCHOOL)
            ->set('name', 'Royal Client School')
            ->set('contact_number', '9876501002')
            ->set('address', 'Nashik Road')
            ->set('adminInviteMobile', '9876501002')
            ->call('saveSchool')
            ->assertHasNoErrors();

        $school = School::where('name', 'Royal Client School')->firstOrFail();
        $this->assertSame($press->id, $school->created_by_press_id);

        // Press is linked via organization_press, NOT as direct school_admin owner
        $this->assertDatabaseHas('organization_press', [
            'school_id' => $school->id,
            'printing_press_id' => $press->id,
            'linked_via' => OrganizationPress::LINKED_CREATED,
            'status' => OrganizationPress::STATUS_ACTIVE,
        ]);
        $this->assertFalse($pressOwner->isDirectOrgAdmin($school->id));
        $this->assertTrue($pressOwner->canManageOrgOperations($school->id));
        $this->assertContains($school->id, $pressOwner->accessibleSchoolIds());

        // Client admin received pending ownership invitation
        $this->assertDatabaseHas('school_invitations', [
            'school_id' => $school->id,
            'mobile' => '9876501002',
            'status' => 'pending',
        ]);

        // Press CAN access operational pages for linked organization
        $this->withSession(['active_school_id' => $school->id])->get('/campaigns')->assertOk();
        $this->withSession(['active_school_id' => $school->id])->get('/grades-divisions')->assertOk();
        $this->withSession(['active_school_id' => $school->id])->get('/students')->assertOk();
        $this->withSession(['active_school_id' => $school->id])->get('/templates')->assertOk();
        $this->withSession(['active_school_id' => $school->id])->get('/exports')->assertOk();

        // Press CANNOT access organization billing, user roles, printing partners, or delete the organization
        $this->withSession(['active_school_id' => $school->id])->get('/billing')->assertForbidden();
        $this->withSession(['active_school_id' => $school->id])->get('/user-roles')->assertForbidden();
        $this->withSession(['active_school_id' => $school->id])->get('/printing-partners')->assertForbidden();

        // Press cannot see unlinked organizations
        $unlinkedSchool = School::create([
            'name' => 'Private Unlinked School',
            'address' => 'Delhi',
            'contact_number' => '9876501999',
        ]);
        $this->assertNotContains($unlinkedSchool->id, $pressOwner->accessibleSchoolIds());
    }

    public function test_invite_link_auto_links_press_and_org_admin_can_revoke_and_relink(): void
    {
        $this->setUpRoles();

        $pressOwner = User::factory()->create(['mobile' => '9876502001']);
        $pressOwner->assignRole('printing_press');
        $press = PrintingPress::create([
            'name' => 'QuickPrint Partners',
            'owner_user_id' => $pressOwner->id,
            'city' => 'Ahmedabad',
        ]);
        PrintingPressUser::create([
            'printing_press_id' => $press->id,
            'user_id' => $pressOwner->id,
            'role' => PrintingPressUser::ROLE_OWNER,
        ]);

        // Visitor opens /register?press=CODE and signs up as Organization Admin
        $this->get('/register?press=' . $press->invite_code)->assertOk();

        Volt::test('pages.auth.register')
            ->set('invitedPressCode', $press->invite_code)
            ->set('accountType', 'organization')
            ->set('name', 'Meera Principal')
            ->set('email', 'meera@greenvalley.edu')
            ->set('mobile', '9876502002')
            ->set('password', 'Password@123')
            ->set('password_confirmation', 'Password@123')
            ->call('register')
            ->assertHasNoErrors();

        $orgAdmin = User::where('email', 'meera@greenvalley.edu')->firstOrFail();
        $this->actingAs($orgAdmin);

        // Create organization (auto-fills pending_press_invite_code from session)
        Volt::test('schools.index')
            ->assertSet('partnerPressCode', '')
            ->call('openCreateModal')
            ->assertSet('partnerPressCode', $press->invite_code)
            ->set('name', 'Green Valley High School')
            ->set('contact_number', '9876502002')
            ->set('address', 'Ahmedabad')
            ->call('saveSchool')
            ->assertHasNoErrors();

        $school = School::where('name', 'Green Valley High School')->firstOrFail();
        $link = OrganizationPress::where('school_id', $school->id)
            ->where('printing_press_id', $press->id)
            ->firstOrFail();

        $this->assertSame(OrganizationPress::LINKED_INVITE_LINK, $link->linked_via);
        $this->assertSame(OrganizationPress::STATUS_ACTIVE, $link->status);
        $this->assertContains($school->id, $pressOwner->fresh()->accessibleSchoolIds());

        // Organization Admin revokes the press from Printing Partners
        session(['active_school_id' => $school->id]);
        Volt::test('printing-partners.index')
            ->call('confirmRevoke', $link->id)
            ->call('revokeAccess')
            ->assertHasNoErrors();

        $this->assertSame(OrganizationPress::STATUS_REVOKED, $link->fresh()->status);
        $this->assertNotContains($school->id, $pressOwner->fresh()->accessibleSchoolIds());

        // Immediately after revocation, the press receives 403 on operational pages
        $this->actingAs($pressOwner);
        $this->withSession(['active_school_id' => $school->id])->get('/campaigns')->assertForbidden();
        $this->withSession(['active_school_id' => $school->id])->get('/students')->assertForbidden();

        // Organization Admin can authorize a press again by code
        $this->actingAs($orgAdmin);
        session(['active_school_id' => $school->id]);
        Volt::test('printing-partners.index')
            ->set('partnerCode', $press->invite_code)
            ->call('linkPressByCode')
            ->assertHasNoErrors();

        $this->assertSame(OrganizationPress::STATUS_ACTIVE, $link->fresh()->status);
        $this->assertContains($school->id, $pressOwner->fresh()->accessibleSchoolIds());
    }
}

<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignStudent;
use App\Models\CreditOrder;
use App\Models\CreditPlan;
use App\Models\Division;
use App\Models\Grade;
use App\Models\ParentAccess;
use App\Models\PrintingPress;
use App\Models\PrintingPressUser;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolInvitation;
use App\Models\SchoolTemplate;
use App\Models\SchoolUserRole;
use App\Models\SchoolUserRoleAssignment;
use App\Models\Setting;
use App\Models\Student;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Volt\Volt;
use Tests\TestCase;

class FullApplicationAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            ['name' => 'SaaS Admin', 'slug' => 'saas_admin'],
            ['name' => 'School Admin', 'slug' => 'school_admin'],
            ['name' => 'Printing Press', 'slug' => 'printing_press'],
            ['name' => 'Teacher', 'slug' => 'teacher'],
            ['name' => 'Parent', 'slug' => 'parent'],
        ] as $roleData) {
            Role::firstOrCreate(['slug' => $roleData['slug']], $roleData);
        }

        Template::firstOrCreate(
            ['id' => 'default-landscape-preset'],
            [
                'name' => 'Default Landscape Preset',
                'orientation' => 'landscape',
                'width_mm' => 85.60,
                'height_mm' => 54.00,
                'layout_config' => [
                    [
                        'id' => 'student_name',
                        'type' => 'text',
                        'label' => 'Student Name',
                        'text' => '{First Name} {Last Name}',
                        'x' => 100,
                        'y' => 60,
                        'font_size' => 16,
                        'font_weight' => 'bold',
                        'font_family' => 'Inter',
                        'color' => '#111827',
                        'align' => 'left',
                        'rotation' => 0,
                    ],
                ],
                'is_active' => true,
            ]
        );
    }

    public function test_all_public_marketing_and_keep_alive_routes_render_cleanly(): void
    {
        $routes = [
            '/',
            '/features',
            '/how-it-works',
            '/for-schools',
            '/for-printing-companies',
            '/mobile-app',
            '/pricing',
            '/contact',
            '/privacy-policy',
            '/login',
            '/register',
            '/forgot-password',
        ];

        foreach ($routes as $uri) {
            $this->get($uri)->assertOk();
        }

        $this->getJson('/session/keep-alive')
            ->assertOk()
            ->assertJsonStructure(['token', 'authenticated']);
    }

    public function test_dual_login_works_with_both_email_and_mobile(): void
    {
        $user = User::factory()->create([
            'email' => 'duallogin@example.com',
            'mobile' => '9123456780',
            'password' => bcrypt('password123'),
        ]);
        $user->assignRole('parent');

        // Login with Mobile
        Volt::test('pages.auth.login')
            ->set('form.login', '9123456780')
            ->set('form.password', 'password123')
            ->call('login')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);
        auth()->logout();

        // Login with Email
        Volt::test('pages.auth.login')
            ->set('form.login', 'duallogin@example.com')
            ->set('form.password', 'password123')
            ->call('login')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_saas_admin_modules_and_livewire_authorization_guards(): void
    {
        $saasAdmin = User::factory()->create(['mobile' => '9000000001']);
        $saasAdmin->assignRole('saas_admin');
        $saasAdmin->assignRole('parent');

        $regularSchoolAdmin = User::factory()->create(['mobile' => '9000000002']);
        $regularSchoolAdmin->assignRole('school_admin');
        $regularSchoolAdmin->assignRole('parent');

        $school = School::create([
            'name' => 'Audit Academy',
            'school_code' => 'AUD-01',
            'contact_number' => '9000000002',
            'address' => 'Pune',
        ]);

        // Non-saas_admin must be blocked (403) from invoking SaaS Admin Volt components directly
        $this->actingAs($regularSchoolAdmin);
        $this->get('/administrator')->assertForbidden();
        $this->get('/credits')->assertForbidden();
        $this->get('/users')->assertForbidden();
        $this->get('/settings')->assertForbidden();
        $this->get('/presses')->assertForbidden();

        // SaaS Admin access & operations
        $this->actingAs($saasAdmin);
        $this->get('/administrator')->assertOk()->assertSee('Printing Presses');
        $this->get('/credits')->assertOk();
        $this->get('/users')->assertOk();
        $this->get('/settings')->assertOk();
        $this->getJson('/git-info')->assertOk()->assertJsonPath('success', true);

        // User Manager: create, edit (verify 'User updated successfully.' flash), and delete guard
        $managedUser = User::factory()->create([
            'name' => 'Initial Staff',
            'email' => 'staff@example.com',
            'mobile' => '9000000099',
        ]);
        $managedUser->assignRole('parent');

        Volt::test('users.index')
            ->call('openEditModal', $managedUser->id)
            ->set('name', 'Updated Staff Name')
            ->set('selectedRoles', ['parent', 'teacher'])
            ->call('saveUser')
            ->assertHasNoErrors()
            ->assertSee('User updated successfully.');

        $this->assertSame('Updated Staff Name', $managedUser->fresh()->name);

        // Cannot delete a SaaS Admin account
        $otherSaas = User::factory()->create(['mobile' => '9000000088']);
        $otherSaas->assignRole('saas_admin');

        Volt::test('users.index')
            ->call('confirmDelete', $otherSaas->id)
            ->call('deleteUser')
            ->assertSee('SaaS Admin accounts cannot be deleted.');

        $this->assertDatabaseHas('users', ['id' => $otherSaas->id]);

        // Credits Manager: manual grant + approve pending order
        $initialBalance = $school->fresh()->credits_balance;
        Volt::test('credits.index')
            ->call('openGrantModal', $school->id)
            ->set('grantCredits', 100)
            ->set('grantAction', 'add')
            ->set('grantNote', 'QA Audit Grant')
            ->call('submitManualGrant')
            ->assertHasNoErrors();

        $this->assertSame($initialBalance + 100, $school->fresh()->credits_balance);

        // Settings Manager: update welcome bonus
        Volt::test('settings.index')
            ->set('organizationSignupBonusCredits', 75)
            ->call('savePartnerSettings')
            ->assertHasNoErrors();

        $this->assertSame(75, (int) Setting::get('organization_signup_bonus_credits'));
    }

    public function test_templates_studio_and_cross_tenant_authorization(): void
    {
        $saasAdmin = User::factory()->create(['mobile' => '9111111101']);
        $saasAdmin->assignRole('saas_admin');

        $orgAdminA = User::factory()->create(['mobile' => '9111111102']);
        $orgAdminA->assignRole('school_admin');

        $orgAdminB = User::factory()->create(['mobile' => '9111111103']);
        $orgAdminB->assignRole('school_admin');

        $schoolA = School::create(['name' => 'School A', 'school_code' => 'SCH-A', 'contact_number' => '9111111102', 'address' => 'Mumbai']);
        $schoolB = School::create(['name' => 'School B', 'school_code' => 'SCH-B', 'contact_number' => '9111111103', 'address' => 'Delhi']);

        $adminRoleId = Role::where('slug', 'school_admin')->value('id');
        SchoolUserRole::create(['user_id' => $orgAdminA->id, 'school_id' => $schoolA->id, 'role_id' => $adminRoleId]);
        SchoolUserRole::create(['user_id' => $orgAdminB->id, 'school_id' => $schoolB->id, 'role_id' => $adminRoleId]);

        $schoolATemplate = SchoolTemplate::create([
            'school_id' => $schoolA->id,
            'template_id' => 'default-landscape-preset',
            'name' => 'School A Custom Card',
            'orientation' => 'landscape',
            'width_mm' => 85.6,
            'height_mm' => 54.0,
            'layout_config' => [],
        ]);

        // Org Admin A can edit School A's template, but NOT Master templates
        $this->actingAs($orgAdminA)->withSession(['active_school_id' => $schoolA->id]);

        Volt::test('templates.edit', ['templateId' => $schoolATemplate->id, 'type' => 'school'])
            ->set('templateName', 'School A Updated Studio Card')
            ->call('saveStudioDesign')
            ->assertHasNoErrors();

        $this->assertSame('School A Updated Studio Card', $schoolATemplate->fresh()->name);

        // Org Admin B cannot open School A's template in Studio
        $this->actingAs($orgAdminB)->withSession(['active_school_id' => $schoolB->id]);
        $this->get(route('templates.edit', ['template' => $schoolATemplate->id, 'type' => 'school']))
            ->assertForbidden();

        // Org Admin B cannot open a Master template in Studio
        $this->get(route('templates.edit', ['template' => 'default-landscape-preset', 'type' => 'master']))
            ->assertForbidden();

        // SaaS Admin CAN edit Master template
        $this->actingAs($saasAdmin);
        Volt::test('templates.edit', ['templateId' => 'default-landscape-preset', 'type' => 'master'])
            ->set('templateName', 'Updated Master Preset')
            ->call('saveStudioDesign')
            ->assertHasNoErrors();

        $this->assertSame('Updated Master Preset', Template::find('default-landscape-preset')->name);
    }

    public function test_invitations_parent_portal_and_billing_ownership_flows(): void
    {
        $orgAdmin = User::factory()->create(['mobile' => '9222222201']);
        $orgAdmin->assignRole('school_admin');

        $teacherUser = User::factory()->create([
            'email' => 'invited.teacher@example.com',
            'mobile' => '9222222202',
        ]);
        $teacherUser->assignRole('parent');

        $attackerUser = User::factory()->create([
            'email' => 'attacker@example.com',
            'mobile' => '9222222203',
        ]);
        $attackerUser->assignRole('parent');

        $parentUser = User::factory()->create([
            'email' => 'parent.portal@example.com',
            'mobile' => '9222222204',
        ]);
        $parentUser->assignRole('parent');

        $school = School::create(['name' => 'Greenwood High', 'school_code' => 'GWH-01', 'contact_number' => '9222222201', 'address' => 'Pune']);
        SchoolUserRole::create([
            'user_id' => $orgAdmin->id,
            'school_id' => $school->id,
            'role_id' => Role::where('slug', 'school_admin')->value('id'),
        ]);

        $grade = Grade::create(['school_id' => $school->id, 'name' => 'Grade 5']);
        $division = Division::create(['grade_id' => $grade->id, 'name' => 'A']);
        $campaign = Campaign::create([
            'school_id' => $school->id,
            'name' => 'Annual ID 2026',
            'registration_start_date' => now()->subDay()->toDateString(),
            'registration_end_date' => now()->addMonth()->toDateString(),
        ]);

        // 1. Org Admin invites teacher via user-roles.index
        $this->actingAs($orgAdmin)->withSession(['active_school_id' => $school->id]);
        Volt::test('user-roles.index')
            ->call('openCreateModal')
            ->set('roleSlug', 'teacher')
            ->set('inviteEmail', 'invited.teacher@example.com')
            ->set('gradeId', $grade->id)
            ->set('divisionId', $division->id)
            ->call('addAssignment')
            ->call('sendInvitation')
            ->assertHasNoErrors();

        $invite = SchoolInvitation::where('school_id', $school->id)->firstOrFail();

        // 2. Attacker cannot hijack the invitation via API
        Sanctum::actingAs($attackerUser);
        $this->postJson("/api/user/invitations/{$invite->id}/accept")->assertNotFound();

        // 3. Invited teacher accepts invitation via pending-invitations Volt component
        $this->actingAs($teacherUser);
        Volt::test('layout.pending-invitations')
            ->call('acceptInvite', $invite->id);

        $this->assertTrue($teacherUser->fresh()->hasRole('teacher'));
        $this->assertEquals('accepted', $invite->fresh()->status);

        // 4. Parent Portal: authorize mobile, create child, enroll in campaign
        ParentAccess::create(['school_id' => $school->id, 'mobile' => '9222222204']);

        $this->actingAs($parentUser);
        Volt::test('dashboard.parent-portal')
            ->call('openCreateChildModal')
            ->set('first_name', 'Aarav')
            ->set('last_name', 'Patel')
            ->set('dob', '2016-06-15')
            ->set('blood_group', 'O+')
            ->set('gender', 'Male')
            ->set('address', 'Kothrud, Pune')
            ->set('pincode', '411038')
            ->set('contact_number', '9222222204')
            ->call('saveChild')
            ->assertHasNoErrors();

        $child = Student::where('user_id', $parentUser->id)->firstOrFail();

        Volt::test('dashboard.parent-portal')
            ->call('openEnrollModal', $campaign->id)
            ->set('enrollStudentId', $child->id)
            ->set('enrollGradeId', $grade->id)
            ->set('enrollDivisionId', $division->id)
            ->set('enrollRollNo', '14')
            ->call('enrollStudent')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('campaign_student', [
            'campaign_id' => $campaign->id,
            'student_id' => $child->id,
            'roll_no' => '14',
        ]);

        // 5. Billing ownership check: Org Admin can submit recharge request; non-admin gets 403 on Razorpay createOrder
        $this->actingAs($orgAdmin)->withSession(['active_school_id' => $school->id]);
        Volt::test('billing.index')
            ->set('requestedCards', 500)
            ->set('paymentMethod', 'bank_transfer')
            ->set('orderNotes', 'NEFT Ref 12345')
            ->call('submitRechargeRequest')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('credit_orders', [
            'school_id' => $school->id,
            'ordered_credits' => 500,
            'status' => 'pending',
        ]);

        $this->actingAs($attackerUser)
            ->postJson(route('razorpay.create-order'), [
                'school_id' => $school->id,
                'requested_cards' => 500,
            ])
            ->assertForbidden();
    }

    public function test_id_card_renderer_stdclass_safety_and_single_credit_deduction_on_api_export(): void
    {
        Storage::fake('local');

        // 1. Regression check: <x-id-card-renderer> with a stdClass template missing $background_image
        $stdTemplate = (object) [
            'orientation' => 'landscape',
            'layout_config' => [
                ['type' => 'text', 'text' => '{First Name}', 'x' => 20, 'y' => 20, 'font_size' => 14],
            ],
        ];
        $stdStudent = (object) ['first_name' => 'Riya', 'last_name' => 'Deshmukh'];

        $renderedHtml = Blade::render(
            '<x-id-card-renderer :template="$tpl" :student="$stu" />',
            ['tpl' => $stdTemplate, 'stu' => $stdStudent]
        );
        $this->assertStringContainsString('Riya', $renderedHtml);

        // 2. Regression check: API createExport deducts credits ONCE (not twice!) and works for scoped Teachers
        $teacher = User::factory()->create(['mobile' => '9333333301']);
        $teacher->assignRole('teacher');

        $school = School::create([
            'name' => 'Export Check School',
            'school_code' => 'EXP-01',
            'contact_number' => '9333333300',
            'address' => 'Nagpur',
        ]);
        $startingCredits = $school->fresh()->credits_balance; // 50

        $grade1 = Grade::create(['school_id' => $school->id, 'name' => 'Class 1']);
        $divA = Division::create(['grade_id' => $grade1->id, 'name' => 'A']);
        $divB = Division::create(['grade_id' => $grade1->id, 'name' => 'B']);

        $teacherRoleRow = SchoolUserRole::create([
            'user_id' => $teacher->id,
            'school_id' => $school->id,
            'role_id' => Role::where('slug', 'teacher')->value('id'),
        ]);
        SchoolUserRoleAssignment::create([
            'school_user_role_id' => $teacherRoleRow->id,
            'grade_id' => $grade1->id,
            'division_id' => $divA->id,
        ]);

        $campaign = Campaign::create([
            'school_id' => $school->id,
            'name' => 'Export Campaign 2026',
            'registration_start_date' => now()->subDay()->toDateString(),
            'registration_end_date' => now()->addMonth()->toDateString(),
        ]);

        $studentInScope = Student::create([
            'first_name' => 'Kabir',
            'last_name' => 'Joshi',
            'dob' => '2018-01-10',
            'address' => 'Nagpur',
            'pincode' => '440001',
            'contact_number' => '9333333311',
        ]);
        CampaignStudent::create([
            'campaign_id' => $campaign->id,
            'student_id' => $studentInScope->id,
            'grade_id' => $grade1->id,
            'division_id' => $divA->id,
            'status' => CampaignStudent::STATUS_VERIFIED,
        ]);

        $studentOutOfScope = Student::create([
            'first_name' => 'Meera',
            'last_name' => 'Kulkarni',
            'dob' => '2018-03-22',
            'address' => 'Nagpur',
            'pincode' => '440001',
            'contact_number' => '9333333312',
        ]);
        CampaignStudent::create([
            'campaign_id' => $campaign->id,
            'student_id' => $studentOutOfScope->id,
            'grade_id' => $grade1->id,
            'division_id' => $divB->id,
            'status' => CampaignStudent::STATUS_VERIFIED,
        ]);

        Sanctum::actingAs($teacher);

        // Attempt to export out-of-scope student -> 422 No eligible students found
        $this->postJson('/api/school-admin/exports', [
            'school_id' => $school->id,
            'campaign_id' => $campaign->id,
            'type' => 'excel_photo_zip',
            'student_ids' => [$studentOutOfScope->id],
        ])->assertStatus(422);

        // Export in-scope student -> 200 OK, status completed, and EXACTLY 1 credit deducted (50 -> 49, NOT 48!)
        $resp = $this->postJson('/api/school-admin/exports', [
            'school_id' => $school->id,
            'campaign_id' => $campaign->id,
            'type' => 'excel_photo_zip',
        ])->assertOk();

        $resp->assertJsonPath('export.status', 'completed')
            ->assertJsonPath('export.total_items', 1)
            ->assertJsonPath('credits_remaining', $startingCredits - 1);

        $this->assertSame($startingCredits - 1, $school->fresh()->credits_balance);
    }

    public function test_sanctum_rest_api_full_lifecycle(): void
    {
        $this->getJson('/api/registration-config')
            ->assertOk()
            ->assertJsonStructure(['whatsapp_otp_required']);

        // 1. Register via API
        $reg = $this->postJson('/api/register', [
            'name' => 'Mobile Parent',
            'email' => 'mobile.parent@example.com',
            'mobile' => '9444444401',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated();

        $token = $reg->json('access_token');
        $this->assertNotEmpty($token);

        // 2. Login via API using mobile number
        $login = $this->postJson('/api/login', [
            'login' => '9444444401',
            'password' => 'password123',
        ])->assertOk();

        $parentUser = User::where('mobile', '9444444401')->firstOrFail();

        // 3. Profile & Student CRUD via API
        Sanctum::actingAs($parentUser);

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('email', 'mobile.parent@example.com');

        $this->putJson('/api/user/profile', [
            'name' => 'Mobile Parent Updated',
            'email' => 'mobile.parent@example.com',
            'mobile' => '9444444401',
        ])->assertOk();

        $studentResp = $this->postJson('/api/students', [
            'first_name' => 'Vivaan',
            'last_name' => 'Sharma',
            'dob' => '2017-08-20',
            'blood_group' => 'B+',
            'gender' => 'Male',
            'address' => 'Baner, Pune',
            'pincode' => '411045',
            'contact_number' => '9444444401',
        ])->assertCreated();

        $studentId = $studentResp->json('id');

        // Another user (even without 'parent' role, e.g. press-only user) cannot read/modify Vivaan
        $pressOnlyUser = User::factory()->create(['mobile' => '9444444499']);
        DB::statement('DELETE FROM role_user WHERE user_id = ?', [$pressOnlyUser->id]);
        $pressOnlyUser->assignRole('printing_press');

        Sanctum::actingAs($pressOnlyUser);
        $this->getJson("/api/students/{$studentId}")->assertForbidden();
        $this->putJson("/api/students/{$studentId}", ['first_name' => 'Hacked'])->assertForbidden();
        $this->deleteJson("/api/students/{$studentId}")->assertForbidden();

        // Switch back to parent -> enroll in campaign via API
        $school = School::create(['name' => 'API School', 'school_code' => 'API-01', 'contact_number' => '9444444400', 'address' => 'Pune']);
        $grade = Grade::create(['school_id' => $school->id, 'name' => 'Grade 2']);
        $div = Division::create(['grade_id' => $grade->id, 'name' => 'A']);
        $campaign = Campaign::create([
            'school_id' => $school->id,
            'name' => 'API Campaign',
            'registration_start_date' => now()->subDay()->toDateString(),
            'registration_end_date' => now()->addMonth()->toDateString(),
        ]);
        ParentAccess::create(['school_id' => $school->id, 'mobile' => '9444444401']);

        Sanctum::actingAs($parentUser);
        $this->getJson('/api/campaigns')->assertOk()->assertJsonCount(1);
        $this->getJson("/api/campaigns/{$campaign->id}/options")->assertOk();
        $this->postJson('/api/campaigns/enroll', [
            'campaign_id' => $campaign->id,
            'student_id' => $studentId,
            'grade_id' => $grade->id,
            'division_id' => $div->id,
            'roll_no' => '7',
        ])->assertOk()->assertJsonPath('success', true);

        $this->getJson('/api/enrollments')->assertOk()->assertJsonCount(1);

        // School Admin API verification & lifecycle status transition
        $schoolAdmin = User::factory()->create(['mobile' => '9444444402']);
        $schoolAdmin->assignRole('school_admin');
        SchoolUserRole::create([
            'user_id' => $schoolAdmin->id,
            'school_id' => $school->id,
            'role_id' => Role::where('slug', 'school_admin')->value('id'),
        ]);

        Sanctum::actingAs($schoolAdmin);
        $this->getJson('/api/school-admin/schools')->assertOk()->assertJsonCount(1);
        $this->getJson("/api/school-admin/options?school_id={$school->id}")->assertOk();
        $this->getJson("/api/school-admin/students?school_id={$school->id}")
            ->assertOk()
            ->assertJsonPath('total', 1);

        $this->postJson("/api/school-admin/students/{$studentId}/verify", [
            'school_id' => $school->id,
            'campaign_id' => $campaign->id,
        ])->assertOk()->assertJsonPath('status', 'verified');

        $this->postJson("/api/school-admin/students/{$studentId}/status", [
            'school_id' => $school->id,
            'campaign_id' => $campaign->id,
            'status' => 'sent_for_printing',
        ])->assertOk()->assertJsonPath('success', true);

        // Locked status cannot revert back to drafting
        $this->postJson("/api/school-admin/students/{$studentId}/status", [
            'school_id' => $school->id,
            'campaign_id' => $campaign->id,
            'status' => 'drafting',
        ])->assertStatus(422);
    }
}

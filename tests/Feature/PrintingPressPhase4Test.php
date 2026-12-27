<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignStudent;
use App\Models\Division;
use App\Models\Export;
use App\Models\Grade;
use App\Models\OrganizationPress;
use App\Models\PrintingPress;
use App\Models\PrintingPressUser;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolUserRole;
use App\Models\Setting;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PrintingPressPhase4Test extends TestCase
{
    use RefreshDatabase;

    protected function setUpPressAndLinkedOrganization(int $welcomeCredits = 50): array
    {
        Role::firstOrCreate(['slug' => 'school_admin'], ['name' => 'School Admin']);
        Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);
        Role::firstOrCreate(['slug' => 'parent'], ['name' => 'Parent']);

        Setting::set('organization_signup_bonus_credits', $welcomeCredits, 'partner', false);

        $orgAdmin = User::factory()->create(['mobile' => '9876540001']);
        $orgAdmin->assignRole('school_admin');

        $school = School::create([
            'name' => 'Heritage Public School',
            'address' => 'Jaipur',
            'contact_number' => '9876540001',
        ]);
        $schoolAdminRole = Role::where('slug', 'school_admin')->first();
        SchoolUserRole::create([
            'school_id' => $school->id,
            'user_id' => $orgAdmin->id,
            'role_id' => $schoolAdminRole->id,
        ]);

        $pressOwner = User::factory()->create(['mobile' => '9876540002']);
        $pressOwner->assignRole('printing_press');

        $press = PrintingPress::create([
            'name' => 'PinkCity ID Printers',
            'owner_user_id' => $pressOwner->id,
            'city' => 'Jaipur',
        ]);
        PrintingPressUser::create([
            'printing_press_id' => $press->id,
            'user_id' => $pressOwner->id,
            'role' => PrintingPressUser::ROLE_OWNER,
        ]);

        $link = OrganizationPress::create([
            'school_id' => $school->id,
            'printing_press_id' => $press->id,
            'linked_via' => OrganizationPress::LINKED_CODE,
            'status' => OrganizationPress::STATUS_ACTIVE,
            'created_by' => $orgAdmin->id,
        ]);

        $grade = Grade::create(['school_id' => $school->id, 'name' => 'Grade 1']);
        $division = Division::create(['grade_id' => $grade->id, 'name' => 'A']);
        $campaign = Campaign::create([
            'school_id' => $school->id,
            'name' => '2026-27 IDs',
            'registration_start_date' => now()->subDay()->toDateString(),
            'registration_end_date' => now()->addMonth()->toDateString(),
        ]);

        $student1 = Student::create([
            'first_name' => 'Aarav',
            'last_name' => 'Verma',
            'address' => 'Jaipur',
            'pincode' => '302001',
            'contact_number' => '9876540011',
        ]);
        $student2 = Student::create([
            'first_name' => 'Diya',
            'last_name' => 'Sharma',
            'address' => 'Jaipur',
            'pincode' => '302001',
            'contact_number' => '9876540012',
        ]);

        CampaignStudent::create([
            'campaign_id' => $campaign->id,
            'student_id' => $student1->id,
            'grade_id' => $grade->id,
            'division_id' => $division->id,
            'roll_no' => '1',
            'status' => CampaignStudent::STATUS_VERIFIED,
        ]);
        CampaignStudent::create([
            'campaign_id' => $campaign->id,
            'student_id' => $student2->id,
            'grade_id' => $grade->id,
            'division_id' => $division->id,
            'roll_no' => '2',
            'status' => CampaignStudent::STATUS_VERIFIED,
        ]);

        return compact('orgAdmin', 'school', 'pressOwner', 'press', 'link', 'campaign', 'student1', 'student2');
    }

    public function test_press_export_deducts_from_organization_wallet_and_attributes_press_in_history(): void
    {
        $ctx = $this->setUpPressAndLinkedOrganization(10);

        $this->actingAs($ctx['pressOwner']);
        session(['active_school_id' => $ctx['school']->id]);

        // Run excel_photo_zip synchronously (QUEUE_CONNECTION=sync in phpunit.xml)
        Volt::test('exports.index')
            ->set('exportType', 'excel_photo_zip')
            ->call('triggerExport')
            ->assertHasNoErrors();

        $export = Export::where('school_id', $ctx['school']->id)->latest('id')->firstOrFail();
        $this->assertSame($ctx['press']->id, $export->printing_press_id);
        $this->assertSame('completed', $export->status);
        $this->assertSame(2, $export->total_items);

        // Credits were deducted from the ORGANIZATION wallet (10 -> 8)
        $this->assertSame(8, $ctx['school']->fresh()->credits_balance);

        // CreditTransaction attributes the printing press
        $tx = $ctx['school']->creditTransactions()->where('type', 'export_deduction')->firstOrFail();
        $this->assertSame(-2, $tx->credits);
        $this->assertStringContainsString('Exported by PinkCity ID Printers', $tx->description);

        // Organization Admin sees "Exported by PinkCity ID Printers" in their Export & Print History
        $this->actingAs($ctx['orgAdmin']);
        $historyPage = $this->withSession(['active_school_id' => $ctx['school']->id])->get('/exports');
        $historyPage->assertOk();
        $historyPage->assertSee('Exported by PinkCity ID Printers');
    }

    public function test_press_export_is_blocked_when_organization_has_insufficient_credits(): void
    {
        Queue::fake();
        $ctx = $this->setUpPressAndLinkedOrganization(1); // Only 1 credit, 2 cards needed

        $this->actingAs($ctx['pressOwner']);
        session(['active_school_id' => $ctx['school']->id]);

        Volt::test('exports.index')
            ->set('exportType', 'excel_photo_zip')
            ->call('triggerExport');

        $this->assertSame(0, Export::where('school_id', $ctx['school']->id)->count());
        $this->assertSame(1, $ctx['school']->fresh()->credits_balance);
    }

    public function test_revoked_press_cannot_download_previous_exports(): void
    {
        Storage::fake('local');
        $ctx = $this->setUpPressAndLinkedOrganization(10);

        Storage::disk('local')->put('exports/test.zip', 'zip-bytes');
        $export = Export::create([
            'user_id' => $ctx['pressOwner']->id,
            'school_id' => $ctx['school']->id,
            'printing_press_id' => $ctx['press']->id,
            'type' => 'excel_photo_zip',
            'status' => 'completed',
            'file_path' => 'exports/test.zip',
            'total_items' => 2,
            'processed_items' => 2,
        ]);

        // While active, press can download
        $this->actingAs($ctx['pressOwner'])
            ->get(route('exports.download', $export))
            ->assertOk();

        // Organization revokes the press
        $ctx['link']->update([
            'status' => OrganizationPress::STATUS_REVOKED,
            'revoked_by' => $ctx['orgAdmin']->id,
            'revoked_at' => now(),
        ]);

        // Download is immediately forbidden
        $this->actingAs($ctx['pressOwner'])
            ->get(route('exports.download', $export))
            ->assertForbidden();
    }
}

<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\School;
use App\Models\SchoolUserRole;
use App\Models\User;
use App\Support\OrgLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PrintingPressPhase2Test extends TestCase
{
    use RefreshDatabase;

    public function test_organization_type_label_mappings_match_business_rules(): void
    {
        $schoolLabels = School::labelsForType(School::TYPE_SCHOOL);
        $this->assertSame('Grade', $schoolLabels['grade']);
        $this->assertSame('Division', $schoolLabels['division']);
        $this->assertSame('Student', $schoolLabels['member']);
        $this->assertSame('Roll No', $schoolLabels['id_number']);

        $collegeLabels = School::labelsForType(School::TYPE_COLLEGE);
        $this->assertSame('College', $collegeLabels['org']);
        $this->assertSame('Grade', $collegeLabels['grade']);
        $this->assertSame('Student', $collegeLabels['member']);

        $companyLabels = School::labelsForType(School::TYPE_COMPANY);
        $this->assertSame('Company', $companyLabels['org']);
        $this->assertSame('Department', $companyLabels['grade']);
        $this->assertSame('Designation', $companyLabels['division']);
        $this->assertSame('Employee', $companyLabels['member']);
        $this->assertSame('Employee ID', $companyLabels['id_number']);
    }

    public function test_creating_company_organization_switches_ui_labels_dynamically(): void
    {
        $adminRole = Role::firstOrCreate(['slug' => 'school_admin'], ['name' => 'School Admin']);
        $user = User::factory()->create(['mobile' => '9876599901']);
        $user->assignRole('school_admin');

        $this->actingAs($user);

        Volt::test('schools.index')
            ->set('type', School::TYPE_COMPANY)
            ->set('name', 'InfoLeena Software Pvt Ltd')
            ->set('school_code', 'IL-01')
            ->set('principal_name', 'Sandeep Rathod')
            ->set('contact_number', '9876599901')
            ->set('address', 'Mumbai, Maharashtra')
            ->call('saveSchool')
            ->assertHasNoErrors();

        $company = School::where('name', 'InfoLeena Software Pvt Ltd')->firstOrFail();
        $this->assertSame(School::TYPE_COMPANY, $company->type);

        OrgLabels::flush();

        // Grades & Divisions page renders Department & Designation labels
        $gradesResp = $this->withSession(['active_school_id' => $company->id])->get('/grades-divisions');
        $gradesResp->assertOk();
        $gradesResp->assertSee('Department & Designation');
        $gradesResp->assertSee('Add Department');

        // Students page renders Employees Directory & Add Employee
        $membersResp = $this->withSession(['active_school_id' => $company->id])->get('/students');
        $membersResp->assertOk();
        $membersResp->assertSee('Employees Directory');
        $membersResp->assertSee('Add Employee');
    }
}

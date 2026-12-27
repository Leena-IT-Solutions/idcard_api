<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Role;
use App\Models\SchoolUserRole;

class School extends Model
{
    use HasFactory;

    public const TYPE_SCHOOL = 'school';
    public const TYPE_COLLEGE = 'college';
    public const TYPE_COMPANY = 'company';
    public const TYPE_OTHER = 'other';

    public const TYPES = [
        self::TYPE_SCHOOL => 'School',
        self::TYPE_COLLEGE => 'College / Institute',
        self::TYPE_COMPANY => 'Company / Corporate',
        self::TYPE_OTHER => 'Other Organization',
    ];

    protected $fillable = [
        'name',
        'type',
        'logo_path',
        'address',
        'contact_number',
        'email',
        'website',
        'school_code',
        'principal_name',
        'credits_balance',
        'template_id',
        'created_by_press_id',
    ];

    protected function casts(): array
    {
        return [
            'credits_balance' => 'integer',
        ];
    }

    public function grades()
    {
        return $this->hasMany(Grade::class);
    }

    public function schoolTemplates()
    {
        return $this->hasMany(SchoolTemplate::class);
    }

    public function campaigns()
    {
        return $this->hasMany(Campaign::class);
    }

    public function campaignStudents()
    {
        return $this->hasManyThrough(CampaignStudent::class, Campaign::class);
    }

    public function creditOrders()
    {
        return $this->hasMany(CreditOrder::class);
    }

    public function creditTransactions()
    {
        return $this->hasMany(CreditTransaction::class)->orderBy('id', 'desc');
    }

    public function createdByPress()
    {
        return $this->belongsTo(PrintingPress::class, 'created_by_press_id');
    }

    public function organizationPressLinks()
    {
        return $this->hasMany(OrganizationPress::class, 'school_id');
    }

    public function printingPresses()
    {
        return $this->belongsToMany(PrintingPress::class, 'organization_press', 'school_id', 'printing_press_id')
            ->withPivot(['id', 'linked_via', 'status', 'created_by', 'revoked_by', 'revoked_at'])
            ->withTimestamps();
    }

    public function activePrintingPresses()
    {
        return $this->printingPresses()
            ->wherePivot('status', OrganizationPress::STATUS_ACTIVE)
            ->where('printing_presses.status', PrintingPress::STATUS_ACTIVE);
    }

    /**
     * Dynamic terminology map based on organization type.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        return static::labelsForType($this->type ?? self::TYPE_SCHOOL);
    }

    public function label(string $key): string
    {
        $map = $this->labels();

        return $map[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /**
     * @return array<string, string>
     */
    public static function labelsForType(?string $type): array
    {
        return match ($type) {
            self::TYPE_COMPANY => [
                'org' => 'Company',
                'orgs' => 'Companies',
                'grade' => 'Department',
                'grades' => 'Departments',
                'division' => 'Designation',
                'divisions' => 'Designations',
                'grade_division' => 'Department & Designation',
                'member' => 'Employee',
                'members' => 'Employees',
                'id_number' => 'Employee ID',
                'head_title' => 'Director / HR Head',
                'code_label' => 'Company Code / CIN',
            ],
            self::TYPE_OTHER => [
                'org' => 'Organization',
                'orgs' => 'Organizations',
                'grade' => 'Group',
                'grades' => 'Groups',
                'division' => 'Section',
                'divisions' => 'Sections',
                'grade_division' => 'Group & Section',
                'member' => 'Member',
                'members' => 'Members',
                'id_number' => 'Member ID',
                'head_title' => 'Authorized Head',
                'code_label' => 'Organization Code',
            ],
            default => [
                'org' => $type === self::TYPE_COLLEGE ? 'College' : 'School',
                'orgs' => $type === self::TYPE_COLLEGE ? 'Colleges' : 'Schools',
                'grade' => 'Grade',
                'grades' => 'Grades',
                'division' => 'Division',
                'divisions' => 'Divisions',
                'grade_division' => 'Grade & Division',
                'member' => 'Student',
                'members' => 'Students',
                'id_number' => 'Roll No',
                'head_title' => 'Principal Name',
                'code_label' => 'Registration Code',
            ],
        };
    }

    /**
     * Check if school has sufficient credits
     */
    public function hasCredits(int $needed): bool
    {
        return (int) $this->credits_balance >= $needed;
    }

    /**
     * Add credits to school wallet and log transaction
     */
    public function addCredits(
        int $amount,
        string $type,
        string $description,
        ?Model $reference = null,
        ?User $performer = null
    ): CreditTransaction {
        $amount = abs($amount);
        $this->increment('credits_balance', $amount);
        $this->refresh();

        return CreditTransaction::create([
            'school_id' => $this->id,
            'type' => $type,
            'credits' => $amount,
            'balance_after' => $this->credits_balance,
            'reference_type' => $reference ? get_class($reference) : null,
            'reference_id' => $reference?->id,
            'description' => $description,
            'performed_by' => $performer?->id ?? auth()->id(),
        ]);
    }

    /**
     * Deduct credits from school wallet and log transaction
     */
    public function deductCredits(
        int $amount,
        string $description,
        ?Model $reference = null,
        ?User $performer = null
    ): CreditTransaction {
        $amount = abs($amount);
        $newBalance = max(0, (int) $this->credits_balance - $amount);
        $this->update(['credits_balance' => $newBalance]);
        $this->refresh();

        if ($reference instanceof Export && $reference->printing_press_id) {
            $pressName = $reference->printingPress?->name;
            if ($pressName && ! str_contains($description, $pressName)) {
                $description .= " • Exported by {$pressName}";
            }
        }

        return CreditTransaction::create([
            'school_id' => $this->id,
            'type' => 'export_deduction',
            'credits' => -$amount,
            'balance_after' => $this->credits_balance,
            'reference_type' => $reference ? get_class($reference) : null,
            'reference_id' => $reference?->id,
            'description' => $description,
            'performed_by' => $performer?->id ?? auth()->id(),
        ]);
    }

    protected static function boot()
    {
        parent::boot();

        // Auto-grant configurable welcome credits on new organization registration
        static::created(function ($school) {
            $welcomeCredits = 50;
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('settings')) {
                    $configured = Setting::get('organization_signup_bonus_credits', 50);
                    $welcomeCredits = max(0, (int) $configured);
                }
            } catch (\Throwable $e) {
                $welcomeCredits = 50;
            }

            $school->update(['credits_balance' => $welcomeCredits]);

            if ($welcomeCredits > 0) {
                CreditTransaction::create([
                    'school_id' => $school->id,
                    'type' => 'welcome_bonus',
                    'credits' => $welcomeCredits,
                    'balance_after' => $welcomeCredits,
                    'description' => "Welcome Free Starter Credits ({$welcomeCredits} Cards)",
                    'performed_by' => auth()->id(),
                ]);
            }
        });

        static::deleting(function ($school) {
            $campaignIds = $school->campaigns()->pluck('id');
            $studentIds = CampaignStudent::whereIn('campaign_id', $campaignIds)->pluck('student_id');
            $students = Student::whereIn('id', $studentIds)->get();
            foreach ($students as $student) {
                if ($student->photo_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($student->photo_path)) {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($student->photo_path);
                }
            }

            // Delete school logo from storage
            if ($school->logo_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($school->logo_path)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($school->logo_path);
            }
        });
    }

    public function getOwnerAttribute()
    {
        $schoolAdminRole = Role::where('slug', 'school_admin')->first();
        if (!$schoolAdminRole) return null;
        
        $roleMapping = SchoolUserRole::where('school_id', $this->id)
            ->where('role_id', $schoolAdminRole->id)
            ->orderBy('id', 'asc')
            ->first();
            
        return $roleMapping ? $roleMapping->user : null;
    }
}

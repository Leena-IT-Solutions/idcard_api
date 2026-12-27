<?php

use App\Models\OrganizationPress;
use App\Models\PrintingPress;
use App\Models\PrintingPressUser;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolUserRole;
use App\Models\User;
use App\Services\WhatsAppOtpService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public int $step = 1; // 1: Account Type, 2: Mobile & OTP, 3: Login Details, 4: Org / Press Setup

    public string $accountType = ''; // '' (unselected) | parent | organization | printing_press
    public bool $createSchoolAccount = false;

    // Step 2: Mobile & WhatsApp OTP
    public string $mobile = '';
    public string $otp = '';
    public bool $otpSent = false;
    public string $otpMessage = '';
    public bool $isOtpVerified = false;
    public string $verifiedMobile = '';

    // Step 3: Account Credentials
    public string $name = '';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';

    // Step 4A: Printing Press fields
    public string $pressName = '';
    public string $pressCity = '';
    public string $pressGstin = '';

    // Step 4B: Organization fields
    public string $orgType = 'school';
    public string $orgName = '';
    public string $orgCode = '';
    public string $orgAddress = '';
    public string $partnerPressCode = '';

    // Invite context (?press=CODE)
    public string $invitedPressCode = '';
    public string $invitedPressName = '';

    public function mount(): void
    {
        $pressCode = strtoupper(trim((string) (request()->query('press') ?: request()->cookie('icard_press_invite', ''))));
        if ($pressCode !== '') {
            $press = PrintingPress::where('invite_code', $pressCode)
                ->where('status', PrintingPress::STATUS_ACTIVE)
                ->first();

            if ($press) {
                $this->invitedPressCode = $press->invite_code;
                $this->invitedPressName = $press->name;
                $this->partnerPressCode = $press->invite_code;
                $this->accountType = 'organization';
                Cookie::queue('icard_press_invite', $press->invite_code, 60 * 24 * 30);
            }
        }
    }

    public function getIsWhatsAppOtpRequiredProperty(): bool
    {
        return (new WhatsAppOtpService())->isConfigured();
    }

    public function getTotalStepsProperty(): int
    {
        return $this->effectiveAccountType() === 'parent' ? 3 : 4;
    }

    protected function effectiveAccountType(): string
    {
        if ($this->createSchoolAccount && in_array($this->accountType, ['', 'parent'], true)) {
            return 'organization';
        }

        return $this->accountType !== '' ? $this->accountType : 'parent';
    }

    public function chooseAccountType(string $type): void
    {
        if (! in_array($type, ['parent', 'organization', 'printing_press'], true)) {
            return;
        }

        $this->accountType = $type;
        $this->resetErrorBag('accountType');
    }

    public function nextFromStep1(): void
    {
        $this->validate([
            'accountType' => ['required', 'in:parent,organization,printing_press'],
        ], [
            'accountType.required' => 'Please select an account type before continuing.',
        ]);

        $this->step = 2;
    }

    public function goBack(): void
    {
        $this->resetErrorBag();
        if ($this->step > 1) {
            $this->step--;
        }
    }

    public function changeMobileNumber(): void
    {
        $this->otpSent = false;
        $this->isOtpVerified = false;
        $this->verifiedMobile = '';
        $this->otp = '';
        $this->otpMessage = '';
        $this->resetErrorBag(['mobile', 'otp']);
    }

    public function sendWhatsAppOtp(): void
    {
        $this->validate([
            'mobile' => ['required', 'string', 'regex:/^[6-9]\d{9}$/', 'unique:' . User::class],
        ], [
            'mobile.regex' => 'Enter a valid 10-digit Indian mobile number starting with 6-9.',
            'mobile.unique' => 'This mobile number is already registered. Please sign in instead.',
        ]);

        if (! $this->isWhatsAppOtpRequired) {
            $this->isOtpVerified = true;
            $this->verifiedMobile = $this->mobile;
            $this->step = 3;
            return;
        }

        $otpService = new WhatsAppOtpService();
        $result = $otpService->sendOtp($this->mobile);

        if ($result['success']) {
            $this->otpSent = true;
            $this->otp = '';
            $this->otpMessage = '6-digit verification code sent to WhatsApp +91 ' . $this->mobile . '.';
            $this->resetErrorBag('otp');
            $this->dispatch('otp-dispatched');
        } else {
            $this->addError('mobile', $result['message'] ?? 'Failed to dispatch WhatsApp OTP.');
        }
    }

    public function verifyMobileOtpStep(): void
    {
        $this->validate([
            'mobile' => ['required', 'string', 'regex:/^[6-9]\d{9}$/', 'unique:' . User::class],
        ], [
            'mobile.regex' => 'Enter a valid 10-digit Indian mobile number starting with 6-9.',
            'mobile.unique' => 'This mobile number is already registered. Please sign in instead.',
        ]);

        if ($this->isOtpVerified && $this->verifiedMobile === $this->mobile) {
            $this->step = 3;
            return;
        }

        if (! $this->isWhatsAppOtpRequired) {
            $this->isOtpVerified = true;
            $this->verifiedMobile = $this->mobile;
            $this->step = 3;
            return;
        }

        if (! $this->otpSent) {
            $this->sendWhatsAppOtp();
            return;
        }

        $this->validate([
            'otp' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'otp.required' => 'Enter the 6-digit code sent to your WhatsApp.',
            'otp.regex' => 'The verification code must be 6 digits.',
        ]);

        $otpService = new WhatsAppOtpService();
        if (! $otpService->verifyOtp($this->mobile, $this->otp, true)) {
            $this->addError('otp', 'Invalid or expired code. Please check WhatsApp or request a new code.');
            return;
        }

        $this->isOtpVerified = true;
        $this->verifiedMobile = $this->mobile;
        $this->resetErrorBag();
        $this->step = 3;
    }

    public function submitCredentialsStep(): void
    {
        if ($this->isWhatsAppOtpRequired && (! $this->isOtpVerified || $this->verifiedMobile !== $this->mobile)) {
            $this->step = 2;
            $this->addError('mobile', 'Please verify your mobile number via WhatsApp OTP first.');
            return;
        }

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class],
            'password' => ['required', 'string', Rules\Password::defaults()],
        ]);

        if ($this->effectiveAccountType() === 'parent') {
            $this->register();
            return;
        }

        $this->step = 4;
    }

    public function completeStep4Registration(): void
    {
        $effectiveType = $this->effectiveAccountType();

        if ($effectiveType === 'organization') {
            $this->validate([
                'orgType' => ['required', Rule::in(array_keys(School::TYPES))],
                'orgName' => ['required', 'string', 'max:255'],
                'orgAddress' => ['required', 'string', 'max:1000'],
                'orgCode' => ['nullable', 'string', 'max:50'],
                'partnerPressCode' => ['nullable', 'string', 'max:25'],
            ], [
                'orgName.required' => 'Please enter your organization name.',
                'orgAddress.required' => 'Please enter your city or address.',
            ]);
        }

        $this->register();
    }

    /**
     * Finalize account creation (and Step 4 workspace setup when applicable).
     */
    public function register(): void
    {
        $effectiveType = $this->effectiveAccountType();
        if ($this->accountType === '') {
            $this->accountType = $effectiveType;
        }

        $rules = [
            'accountType' => ['required', 'in:parent,organization,printing_press'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class],
            'mobile' => ['required', 'string', 'regex:/^[6-9]\d{9}$/', 'unique:' . User::class],
            'password' => ['required', 'string', Rules\Password::defaults()],
        ];

        if ($this->password_confirmation !== '') {
            $rules['password'][] = 'confirmed';
        }

        if ($effectiveType === 'printing_press') {
            $rules['pressName'] = ['required', 'string', 'max:255'];
            $rules['pressCity'] = ['required', 'string', 'max:100'];
            $rules['pressGstin'] = ['nullable', 'string', 'max:20'];
        }

        if ($effectiveType === 'organization' && trim($this->orgName) !== '') {
            $rules['orgType'] = ['required', Rule::in(array_keys(School::TYPES))];
            $rules['orgName'] = ['required', 'string', 'max:255'];
            $rules['orgAddress'] = ['required', 'string', 'max:1000'];
            $rules['orgCode'] = ['nullable', 'string', 'max:50'];
            $rules['partnerPressCode'] = ['nullable', 'string', 'max:25'];
        }

        $otpService = new WhatsAppOtpService();
        $alreadyPreVerified = ($this->isOtpVerified && $this->verifiedMobile === $this->mobile)
            || $otpService->isMobileVerified($this->mobile);

        if ($this->isWhatsAppOtpRequired && ! $alreadyPreVerified) {
            $rules['otp'] = ['required', 'string', 'size:6'];
        }

        $this->validate($rules, [
            'mobile.regex' => 'Enter a valid 10-digit Indian mobile number starting with 6-9.',
            'mobile.unique' => 'This mobile number is already registered. Please sign in instead.',
            'pressName.required' => 'Please enter your printing press business name.',
            'pressCity.required' => 'Please enter your city.',
            'otp.required' => 'Please verify your mobile number with the 6-digit WhatsApp OTP.',
            'otp.size' => 'The WhatsApp OTP must be 6 digits.',
        ]);

        if ($this->isWhatsAppOtpRequired && ! $alreadyPreVerified) {
            if (! $otpService->verifyOtp($this->mobile, $this->otp, true)) {
                $this->step = 2;
                $this->addError('otp', 'Invalid or expired WhatsApp OTP code. Please try again.');
                return;
            }
        }

        // Validate optional Printing Press Partner Code before opening DB transaction
        $linkedPress = null;
        $linkedVia = OrganizationPress::LINKED_CODE;
        $candidateCode = strtoupper(trim($this->partnerPressCode ?: $this->invitedPressCode));

        if ($effectiveType === 'organization' && trim($this->orgName) !== '' && $candidateCode !== '') {
            $linkedPress = PrintingPress::where('invite_code', $candidateCode)
                ->where('status', PrintingPress::STATUS_ACTIVE)
                ->first();

            if (! $linkedPress) {
                $this->step = 4;
                $this->addError('partnerPressCode', 'Invalid or inactive Printing Press partner code.');
                return;
            }

            if ($this->invitedPressCode !== '' && strtoupper($this->invitedPressCode) === $candidateCode) {
                $linkedVia = OrganizationPress::LINKED_INVITE_LINK;
            }
        }

        $createdSchool = null;

        $user = DB::transaction(function () use ($effectiveType, $linkedPress, $linkedVia, &$createdSchool) {
            Role::firstOrCreate(['slug' => 'parent'], ['name' => 'Parent']);
            $schoolAdminRole = Role::firstOrCreate(['slug' => 'school_admin'], ['name' => 'School Admin']);
            Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);

            $user = User::create([
                'name' => trim($this->name),
                'email' => strtolower(trim($this->email)),
                'mobile' => trim($this->mobile),
                'password' => Hash::make($this->password),
            ]);

            if ($effectiveType === 'printing_press') {
                $user->assignRole('printing_press');

                $press = PrintingPress::create([
                    'name' => trim($this->pressName),
                    'owner_user_id' => $user->id,
                    'mobile' => trim($this->mobile),
                    'email' => strtolower(trim($this->email)),
                    'city' => trim($this->pressCity),
                    'gstin' => trim($this->pressGstin) !== '' ? strtoupper(trim($this->pressGstin)) : null,
                    'status' => PrintingPress::STATUS_ACTIVE,
                ]);

                PrintingPressUser::create([
                    'printing_press_id' => $press->id,
                    'user_id' => $user->id,
                    'role' => PrintingPressUser::ROLE_OWNER,
                ]);
            } elseif ($effectiveType === 'organization') {
                $user->assignRole('school_admin');

                if (trim($this->orgName) !== '') {
                    $createdSchool = School::create([
                        'name' => trim($this->orgName),
                        'type' => $this->orgType ?: School::TYPE_SCHOOL,
                        'address' => trim($this->orgAddress),
                        'contact_number' => trim($this->mobile),
                        'email' => strtolower(trim($this->email)),
                        'school_code' => trim($this->orgCode) !== '' ? trim($this->orgCode) : null,
                        'principal_name' => trim($this->name),
                    ]);

                    SchoolUserRole::create([
                        'school_id' => $createdSchool->id,
                        'user_id' => $user->id,
                        'role_id' => $schoolAdminRole->id,
                    ]);

                    if ($linkedPress) {
                        OrganizationPress::create([
                            'school_id' => $createdSchool->id,
                            'printing_press_id' => $linkedPress->id,
                            'linked_via' => $linkedVia,
                            'status' => OrganizationPress::STATUS_ACTIVE,
                            'created_by' => $user->id,
                        ]);
                    }
                }
            } else {
                $user->assignRole('parent');
            }

            return $user;
        });

        if ($this->isWhatsAppOtpRequired) {
            $otpService->clearVerification($this->mobile);
        }

        event(new Registered($user));

        Auth::login($user, true);

        if ($createdSchool) {
            session(['active_school_id' => $createdSchool->id]);
            session()->forget('pending_press_invite_code');
            Cookie::queue(Cookie::forget('icard_press_invite'));
        } elseif ($effectiveType === 'organization' && $this->invitedPressCode !== '') {
            session(['pending_press_invite_code' => $this->invitedPressCode]);
        }

        $this->redirect(route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div class="space-y-6">
    @php
        $totalSteps = $this->totalSteps;
        $currentStep = min($step, $totalSteps);
        $roleBadgeLabel = match($accountType) {
            'printing_press' => 'Printing Press',
            'organization' => 'Organization',
            default => 'Parent / Member',
        };
        $continueRoleLabel = match($accountType) {
            'printing_press' => 'Continue as Printing Press →',
            'organization' => 'Continue as Organization →',
            'parent' => 'Continue as Parent / Member →',
            default => 'Select an Account Type',
        };
        $orgFormLabels = \App\Models\School::labelsForType($orgType);
    @endphp

    <!-- Top Header & Step Progress Indicator -->
    <div class="space-y-4">
        <div class="flex items-center justify-between gap-2">
            @if($currentStep > 1)
                <button type="button" wire:click="goBack"
                        class="inline-flex items-center gap-1.5 text-xs font-bold text-slate-400 hover:text-white transition cursor-pointer py-1">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 19l-7-7 7-7"/>
                    </svg>
                    <span>Back</span>
                </button>
            @else
                <span class="text-[11px] font-bold uppercase tracking-widest text-amber-400">Get Started</span>
            @endif

            <div class="flex items-center gap-2">
                @if($currentStep > 1)
                    <span class="px-2.5 py-0.5 rounded-full bg-slate-800/90 border border-slate-700 text-[10px] font-bold text-slate-300">
                        {{ $roleBadgeLabel }}
                    </span>
                @endif
                <span class="text-[11px] font-mono font-bold text-slate-400">
                    Step {{ $currentStep }}/{{ $totalSteps }}
                </span>
            </div>
        </div>

        <!-- Segmented Progress Bar -->
        <div class="grid gap-1.5" style="grid-template-columns: repeat({{ $totalSteps }}, minmax(0, 1fr));" aria-hidden="true">
            @for($i = 1; $i <= $totalSteps; $i++)
                <div class="h-1.5 rounded-full transition-all duration-300 {{ $i < $currentStep ? 'bg-emerald-500' : ($i === $currentStep ? 'bg-amber-400' : 'bg-slate-800') }}"></div>
            @endfor
        </div>

        <div>
            <h3 class="text-2xl font-black text-white tracking-tight">
                @if($currentStep === 1)
                    Choose Account Type
                @elseif($currentStep === 2)
                    {{ ($this->isWhatsAppOtpRequired && $otpSent) ? 'Verify WhatsApp Code' : 'Verify Mobile Number' }}
                @elseif($currentStep === 3)
                    Your Login Details
                @else
                    {{ $accountType === 'printing_press' ? 'Setup Printing Press' : 'Setup Your Organization' }}
                @endif
            </h3>
            <p class="text-xs text-slate-400 mt-1 leading-relaxed">
                @if($currentStep === 1)
                    Select how you will use iCard Maker so we can tailor your workspace.
                @elseif($currentStep === 2)
                    @if($this->isWhatsAppOtpRequired)
                        {{ $otpSent ? 'Enter the 6-digit code sent to your WhatsApp.' : 'We will send a quick 6-digit verification code to your WhatsApp.' }}
                    @else
                        Enter your 10-digit mobile number to link your account.
                    @endif
                @elseif($currentStep === 3)
                    Create your personal login credentials. You can sign in using email or mobile.
                @else
                    {{ $accountType === 'printing_press' ? 'Tell client organizations about your printing press.' : 'Create your organization workspace and unlock starter credits immediately.' }}
                @endif
            </p>
        </div>
    </div>

    <!-- Invited by Printing Press Banner -->
    @if($invitedPressName && $accountType === 'organization')
        <div class="p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/30 flex items-start gap-3">
            <div class="p-2 rounded-xl bg-amber-500/20 text-amber-300 shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/>
                </svg>
            </div>
            <div class="text-xs">
                <p class="font-bold text-amber-300">Printing Partner: {{ $invitedPressName }}</p>
                <p class="text-slate-300 mt-0.5 leading-relaxed">
                    Your organization will connect with <strong>{{ $invitedPressName }}</strong> automatically. You keep full ownership of your data.
                </p>
            </div>
        </div>
    @endif

    <!-- ======================================================================= -->
    <!-- STEP 1: CHOOSE ACCOUNT TYPE                                             -->
    <!-- ======================================================================= -->
    @if($currentStep === 1)
        <div class="space-y-4">
            <div class="space-y-3" role="radiogroup" aria-label="Account Type">
                <!-- Option 1: Parent / Member -->
                <button type="button" role="radio" aria-checked="{{ $accountType === 'parent' ? 'true' : 'false' }}" wire:click="chooseAccountType('parent')"
                        class="w-full text-left p-4 rounded-2xl border transition duration-200 flex items-center gap-4 cursor-pointer group {{ $accountType === 'parent' ? 'border-amber-500 bg-amber-500/10 shadow-lg shadow-amber-500/5' : 'border-slate-800 bg-slate-950/60 hover:border-slate-700 hover:bg-slate-900/70' }}">
                    <div class="w-11 h-11 rounded-xl flex items-center justify-center shrink-0 transition {{ $accountType === 'parent' ? 'bg-amber-400 text-slate-950' : 'bg-slate-900 text-slate-300 border border-slate-800 group-hover:border-slate-700' }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                        </svg>
                    </div>
                    <div class="flex-1 min-w-0">
                        <span class="text-sm font-extrabold text-white block">Parent / Member</span>
                        <span class="text-xs text-slate-400 mt-0.5 block">Submit photo and ID card details for your school or company</span>
                    </div>
                    <div class="w-5 h-5 rounded-full border-2 flex items-center justify-center shrink-0 transition {{ $accountType === 'parent' ? 'border-amber-400 bg-amber-400 text-slate-950' : 'border-slate-700 group-hover:border-slate-500' }}">
                        @if($accountType === 'parent')
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/>
                            </svg>
                        @endif
                    </div>
                </button>

                <!-- Option 2: Organization -->
                <button type="button" role="radio" aria-checked="{{ $accountType === 'organization' ? 'true' : 'false' }}" wire:click="chooseAccountType('organization')"
                        class="w-full text-left p-4 rounded-2xl border transition duration-200 flex items-center gap-4 cursor-pointer group {{ $accountType === 'organization' ? 'border-amber-500 bg-amber-500/10 shadow-lg shadow-amber-500/5' : 'border-slate-800 bg-slate-950/60 hover:border-slate-700 hover:bg-slate-900/70' }}">
                    <div class="w-11 h-11 rounded-xl flex items-center justify-center shrink-0 transition {{ $accountType === 'organization' ? 'bg-amber-400 text-slate-950' : 'bg-slate-900 text-slate-300 border border-slate-800 group-hover:border-slate-700' }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/>
                        </svg>
                    </div>
                    <div class="flex-1 min-w-0">
                        <span class="text-sm font-extrabold text-white block">Organization</span>
                        <span class="text-xs text-slate-400 mt-0.5 block">School, College, or Company collecting & managing ID cards</span>
                    </div>
                    <div class="w-5 h-5 rounded-full border-2 flex items-center justify-center shrink-0 transition {{ $accountType === 'organization' ? 'border-amber-400 bg-amber-400 text-slate-950' : 'border-slate-700 group-hover:border-slate-500' }}">
                        @if($accountType === 'organization')
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/>
                            </svg>
                        @endif
                    </div>
                </button>

                <!-- Option 3: Printing Press -->
                <button type="button" role="radio" aria-checked="{{ $accountType === 'printing_press' ? 'true' : 'false' }}" wire:click="chooseAccountType('printing_press')"
                        class="w-full text-left p-4 rounded-2xl border transition duration-200 flex items-center gap-4 cursor-pointer group {{ $accountType === 'printing_press' ? 'border-amber-500 bg-amber-500/10 shadow-lg shadow-amber-500/5' : 'border-slate-800 bg-slate-950/60 hover:border-slate-700 hover:bg-slate-900/70' }}">
                    <div class="w-11 h-11 rounded-xl flex items-center justify-center shrink-0 transition {{ $accountType === 'printing_press' ? 'bg-amber-400 text-slate-950' : 'bg-slate-900 text-slate-300 border border-slate-800 group-hover:border-slate-700' }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/>
                        </svg>
                    </div>
                    <div class="flex-1 min-w-0">
                        <span class="text-sm font-extrabold text-white block">Printing Press Partner</span>
                        <span class="text-xs text-slate-400 mt-0.5 block">Onboard client organizations, design templates & export print sheets</span>
                    </div>
                    <div class="w-5 h-5 rounded-full border-2 flex items-center justify-center shrink-0 transition {{ $accountType === 'printing_press' ? 'border-amber-400 bg-amber-400 text-slate-950' : 'border-slate-700 group-hover:border-slate-500' }}">
                        @if($accountType === 'printing_press')
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/>
                            </svg>
                        @endif
                    </div>
                </button>
            </div>

            <x-input-error :messages="$errors->get('accountType')" class="mt-1" />

            <div class="pt-1">
                <button type="button"
                        wire:click="nextFromStep1"
                        @disabled($accountType === '')
                        class="w-full min-h-12 flex justify-center items-center px-6 py-3.5 text-sm font-bold rounded-xl transition duration-200 {{ $accountType !== '' ? 'text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 shadow-lg shadow-amber-500/10 cursor-pointer' : 'bg-slate-800/70 text-slate-500 border border-slate-800 cursor-not-allowed' }}">
                    {{ $continueRoleLabel }}
                </button>
            </div>
        </div>
    @endif

    <!-- ======================================================================= -->
    <!-- STEP 2: MOBILE NUMBER & WHATSAPP OTP VERIFICATION                       -->
    <!-- ======================================================================= -->
    @if($currentStep === 2)
        <div x-data="{
                cooldown: 0,
                timer: null,
                startCooldown(sec = 30) {
                    this.cooldown = sec;
                    if (this.timer) clearInterval(this.timer);
                    this.timer = setInterval(() => {
                        if (this.cooldown > 0) this.cooldown--;
                        else clearInterval(this.timer);
                    }, 1000);
                }
             }"
             x-on:otp-dispatched.window="startCooldown(30); $nextTick(() => document.getElementById('otp')?.focus())">

            @if(! ($this->isWhatsAppOtpRequired && $otpSent))
                <!-- Sub-step 2A: Enter Mobile Number -->
                <form wire:submit="sendWhatsAppOtp" class="space-y-5">
                    <div>
                        <label for="mobile" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-2">
                            10-Digit Mobile Number
                        </label>
                        <div class="flex items-stretch gap-2">
                            <span class="inline-flex items-center px-3.5 rounded-xl border border-slate-800 bg-slate-900/90 text-slate-300 font-mono text-sm font-bold select-none">
                                +91
                            </span>
                            <input wire:model="mobile" id="mobile" type="tel" inputmode="numeric" name="mobile" required autofocus autocomplete="tel-national"
                                   maxlength="10"
                                   oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);"
                                   class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-base font-mono tracking-wider transition"
                                   placeholder="9876543210" />
                        </div>
                        <x-input-error :messages="$errors->get('mobile')" class="mt-2" />
                    </div>

                    <button type="submit" wire:loading.attr="disabled" wire:target="sendWhatsAppOtp"
                            class="w-full min-h-12 flex justify-center items-center gap-2 px-6 py-3.5 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition shadow-lg shadow-amber-500/10 cursor-pointer">
                        <span wire:loading.remove wire:target="sendWhatsAppOtp">
                            {{ $this->isWhatsAppOtpRequired ? 'Send WhatsApp OTP →' : 'Continue →' }}
                        </span>
                        <span wire:loading wire:target="sendWhatsAppOtp">Sending code...</span>
                    </button>
                </form>
            @else
                <!-- Sub-step 2B: Enter 6-Digit WhatsApp OTP -->
                <form wire:submit="verifyMobileOtpStep" class="space-y-5">
                    <div class="p-3.5 rounded-2xl bg-emerald-950/40 border border-emerald-800/70 flex items-center justify-between gap-3 text-xs">
                        <div class="flex items-center gap-2.5 text-emerald-200">
                            <span class="text-base">💬</span>
                            <div>
                                <span class="block text-[11px] text-emerald-400 font-bold uppercase tracking-wider">WhatsApp Code Sent</span>
                                <span class="font-mono font-bold text-white">+91 {{ $mobile }}</span>
                            </div>
                        </div>
                        <button type="button" wire:click="changeMobileNumber"
                                class="text-xs font-bold text-amber-400 hover:text-amber-300 underline cursor-pointer shrink-0">
                            Change
                        </button>
                    </div>

                    <div>
                        <label for="otp" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                            6-Digit Verification Code
                        </label>
                        <p id="otp-format-hint" class="text-[11px] text-slate-400 mb-2.5">
                            Type or paste the 6-digit code from WhatsApp.
                        </p>
                        <input wire:model="otp"
                               id="otp"
                               name="otp"
                               type="text"
                               inputmode="numeric"
                               autocomplete="one-time-code"
                               pattern="\d{6}"
                               maxlength="6"
                               aria-describedby="otp-format-hint"
                               required
                               autofocus
                               oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 6);"
                               class="block w-full min-h-14 rounded-2xl border border-emerald-600/70 bg-slate-950/90 text-white text-center text-2xl font-mono font-black tracking-[0.55em] pl-[0.55em] placeholder-slate-700 focus:border-amber-400 focus:ring-amber-400 transition"
                               placeholder="••••••" />
                        <x-input-error :messages="$errors->get('otp')" class="mt-2" />
                    </div>

                    <button type="submit" wire:loading.attr="disabled" wire:target="verifyMobileOtpStep"
                            class="w-full min-h-12 flex justify-center items-center gap-2 px-6 py-3.5 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition shadow-lg shadow-amber-500/10 cursor-pointer">
                        <span wire:loading.remove wire:target="verifyMobileOtpStep">Verify & Continue →</span>
                        <span wire:loading wire:target="verifyMobileOtpStep">Verifying...</span>
                    </button>

                    <div class="text-center text-xs text-slate-400">
                        <template x-if="cooldown > 0">
                            <span>Resend code available in <strong class="font-mono text-slate-200" x-text="cooldown + 's'"></strong></span>
                        </template>
                        <template x-if="cooldown === 0">
                            <button type="button" wire:click="sendWhatsAppOtp" wire:loading.attr="disabled" wire:target="sendWhatsAppOtp"
                                    class="font-bold text-amber-400 hover:text-amber-300 underline cursor-pointer">
                                Didn't receive it? Resend WhatsApp OTP
                            </button>
                        </template>
                    </div>
                </form>
            @endif
        </div>
    @endif

    <!-- ======================================================================= -->
    <!-- STEP 3: LOGIN CREDENTIALS (NAME, EMAIL, CLEAN SINGLE PASSWORD)          -->
    <!-- ======================================================================= -->
    @if($currentStep === 3)
        <form wire:submit="submitCredentialsStep" class="space-y-4" x-data="{ showPassword: false }">
            <!-- Verified Mobile Summary Pill -->
            <div class="px-3.5 py-2.5 rounded-xl bg-emerald-500/10 border border-emerald-500/30 flex items-center justify-between text-xs">
                <span class="flex items-center gap-2 text-emerald-300 font-bold">
                    <svg class="w-4 h-4 text-emerald-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
                    </svg>
                    <span class="font-mono">+91 {{ $mobile }}</span>
                    @if($this->isWhatsAppOtpRequired)
                        <span class="text-[10px] uppercase tracking-wider px-1.5 py-0.5 rounded bg-emerald-500/20 text-emerald-200 font-black">Verified</span>
                    @endif
                </span>
                <button type="button" wire:click="$set('step', 2)" class="text-[11px] font-bold text-slate-400 hover:text-white underline cursor-pointer">
                    Edit
                </button>
            </div>

            <!-- Full Name -->
            <div>
                <label for="name" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                    {{ $accountType === 'printing_press' ? 'Owner Full Name' : 'Your Full Name' }}
                </label>
                <input wire:model="name" id="name" type="text" name="name" required autofocus autocomplete="name"
                       class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-sm transition"
                       placeholder="e.g. Rajesh Sharma" />
                <x-input-error :messages="$errors->get('name')" class="mt-1.5" />
            </div>

            <!-- Email Address -->
            <div>
                <label for="email" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                    Email Address
                </label>
                <input wire:model="email" id="email" type="email" name="email" required autocomplete="username" spellcheck="false"
                       class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-sm transition"
                       placeholder="e.g. rajesh@example.com" />
                <x-input-error :messages="$errors->get('email')" class="mt-1.5" />
            </div>

            <!-- Clean Single Password with Show / Hide Toggle -->
            <div>
                <label for="password" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                    Create Password
                </label>
                <div class="relative">
                    <input wire:model="password"
                           id="password"
                           type="password"
                           :type="showPassword ? 'text' : 'password'"
                           name="password"
                           required
                           autocomplete="new-password"
                           class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 pl-4 pr-16 py-3 text-sm transition"
                           placeholder="Minimum 8 characters" />
                    <button type="button"
                            @click="showPassword = !showPassword"
                            :aria-label="showPassword ? 'Hide password' : 'Show password'"
                            :aria-pressed="showPassword.toString()"
                            class="absolute inset-y-0 right-2 my-auto h-8 px-2.5 rounded-lg text-xs font-bold text-slate-400 hover:text-white hover:bg-slate-800/80 transition cursor-pointer flex items-center">
                        <span x-text="showPassword ? 'Hide' : 'Show'">Show</span>
                    </button>
                </div>
                <x-input-error :messages="$errors->get('password')" class="mt-1.5" />
            </div>

            <div class="pt-2">
                <button type="submit" wire:loading.attr="disabled" wire:target="submitCredentialsStep,register"
                        class="w-full min-h-12 flex justify-center items-center px-6 py-3.5 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition shadow-lg shadow-amber-500/10 cursor-pointer">
                    <span wire:loading.remove wire:target="submitCredentialsStep,register">
                        {{ $accountType === 'parent' ? 'Create Account →' : 'Continue →' }}
                    </span>
                    <span wire:loading wire:target="submitCredentialsStep,register">Please wait...</span>
                </button>
            </div>
        </form>
    @endif

    <!-- ======================================================================= -->
    <!-- STEP 4: WORKSPACE DETAILS (PRINTING PRESS OR ORGANIZATION)              -->
    <!-- ======================================================================= -->
    @if($currentStep === 4)
        <form wire:submit="completeStep4Registration" class="space-y-4">
            @if($accountType === 'printing_press')
                <div>
                    <label for="pressName" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                        Business / Printing Press Name
                    </label>
                    <input wire:model="pressName" id="pressName" type="text" name="pressName" required autofocus autocomplete="organization"
                           class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-sm transition"
                           placeholder="e.g. Shree Sai Card Printers" />
                    <x-input-error :messages="$errors->get('pressName')" class="mt-1.5" />
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label for="pressCity" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                            City
                        </label>
                        <input wire:model="pressCity" id="pressCity" type="text" name="pressCity" required autocomplete="address-level2"
                               class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-sm transition"
                               placeholder="e.g. Mumbai" />
                        <x-input-error :messages="$errors->get('pressCity')" class="mt-1.5" />
                    </div>

                    <div>
                        <label for="pressGstin" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                            GSTIN (Optional)
                        </label>
                        <input wire:model="pressGstin" id="pressGstin" type="text" name="pressGstin" maxlength="15" spellcheck="false"
                               class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-sm font-mono uppercase transition"
                               placeholder="27AAAAA0000A1Z5" />
                        <x-input-error :messages="$errors->get('pressGstin')" class="mt-1.5" />
                    </div>
                </div>

                <div class="pt-2">
                    <button type="submit" wire:loading.attr="disabled" wire:target="completeStep4Registration,register"
                            class="w-full min-h-12 flex justify-center items-center px-6 py-3.5 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition shadow-lg shadow-amber-500/10 cursor-pointer">
                        <span wire:loading.remove wire:target="completeStep4Registration,register">Create Printing Press Account →</span>
                        <span wire:loading wire:target="completeStep4Registration,register">Setting up press...</span>
                    </button>
                </div>
            @else
                <!-- Organization Step 4 Setup -->
                <div>
                    <label class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-2">
                        Organization Type
                    </label>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach(\App\Models\School::TYPES as $typeKey => $typeLabel)
                            <label class="cursor-pointer rounded-xl border px-3 py-2.5 text-xs font-bold text-center transition {{ $orgType === $typeKey ? 'border-amber-500 bg-amber-500/15 text-white' : 'border-slate-800 bg-slate-950/70 text-slate-400 hover:border-slate-700' }}">
                                <input type="radio" wire:model.live="orgType" value="{{ $typeKey }}" class="sr-only" />
                                <span>{{ $typeLabel }}</span>
                            </label>
                        @endforeach
                    </div>
                    <x-input-error :messages="$errors->get('orgType')" class="mt-1.5" />
                </div>

                <div>
                    <label for="orgName" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                        {{ $orgFormLabels['org'] }} Name
                    </label>
                    <input wire:model="orgName" id="orgName" type="text" name="orgName" required autofocus autocomplete="organization"
                           class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-sm transition"
                           placeholder="{{ $orgType === 'company' ? 'e.g. InfoLeena Technologies Pvt. Ltd.' : 'e.g. St. Xavier High School' }}" />
                    <x-input-error :messages="$errors->get('orgName')" class="mt-1.5" />
                </div>

                <div>
                    <label for="orgAddress" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                        City / Full Address
                    </label>
                    <input wire:model="orgAddress" id="orgAddress" type="text" name="orgAddress" required autocomplete="street-address"
                           class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-sm transition"
                           placeholder="e.g. Andheri West, Mumbai" />
                    <x-input-error :messages="$errors->get('orgAddress')" class="mt-1.5" />
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label for="orgCode" class="block text-xs font-bold text-slate-400 uppercase tracking-widest mb-1.5">
                            {{ $orgFormLabels['code_label'] }} (Optional)
                        </label>
                        <input wire:model="orgCode" id="orgCode" type="text" name="orgCode"
                               class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-3.5 py-2.5 text-sm transition"
                               placeholder="{{ $orgType === 'company' ? 'CORP-01' : 'SCH-101' }}" />
                        <x-input-error :messages="$errors->get('orgCode')" class="mt-1.5" />
                    </div>

                    <div>
                        <label for="partnerPressCode" class="block text-xs font-bold text-slate-400 uppercase tracking-widest mb-1.5">
                            Press Code (Optional)
                        </label>
                        <input wire:model="partnerPressCode" id="partnerPressCode" type="text" name="partnerPressCode" spellcheck="false"
                               class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-amber-300 placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-3.5 py-2.5 text-sm font-mono uppercase transition"
                               placeholder="PRS-XXXXXX" />
                        <x-input-error :messages="$errors->get('partnerPressCode')" class="mt-1.5" />
                    </div>
                </div>

                <div class="pt-2">
                    <button type="submit" wire:loading.attr="disabled" wire:target="completeStep4Registration,register"
                            class="w-full min-h-12 flex justify-center items-center px-6 py-3.5 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition shadow-lg shadow-amber-500/10 cursor-pointer">
                        <span wire:loading.remove wire:target="completeStep4Registration,register">Create Organization Workspace →</span>
                        <span wire:loading wire:target="completeStep4Registration,register">Creating workspace...</span>
                    </button>
                </div>
            @endif
        </form>
    @endif

    <!-- Sign-in Footer -->
    <div class="text-center pt-4 border-t border-slate-900 text-xs text-slate-500">
        Already registered?
        <a href="{{ route('login') }}" class="text-amber-400 hover:text-amber-300 font-bold transition" wire:navigate>Sign in here</a>
    </div>
</div>

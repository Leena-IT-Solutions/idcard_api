<?php

use App\Models\PrintingPress;
use App\Models\PrintingPressUser;
use App\Models\Role;
use App\Models\User;
use App\Services\WhatsAppOtpService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $accountType = 'parent'; // parent | organization | printing_press
    public bool $createSchoolAccount = false;

    public string $name = '';
    public string $email = '';
    public string $mobile = '';
    public string $password = '';
    public string $password_confirmation = '';

    // Printing Press fields
    public string $pressName = '';
    public string $pressCity = '';
    public string $pressGstin = '';

    // Invite context (?press=CODE)
    public string $invitedPressCode = '';
    public string $invitedPressName = '';

    // WhatsApp OTP state
    public string $otp = '';
    public bool $otpSent = false;
    public string $otpMessage = '';
    public bool $isOtpVerified = false;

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
                $this->accountType = 'organization';
                Cookie::queue('icard_press_invite', $press->invite_code, 60 * 24 * 30);
            }
        }
    }

    public function getIsWhatsAppOtpRequiredProperty(): bool
    {
        return (new WhatsAppOtpService())->isConfigured();
    }

    public function sendWhatsAppOtp(): void
    {
        $this->validate([
            'mobile' => ['required', 'string', 'regex:/^[6-9]\d{9}$/'],
        ], [
            'mobile.regex' => 'The mobile number must be a 10-digit number starting with 6-9.',
        ]);

        $otpService = new WhatsAppOtpService();
        $result = $otpService->sendOtp($this->mobile);

        if ($result['success']) {
            $this->otpSent = true;
            $this->otpMessage = 'WhatsApp OTP sent to +91 ' . $this->mobile . '. Enter the 6-digit code below.';
        } else {
            $this->addError('mobile', $result['message'] ?? 'Failed to dispatch WhatsApp OTP.');
        }
    }

    /**
     * Handle an incoming registration request.
     */
    public function register(): void
    {
        $effectiveType = $this->accountType;
        if ($this->createSchoolAccount && $effectiveType === 'parent') {
            $effectiveType = 'organization';
        }

        $rules = [
            'accountType' => ['required', 'in:parent,organization,printing_press'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class],
            'mobile' => ['required', 'string', 'regex:/^[6-9]\d{9}$/', 'unique:' . User::class],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
        ];

        if ($effectiveType === 'printing_press') {
            $rules['pressName'] = ['required', 'string', 'max:255'];
            $rules['pressCity'] = ['required', 'string', 'max:100'];
            $rules['pressGstin'] = ['nullable', 'string', 'max:20'];
        }

        if ($this->isWhatsAppOtpRequired) {
            $rules['otp'] = ['required', 'string', 'size:6'];
        }

        $this->validate($rules, [
            'mobile.regex' => 'The mobile number must be a 10-digit number starting with 6-9.',
            'pressName.required' => 'Please enter your printing press business name.',
            'pressCity.required' => 'Please enter your city.',
            'otp.required' => 'Please enter the 6-digit WhatsApp OTP code.',
            'otp.size' => 'The WhatsApp OTP must be 6 digits.',
        ]);

        // Verify OTP if enabled
        if ($this->isWhatsAppOtpRequired) {
            $otpService = new WhatsAppOtpService();
            if (! $otpService->verifyOtp($this->mobile, $this->otp)) {
                $this->addError('otp', 'Invalid or expired WhatsApp OTP code. Please try again.');
                return;
            }
        }

        $user = DB::transaction(function () use ($effectiveType) {
            Role::firstOrCreate(['slug' => 'parent'], ['name' => 'Parent']);
            Role::firstOrCreate(['slug' => 'school_admin'], ['name' => 'School Admin']);
            Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);

            $user = User::create([
                'name' => $this->name,
                'email' => $this->email,
                'mobile' => $this->mobile,
                'password' => Hash::make($this->password),
            ]);

            if ($effectiveType === 'printing_press') {
                $user->assignRole('printing_press');

                $press = PrintingPress::create([
                    'name' => trim($this->pressName),
                    'owner_user_id' => $user->id,
                    'mobile' => $this->mobile,
                    'email' => $this->email,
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
            } else {
                $user->assignRole('parent');
            }

            return $user;
        });

        event(new Registered($user));

        Auth::login($user, true);

        if ($effectiveType === 'organization' && $this->invitedPressCode !== '') {
            session(['pending_press_invite_code' => $this->invitedPressCode]);
        }

        $this->redirect(route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div>
    <div class="mb-5">
        <h3 class="text-2xl font-black text-white">Create Account</h3>
        <p class="text-xs text-slate-400 mt-1">Get started with your iCard Maker portal</p>
    </div>

    @if($invitedPressName)
        <div class="mb-5 p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/30 flex items-start gap-3">
            <div class="p-2 rounded-xl bg-amber-500/20 text-amber-300 shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/>
                </svg>
            </div>
            <div class="text-xs">
                <p class="font-bold text-amber-300">Invited by {{ $invitedPressName }}</p>
                <p class="text-slate-300 mt-0.5 leading-relaxed">
                    Create your Organization account below — <strong>{{ $invitedPressName }}</strong> will be linked as your printing partner automatically (you remain the data owner and can revoke access anytime).
                </p>
            </div>
        </div>
    @endif

    <form wire:submit="register" class="space-y-4">
        <!-- Account Type Selector -->
        <fieldset>
            <legend class="block text-xs font-bold text-slate-400 uppercase tracking-widest mb-2">Account Type</legend>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <label class="cursor-pointer rounded-xl border p-3 transition text-left flex flex-col justify-between {{ $accountType === 'parent' ? 'border-amber-500 bg-amber-500/10 text-white shadow-sm' : 'border-slate-800 bg-slate-950/60 text-slate-400 hover:border-slate-700' }}">
                    <input type="radio" wire:model.live="accountType" name="accountType" value="parent" class="sr-only" />
                    <span class="text-xs font-extrabold block">Parent / Member</span>
                    <span class="text-[10px] text-slate-400 mt-0.5 block">Submit ID card details</span>
                </label>

                <label class="cursor-pointer rounded-xl border p-3 transition text-left flex flex-col justify-between {{ $accountType === 'organization' ? 'border-amber-500 bg-amber-500/10 text-white shadow-sm' : 'border-slate-800 bg-slate-950/60 text-slate-400 hover:border-slate-700' }}">
                    <input type="radio" wire:model.live="accountType" name="accountType" value="organization" class="sr-only" />
                    <span class="text-xs font-extrabold block">Organization</span>
                    <span class="text-[10px] text-slate-400 mt-0.5 block">School, College, Company</span>
                </label>

                <label class="cursor-pointer rounded-xl border p-3 transition text-left flex flex-col justify-between {{ $accountType === 'printing_press' ? 'border-amber-500 bg-amber-500/10 text-white shadow-sm' : 'border-slate-800 bg-slate-950/60 text-slate-400 hover:border-slate-700' }}">
                    <input type="radio" wire:model.live="accountType" name="accountType" value="printing_press" class="sr-only" />
                    <div class="flex items-center justify-between gap-1">
                        <span class="text-xs font-extrabold">Printing Press</span>
                        <span class="px-1.5 py-0.5 rounded bg-emerald-500/20 text-emerald-300 text-[9px] font-black uppercase">Free</span>
                    </div>
                    <span class="text-[10px] text-slate-400 mt-0.5 block">Manage & print org cards</span>
                </label>
            </div>
            <x-input-error :messages="$errors->get('accountType')" class="mt-2" />
        </fieldset>

        @if($accountType === 'printing_press')
            <div class="p-3.5 rounded-2xl border border-indigo-500/30 bg-indigo-950/30 space-y-3">
                <p class="text-[11px] font-bold text-indigo-300 uppercase tracking-wider">Printing Press Business Details</p>

                <div>
                    <label for="pressName" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1">Business / Press Name</label>
                    <input wire:model="pressName" id="pressName" type="text" name="pressName" required autocomplete="organization"
                        class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-3.5 py-2.5 text-sm transition"
                        placeholder="e.g. Shree Sai Card Printers" />
                    <x-input-error :messages="$errors->get('pressName')" class="mt-1.5" />
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="pressCity" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1">City</label>
                        <input wire:model="pressCity" id="pressCity" type="text" name="pressCity" required autocomplete="address-level2"
                            class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-3.5 py-2.5 text-sm transition"
                            placeholder="e.g. Mumbai" />
                        <x-input-error :messages="$errors->get('pressCity')" class="mt-1.5" />
                    </div>

                    <div>
                        <label for="pressGstin" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1">GSTIN (Optional)</label>
                        <input wire:model="pressGstin" id="pressGstin" type="text" name="pressGstin" maxlength="15" spellcheck="false"
                            class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-3.5 py-2.5 text-sm font-mono uppercase transition"
                            placeholder="27AAAAA0000A1Z5" />
                        <x-input-error :messages="$errors->get('pressGstin')" class="mt-1.5" />
                    </div>
                </div>
            </div>
        @endif

        <!-- Name -->
        <div>
            <label for="name" class="block text-xs font-bold text-slate-400 uppercase tracking-widest mb-1.5">
                {{ $accountType === 'printing_press' ? 'Owner Full Name' : 'Full Name' }}
            </label>
            <input wire:model="name" id="name" type="text" name="name" required autofocus autocomplete="name"
                class="block w-full rounded-xl border border-slate-800 bg-slate-950/70 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 shadow-inner px-4 py-2.5 text-sm transition duration-250"
                placeholder="e.g. Rajesh Sharma" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <!-- Email Address -->
        <div>
            <label for="email" class="block text-xs font-bold text-slate-400 uppercase tracking-widest mb-1.5">Email Address</label>
            <input wire:model="email" id="email" type="email" name="email" required autocomplete="username" spellcheck="false"
                class="block w-full rounded-xl border border-slate-800 bg-slate-950/70 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 shadow-inner px-4 py-2.5 text-sm transition duration-250"
                placeholder="e.g. rajesh@example.com" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Mobile Number -->
        <div>
            <label for="mobile" class="block text-xs font-bold text-slate-400 uppercase tracking-widest mb-1.5">Mobile Number</label>
            <div class="flex gap-2">
                <input wire:model="mobile" id="mobile" type="tel" inputmode="numeric" name="mobile" required autocomplete="tel-national"
                    maxlength="10"
                    oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);"
                    class="block w-full rounded-xl border border-slate-800 bg-slate-950/70 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 shadow-inner px-4 py-2.5 text-sm transition duration-250 font-mono"
                    placeholder="e.g. 9876543210" />

                @if($this->isWhatsAppOtpRequired)
                    <button type="button" wire:click="sendWhatsAppOtp" wire:loading.attr="disabled" wire:target="sendWhatsAppOtp"
                        class="px-4 py-2.5 bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs rounded-xl transition shrink-0 flex items-center gap-1 shadow cursor-pointer">
                        <span wire:loading.remove wire:target="sendWhatsAppOtp">
                            {{ $otpSent ? __('Resend OTP') : __('Get WhatsApp OTP') }}
                        </span>
                        <span wire:loading wire:target="sendWhatsAppOtp">{{ __('Sending...') }}</span>
                    </button>
                @endif
            </div>
            <x-input-error :messages="$errors->get('mobile')" class="mt-2" />
        </div>

        <!-- WhatsApp OTP Input (Appears only when OTP is enforced) -->
        @if($this->isWhatsAppOtpRequired)
            @if($otpMessage)
                <div class="p-3 bg-emerald-950/40 border border-emerald-800 rounded-xl text-xs text-emerald-300 flex items-center gap-2">
                    <span>💬</span>
                    <span>{{ $otpMessage }}</span>
                </div>
            @endif

            <div>
                <label for="otp" class="block text-xs font-bold text-emerald-400 uppercase tracking-widest mb-1.5">
                    WhatsApp 6-Digit Verification Code
                </label>
                <input wire:model="otp" id="otp" type="text" inputmode="numeric" autocomplete="one-time-code" name="otp" required maxlength="6"
                    oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 6);"
                    class="block w-full rounded-xl border border-emerald-700 bg-slate-950/70 text-white placeholder-slate-500 focus:border-emerald-500 focus:ring-emerald-500 shadow-inner px-4 py-2.5 text-sm transition duration-250 font-mono tracking-widest"
                    placeholder="123456" />
                <x-input-error :messages="$errors->get('otp')" class="mt-2" />
            </div>
        @endif

        <!-- Password -->
        <div>
            <label for="password" class="block text-xs font-bold text-slate-400 uppercase tracking-widest mb-1.5">Password</label>
            <input wire:model="password" id="password" type="password" name="password" required autocomplete="new-password"
                class="block w-full rounded-xl border border-slate-800 bg-slate-950/70 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 shadow-inner px-4 py-2.5 text-sm transition duration-250"
                placeholder="••••••••" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Confirm Password -->
        <div>
            <label for="password_confirmation" class="block text-xs font-bold text-slate-400 uppercase tracking-widest mb-1.5">Confirm Password</label>
            <input wire:model="password_confirmation" id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password"
                class="block w-full rounded-xl border border-slate-800 bg-slate-950/70 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 shadow-inner px-4 py-2.5 text-sm transition duration-250"
                placeholder="••••••••" />
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <!-- Submit -->
        <div class="pt-2">
            <button type="submit"
                class="w-full flex justify-center items-center px-6 py-3 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition duration-200 shadow-lg shadow-amber-500/10 focus:outline-none focus:ring-2 focus:ring-amber-500 cursor-pointer">
                {{ $accountType === 'printing_press' ? 'Create Free Press Account' : ($accountType === 'organization' ? 'Create Organization Account' : 'Create Account') }}
            </button>
        </div>

        <!-- Login Link -->
        <div class="text-center pt-3 border-t border-slate-900 text-xs text-slate-500">
            Already registered?
            <a href="{{ route('login') }}" class="text-amber-400 hover:text-amber-300 font-bold transition" wire:navigate>Sign in here</a>
        </div>
    </form>
</div>

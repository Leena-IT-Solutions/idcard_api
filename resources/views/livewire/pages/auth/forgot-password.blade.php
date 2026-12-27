<?php

use App\Services\WhatsAppOtpService;
use App\Support\PhoneNumber;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public int $step = 1;
    public string $mobile = '';
    public string $otp = '';
    public string $password = '';

    #[Locked]
    public string $verifiedMobile = '';

    #[Locked]
    public string $resetToken = '';

    /**
     * Step 1: Validate registered 10-digit mobile number and dispatch 6-digit WhatsApp OTP.
     */
    public function sendWhatsAppResetOtp(): void
    {
        $normalized = PhoneNumber::normalize($this->mobile);
        $this->mobile = $normalized ?? preg_replace('/\D/', '', $this->mobile);

        $this->validate([
            'mobile' => ['required', 'string', 'regex:/^[6-9]\d{9}$/'],
        ], [
            'mobile.required' => 'Please enter your registered 10-digit mobile number.',
            'mobile.regex' => 'Enter a valid 10-digit Indian mobile number starting with 6-9.',
        ]);

        $otpService = new WhatsAppOtpService();
        $user = $otpService->findUserByMobile($this->mobile);

        if (! $user) {
            $this->addError('mobile', 'No account found with this mobile number.');
            return;
        }

        $result = $otpService->sendPasswordResetOtp($this->mobile);

        if (! $result['success']) {
            $this->addError('mobile', $result['message']);
            return;
        }

        $this->otp = '';
        $this->resetErrorBag();
        $this->step = 2;
        $this->dispatch('reset-otp-dispatched', cooldown: (int) ($result['cooldown_seconds'] ?? 30));
    }

    /**
     * Resend 6-digit WhatsApp OTP while on Step 2.
     */
    public function resendWhatsAppResetOtp(): void
    {
        $otpService = new WhatsAppOtpService();
        $result = $otpService->sendPasswordResetOtp($this->mobile);

        if (! $result['success']) {
            $this->addError('otp', $result['message']);
            return;
        }

        $this->otp = '';
        $this->resetErrorBag();
        $this->dispatch('reset-otp-dispatched', cooldown: (int) ($result['cooldown_seconds'] ?? 30));
    }

    /**
     * Return to Step 1 to enter a different mobile number.
     */
    public function changeMobileNumber(): void
    {
        $this->otp = '';
        $this->verifiedMobile = '';
        $this->resetToken = '';
        $this->resetErrorBag();
        $this->step = 1;
    }

    /**
     * Step 2: Verify the 6-digit WhatsApp OTP and unlock Step 3.
     */
    public function verifyResetOtpStep(): void
    {
        $this->otp = preg_replace('/\D/', '', $this->otp);

        $this->validate([
            'otp' => ['required', 'string', 'size:6'],
        ], [
            'otp.required' => 'Please enter the 6-digit code sent to your WhatsApp.',
            'otp.size' => 'The WhatsApp verification code must be 6 digits.',
        ]);

        $otpService = new WhatsAppOtpService();
        $token = $otpService->verifyPasswordResetOtp($this->mobile, $this->otp);

        if (! $token) {
            $this->addError('otp', 'Invalid or expired WhatsApp OTP code. Please try again.');
            return;
        }

        $this->verifiedMobile = $this->mobile;
        $this->resetToken = $token;
        $this->password = '';
        $this->resetErrorBag();
        $this->step = 3;
    }

    /**
     * Step 3: Validate the single-use reset token and save the new password.
     */
    public function completePasswordReset(): void
    {
        if ($this->verifiedMobile === '' || $this->resetToken === '') {
            $this->changeMobileNumber();
            $this->addError('mobile', 'Please verify your mobile number via WhatsApp OTP first.');
            return;
        }

        $this->validate([
            'password' => ['required', 'string', Rules\Password::defaults()],
        ]);

        $otpService = new WhatsAppOtpService();
        $user = $otpService->findUserByMobile($this->verifiedMobile);

        if (! $user || ! $otpService->validatePasswordResetToken($this->verifiedMobile, $this->resetToken)) {
            $this->changeMobileNumber();
            $this->addError('mobile', 'Your verification session expired. Please request a new WhatsApp code.');
            return;
        }

        $user->forceFill([
            'password' => Hash::make($this->password),
            'remember_token' => Str::random(60),
        ])->save();

        $user->tokens()->delete();
        $otpService->clearPasswordResetState($this->verifiedMobile);

        event(new PasswordReset($user));

        Session::flash('status', 'Your password has been reset successfully. Please sign in with your new password.');

        $this->redirectRoute('login', navigate: true);
    }
}; ?>

<div class="space-y-6">
    @php
        $currentStep = max(1, min(3, $step));
    @endphp

    <!-- Top Header & 3-Step Progress Bar -->
    <div class="space-y-4">
        <div class="flex items-center justify-between gap-2">
            @if($currentStep === 2)
                <button type="button" wire:click="changeMobileNumber"
                        class="inline-flex items-center gap-1.5 text-xs font-bold text-slate-400 hover:text-white transition cursor-pointer py-1">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 19l-7-7 7-7"/>
                    </svg>
                    <span>Change Number</span>
                </button>
            @else
                <a href="{{ route('login') }}" wire:navigate
                   class="inline-flex items-center gap-1.5 text-xs font-bold text-slate-400 hover:text-white transition py-1">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 19l-7-7 7-7"/>
                    </svg>
                    <span>Back to Sign In</span>
                </a>
            @endif

            <span class="text-[11px] font-mono font-bold text-slate-400">
                Step {{ $currentStep }}/3
            </span>
        </div>

        <!-- Segmented Progress Bar -->
        <div class="grid grid-cols-3 gap-1.5" aria-hidden="true">
            @for($i = 1; $i <= 3; $i++)
                <div class="h-1.5 rounded-full transition-all duration-300 {{ $i < $currentStep ? 'bg-emerald-500' : ($i === $currentStep ? 'bg-amber-400' : 'bg-slate-800') }}"></div>
            @endfor
        </div>

        <div>
            <h3 class="text-2xl font-black text-white tracking-tight">
                @if($currentStep === 1)
                    Forgot Password?
                @elseif($currentStep === 2)
                    Verify WhatsApp OTP
                @else
                    Set New Password
                @endif
            </h3>
            <p class="text-xs text-slate-400 mt-1 leading-relaxed">
                @if($currentStep === 1)
                    Enter your registered 10-digit mobile number to receive a 6-digit verification code on WhatsApp.
                @elseif($currentStep === 2)
                    Enter the 6-digit verification code sent to your WhatsApp to unlock password reset.
                @else
                    Choose a new password for your account. You can sign in right away after saving.
                @endif
            </p>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- STEP 1: ENTER REGISTERED MOBILE NUMBER                                  -->
    <!-- ======================================================================= -->
    @if($currentStep === 1)
        <form wire:submit="sendWhatsAppResetOtp" class="space-y-5">
            <div>
                <label for="mobile" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-2">
                    Registered Mobile Number
                </label>
                <div class="flex items-stretch gap-2">
                    <span class="inline-flex items-center px-3.5 rounded-xl border border-slate-800 bg-slate-900/90 text-slate-300 font-mono text-sm font-bold select-none">
                        +91
                    </span>
                    <input wire:model="mobile"
                           id="mobile"
                           name="mobile"
                           type="tel"
                           inputmode="numeric"
                           autocomplete="tel-national"
                           enterkeyhint="next"
                           maxlength="10"
                           required
                           autofocus
                           oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);"
                           class="block w-full rounded-xl border border-slate-800 bg-slate-950/80 text-white placeholder-slate-500 focus:border-amber-500 focus:ring-amber-500 px-4 py-3 text-base font-mono tracking-wider transition"
                           placeholder="9876543210" />
                </div>
                <x-input-error :messages="$errors->get('mobile')" class="mt-2" />
            </div>

            <button type="submit" wire:loading.attr="disabled" wire:target="sendWhatsAppResetOtp"
                    class="w-full min-h-12 flex justify-center items-center gap-2 px-6 py-3.5 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition shadow-lg shadow-amber-500/10 cursor-pointer">
                <span wire:loading.remove wire:target="sendWhatsAppResetOtp">Send WhatsApp OTP →</span>
                <span wire:loading wire:target="sendWhatsAppResetOtp">Sending WhatsApp code...</span>
            </button>
        </form>
    @endif

    <!-- ======================================================================= -->
    <!-- STEP 2: VERIFY 6-DIGIT WHATSAPP OTP                                     -->
    <!-- ======================================================================= -->
    @if($currentStep === 2)
        <div x-data="{
                cooldown: 30,
                timer: null,
                otpAbort: null,
                init() {
                    this.startCooldown(30);
                    this.startWebOtp();
                },
                destroy() {
                    if (this.timer) clearInterval(this.timer);
                    this.stopWebOtp();
                },
                startCooldown(sec = 30) {
                    this.cooldown = sec;
                    if (this.timer) clearInterval(this.timer);
                    this.timer = setInterval(() => {
                        if (this.cooldown > 0) this.cooldown--;
                        else clearInterval(this.timer);
                    }, 1000);
                },
                stopWebOtp() {
                    if (this.otpAbort) {
                        this.otpAbort.abort();
                        this.otpAbort = null;
                    }
                },
                async startWebOtp() {
                    if (!('OTPCredential' in window)) return;
                    this.stopWebOtp();
                    const ac = new AbortController();
                    this.otpAbort = ac;
                    try {
                        const cred = await navigator.credentials.get({
                            otp: { transport: ['sms'] },
                            signal: ac.signal,
                        });
                        if (cred && cred.code) {
                            $wire.set('otp', cred.code);
                            this.$refs.otpForm?.requestSubmit();
                        }
                    } catch (err) {
                        if (err && err.name === 'AbortError') return;
                    }
                }
             }"
             x-on:reset-otp-dispatched.window="startCooldown($event.detail?.cooldown ?? 30); startWebOtp(); $nextTick(() => document.getElementById('otp')?.focus())">

            <form x-ref="otpForm" wire:submit="verifyResetOtpStep" @submit="stopWebOtp()" class="space-y-5">
                <div class="p-3.5 rounded-2xl bg-emerald-950/40 border border-emerald-800/70 flex items-center justify-between gap-3 text-xs">
                    <div class="flex items-center gap-2.5 text-emerald-200">
                        <span class="text-base" aria-hidden="true">💬</span>
                        <div>
                            <span class="block text-[11px] text-emerald-400 font-bold uppercase tracking-wider">WhatsApp Code Sent</span>
                            <span class="font-mono font-bold text-white">+91 {{ $mobile }}</span>
                        </div>
                    </div>
                    <button type="button" wire:click="changeMobileNumber" @click="stopWebOtp()"
                            class="text-xs font-bold text-amber-400 hover:text-amber-300 underline cursor-pointer shrink-0">
                        Change
                    </button>
                </div>

                <div>
                    <label for="otp" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                        6-Digit Verification Code
                    </label>
                    <p id="otp-format-hint" class="text-[11px] text-slate-400 mb-2.5">
                        Type or paste the 6-digit code sent to your WhatsApp.
                    </p>
                    <input wire:model="otp"
                           id="otp"
                           name="otp"
                           type="text"
                           inputmode="numeric"
                           autocomplete="one-time-code"
                           enterkeyhint="next"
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

                <button type="submit" wire:loading.attr="disabled" wire:target="verifyResetOtpStep"
                        class="w-full min-h-12 flex justify-center items-center gap-2 px-6 py-3.5 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition shadow-lg shadow-amber-500/10 cursor-pointer">
                    <span wire:loading.remove wire:target="verifyResetOtpStep">Verify & Continue →</span>
                    <span wire:loading wire:target="verifyResetOtpStep">Verifying...</span>
                </button>

                <div class="text-center text-xs text-slate-400">
                    <template x-if="cooldown > 0">
                        <span>Resend code available in <strong class="font-mono text-slate-200" x-text="cooldown + 's'"></strong></span>
                    </template>
                    <template x-if="cooldown === 0">
                        <button type="button" wire:click="resendWhatsAppResetOtp" wire:loading.attr="disabled" wire:target="resendWhatsAppResetOtp"
                                class="font-bold text-amber-400 hover:text-amber-300 underline cursor-pointer">
                            Didn't receive it? Resend WhatsApp OTP
                        </button>
                    </template>
                </div>
            </form>
        </div>
    @endif

    <!-- ======================================================================= -->
    <!-- STEP 3: CREATE NEW PASSWORD                                             -->
    <!-- ======================================================================= -->
    @if($currentStep === 3)
        <form wire:submit="completePasswordReset" class="space-y-5" x-data="{ showPassword: false }">
            <div class="px-3.5 py-2.5 rounded-xl bg-emerald-500/10 border border-emerald-500/30 flex items-center justify-between text-xs">
                <span class="flex items-center gap-2 text-emerald-300 font-bold">
                    <svg class="w-4 h-4 text-emerald-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
                    </svg>
                    <span class="font-mono">+91 {{ $verifiedMobile }}</span>
                    <span class="text-[10px] uppercase tracking-wider px-1.5 py-0.5 rounded bg-emerald-500/20 text-emerald-200 font-black">Verified</span>
                </span>
            </div>

            <div>
                <label for="password" class="block text-xs font-bold text-slate-300 uppercase tracking-widest mb-1.5">
                    New Password
                </label>
                <div class="relative">
                    <input wire:model="password"
                           id="password"
                           type="password"
                           :type="showPassword ? 'text' : 'password'"
                           name="password"
                           required
                           autofocus
                           autocomplete="new-password"
                           enterkeyhint="done"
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

            <button type="submit" wire:loading.attr="disabled" wire:target="completePasswordReset"
                    class="w-full min-h-12 flex justify-center items-center px-6 py-3.5 text-sm font-bold text-slate-950 bg-gradient-to-r from-amber-400 to-amber-500 hover:from-amber-300 hover:to-amber-400 rounded-xl transition shadow-lg shadow-amber-500/10 cursor-pointer">
                <span wire:loading.remove wire:target="completePasswordReset">Update Password & Sign In →</span>
                <span wire:loading wire:target="completePasswordReset">Updating password...</span>
            </button>
        </form>
    @endif
</div>

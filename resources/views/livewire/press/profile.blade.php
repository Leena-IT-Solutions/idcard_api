<?php

use App\Models\PrintingPress;
use App\Models\PrintingPressUser;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads;

    public ?int $pressId = null;
    public string $name = '';
    public string $mobile = '';
    public string $email = '';
    public string $gstin = '';
    public string $address = '';
    public string $city = '';
    public string $state = '';
    public ?string $currentLogoPath = null;
    public $logo = null;

    public bool $isOwner = false;

    // Staff management
    public bool $showAddStaffModal = false;
    public string $staffMode = 'existing'; // existing | create
    public string $staffLookup = '';
    public string $newStaffName = '';
    public string $newStaffEmail = '';
    public string $newStaffMobile = '';
    public string $newStaffPassword = '';

    public string $toastMessage = '';
    public string $toastType = 'success';

    public function mount(): void
    {
        $user = auth()->user();
        if (! $user->hasRole('printing_press') && ! $user->printingPresses()->exists() && ! $user->hasRole('saas_admin')) {
            abort(403);
        }

        $press = $user->primaryPrintingPress();
        if ($press) {
            $this->fillFromPress($press);
        } else {
            $this->isOwner = true;
            $this->mobile = (string) ($user->mobile ?? '');
            $this->email = (string) ($user->email ?? '');
        }
    }

    protected function fillFromPress(PrintingPress $press): void
    {
        $user = auth()->user();
        $this->pressId = $press->id;
        $this->name = (string) $press->name;
        $this->mobile = (string) ($press->mobile ?? '');
        $this->email = (string) ($press->email ?? '');
        $this->gstin = (string) ($press->gstin ?? '');
        $this->address = (string) ($press->address ?? '');
        $this->city = (string) ($press->city ?? '');
        $this->state = (string) ($press->state ?? '');
        $this->currentLogoPath = $press->logo_path;

        $membership = PrintingPressUser::where('printing_press_id', $press->id)
            ->where('user_id', $user->id)
            ->first();

        $this->isOwner = $press->owner_user_id === $user->id
            || ($membership && $membership->role === PrintingPressUser::ROLE_OWNER)
            || $user->hasRole('saas_admin');
    }

    public function saveProfile(): void
    {
        if ($this->pressId && ! $this->isOwner) {
            abort(403);
        }

        $this->validate([
            'name' => 'required|string|max:255',
            'mobile' => 'required|string|max:30',
            'email' => 'nullable|email|max:255',
            'gstin' => 'nullable|string|max:20',
            'city' => 'required|string|max:100',
            'state' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:1000',
            'logo' => 'nullable|image|max:2048',
        ]);

        $logoPath = $this->currentLogoPath;
        if ($this->logo) {
            if ($this->currentLogoPath && Storage::disk('public')->exists($this->currentLogoPath)) {
                Storage::disk('public')->delete($this->currentLogoPath);
            }
            $logoPath = $this->logo->store('press-logos', 'public');
        }

        $user = auth()->user();

        if ($this->pressId) {
            $press = PrintingPress::findOrFail($this->pressId);
            $press->update([
                'name' => trim($this->name),
                'mobile' => trim($this->mobile),
                'email' => trim($this->email) ?: null,
                'gstin' => trim($this->gstin) !== '' ? strtoupper(trim($this->gstin)) : null,
                'city' => trim($this->city),
                'state' => trim($this->state) ?: null,
                'address' => trim($this->address) ?: null,
                'logo_path' => $logoPath,
            ]);
        } else {
            Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);
            $user->assignRole('printing_press');

            $press = PrintingPress::create([
                'name' => trim($this->name),
                'owner_user_id' => $user->id,
                'mobile' => trim($this->mobile),
                'email' => trim($this->email) ?: null,
                'gstin' => trim($this->gstin) !== '' ? strtoupper(trim($this->gstin)) : null,
                'city' => trim($this->city),
                'state' => trim($this->state) ?: null,
                'address' => trim($this->address) ?: null,
                'logo_path' => $logoPath,
                'status' => PrintingPress::STATUS_ACTIVE,
            ]);

            PrintingPressUser::firstOrCreate(
                ['printing_press_id' => $press->id, 'user_id' => $user->id],
                ['role' => PrintingPressUser::ROLE_OWNER]
            );
        }

        $this->logo = null;
        $this->fillFromPress($press->fresh());
        $this->toast('Printing press profile saved successfully!');
    }

    public function openStaffModal(): void
    {
        if (! $this->isOwner || ! $this->pressId) {
            return;
        }
        $this->resetValidation();
        $this->reset(['staffLookup', 'newStaffName', 'newStaffEmail', 'newStaffMobile', 'newStaffPassword']);
        $this->staffMode = 'existing';
        $this->showAddStaffModal = true;
    }

    public function addStaffMember(): void
    {
        if (! $this->isOwner || ! $this->pressId) {
            abort(403);
        }

        Role::firstOrCreate(['slug' => 'printing_press'], ['name' => 'Printing Press']);

        if ($this->staffMode === 'existing') {
            $this->validate([
                'staffLookup' => 'required|string|max:255',
            ]);

            $lookup = trim($this->staffLookup);
            $targetUser = User::where('email', $lookup)
                ->orWhere('mobile', $lookup)
                ->first();

            if (! $targetUser) {
                $this->addError('staffLookup', 'No user found with that email or mobile number. Switch to "Create New Staff Login" to create their account.');
                return;
            }
        } else {
            $this->validate([
                'newStaffName' => 'required|string|max:255',
                'newStaffEmail' => 'required|email|max:255|unique:users,email',
                'newStaffMobile' => ['required', 'regex:/^[6-9]\d{9}$/', 'unique:users,mobile'],
                'newStaffPassword' => 'required|string|min:8',
            ], [
                'newStaffMobile.regex' => 'Enter a valid 10-digit mobile number starting with 6-9.',
            ]);

            $targetUser = User::create([
                'name' => trim($this->newStaffName),
                'email' => strtolower(trim($this->newStaffEmail)),
                'mobile' => trim($this->newStaffMobile),
                'password' => Hash::make($this->newStaffPassword),
            ]);
            $targetUser->assignRole('parent');
        }

        $alreadyMember = PrintingPressUser::where('printing_press_id', $this->pressId)
            ->where('user_id', $targetUser->id)
            ->exists();

        if ($alreadyMember) {
            $this->addError($this->staffMode === 'existing' ? 'staffLookup' : 'newStaffEmail', 'This user is already a member of your printing press.');
            return;
        }

        $targetUser->assignRole('printing_press');

        PrintingPressUser::create([
            'printing_press_id' => $this->pressId,
            'user_id' => $targetUser->id,
            'role' => PrintingPressUser::ROLE_STAFF,
        ]);

        $this->showAddStaffModal = false;
        $this->toast("{$targetUser->name} added to your printing press team!");
    }

    public function removeStaffMember(int $pressUserId): void
    {
        if (! $this->isOwner || ! $this->pressId) {
            abort(403);
        }

        $member = PrintingPressUser::where('printing_press_id', $this->pressId)
            ->where('id', $pressUserId)
            ->firstOrFail();

        if ($member->role === PrintingPressUser::ROLE_OWNER) {
            $this->toast('The printing press owner cannot be removed.', 'error');
            return;
        }

        $removedUser = $member->user;
        $member->delete();

        // Remove printing_press role if they do not belong to any other printing press
        if ($removedUser && ! $removedUser->printingPresses()->exists()) {
            $pressRole = Role::where('slug', 'printing_press')->first();
            if ($pressRole) {
                $removedUser->roles()->detach($pressRole->id);
            }
        }

        $this->toast('Staff member removed from your printing press.');
    }

    private function toast(string $msg, string $type = 'success'): void
    {
        $this->toastMessage = $msg;
        $this->toastType = $type;
    }
}; ?>

<div class="space-y-8 pb-12">
    @php
        $press = $pressId ? \App\Models\PrintingPress::with(['pressUsers.user', 'activeOrganizations'])->find($pressId) : null;
    @endphp

    @if($toastMessage)
        <div role="status" class="p-4 rounded-2xl flex items-center justify-between shadow-lg {{ $toastType === 'success' ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white' }}">
            <span class="font-bold text-sm">{{ $toastMessage }}</span>
            <button type="button" wire:click="$set('toastMessage', '')" class="text-white/80 hover:text-white text-sm font-bold ml-4" aria-label="Dismiss notification">✕</button>
        </div>
    @endif

    @if($press && ! $press->isActive())
        <div role="alert" class="p-4 rounded-2xl bg-rose-50 dark:bg-rose-950/30 border border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-200 text-xs font-semibold">
            Your printing press account is currently suspended by the platform administrator. Access to linked organizations is paused until reactivated.
        </div>
    @endif

    <!-- Invite Link & Partner Card -->
    @if($press)
        @php
            $inviteUrl = $press->invite_url;
            $whatsappText = urlencode("Register your organization on iCard Maker with {$press->name} as your printing partner: {$inviteUrl}");
            $qrSvg = str_replace('<?xml version="1.0" encoding="UTF-8"?>', '', (string) \SimpleSoftwareIO\QrCode\Facades\QrCode::size(136)->margin(1)->generate($inviteUrl));
        @endphp
        <div class="bg-gradient-to-br from-indigo-900 via-indigo-950 to-slate-900 text-white rounded-3xl p-6 sm:p-8 shadow-xl border border-indigo-800/50">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-6">
                <div class="space-y-4 flex-1">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <span class="px-3 py-1 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-400/30 text-[11px] font-black uppercase tracking-wider">
                            Free Printing Press Partner
                        </span>
                        @if($press->isVerified())
                            <span class="px-3 py-1 rounded-full bg-amber-400/20 text-amber-300 border border-amber-400/30 text-[11px] font-black uppercase tracking-wider">
                                ✓ Verified Partner
                            </span>
                        @endif
                        <span class="px-3 py-1 rounded-full {{ $press->isActive() ? 'bg-indigo-500/20 text-indigo-200' : 'bg-rose-500/30 text-rose-200' }} text-[11px] font-bold uppercase">
                            {{ ucfirst($press->status) }}
                        </span>
                    </div>

                    <div>
                        <h3 class="text-2xl font-black tracking-tight">{{ $press->name }}</h3>
                        <p class="text-xs text-indigo-200/80 mt-1 max-w-2xl leading-relaxed">
                            Share your partner invite link or code with schools, colleges, and companies. When they sign up or enter your code, your press is automatically linked to design, verify, and export their ID cards.
                        </p>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                        <!-- Partner Code Box -->
                        <div class="p-3.5 rounded-2xl bg-white/10 border border-white/15 flex items-center justify-between gap-3" x-data="{ copiedCode: false }">
                            <div>
                                <span class="text-[10px] font-bold uppercase tracking-widest text-indigo-200 block">Partner Code</span>
                                <code id="press-partner-code" class="text-lg font-mono font-black text-amber-300 tracking-wider">{{ $press->invite_code }}</code>
                            </div>
                            <div class="flex items-center gap-2">
                                <button type="button"
                                        @click="navigator.clipboard.writeText('{{ $press->invite_code }}'); copiedCode = true; setTimeout(() => copiedCode = false, 2000)"
                                        class="min-w-8 min-h-8 px-3 py-1.5 rounded-xl bg-white/15 hover:bg-white/25 text-xs font-bold transition cursor-pointer">
                                    <span x-text="copiedCode ? 'Copied ✓' : 'Copy Code'">Copy Code</span>
                                </button>
                                <span role="status" class="sr-only" x-text="copiedCode ? 'Partner code copied' : ''"></span>
                            </div>
                        </div>

                        <!-- Linked Orgs Stat -->
                        <div class="p-3.5 rounded-2xl bg-white/10 border border-white/15 flex items-center justify-between gap-3">
                            <div>
                                <span class="text-[10px] font-bold uppercase tracking-widest text-indigo-200 block">Linked Organizations</span>
                                <span class="text-lg font-black text-white">{{ $press->activeOrganizations->count() }} Active</span>
                            </div>
                            <a href="{{ route('schools') }}" wire:navigate class="px-3.5 py-2 rounded-xl bg-amber-400 hover:bg-amber-300 text-slate-950 text-xs font-black uppercase tracking-wider transition">
                                Manage →
                            </a>
                        </div>
                    </div>

                    <!-- Invite URL & Share Bar -->
                    <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 pt-1" x-data="{ copiedLink: false }">
                        <input id="press-invite-url" type="text" readonly value="{{ $inviteUrl }}" aria-label="Organization invite link"
                               class="flex-1 px-3.5 py-2.5 rounded-xl bg-slate-950/60 border border-white/15 text-xs font-mono text-indigo-100 select-all" />
                        <div class="flex items-center gap-2 shrink-0">
                            <button type="button"
                                    @click="navigator.clipboard.writeText('{{ $inviteUrl }}'); copiedLink = true; setTimeout(() => copiedLink = false, 2000)"
                                    class="min-h-9 px-4 py-2.5 rounded-xl bg-indigo-500 hover:bg-indigo-400 text-white text-xs font-bold transition cursor-pointer">
                                <span x-text="copiedLink ? 'Copied ✓' : 'Copy Invite Link'">Copy Invite Link</span>
                            </button>
                            <span role="status" class="sr-only" x-text="copiedLink ? 'Invite link copied' : ''"></span>
                            <a href="https://wa.me/?text={{ $whatsappText }}" target="_blank" rel="noopener"
                               class="min-h-9 px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold transition inline-flex items-center gap-1.5">
                                <span>Share on WhatsApp</span>
                            </a>
                        </div>
                    </div>
                </div>

                <!-- QR Code Box -->
                <div class="bg-white p-4 rounded-2xl shadow-lg flex flex-col items-center justify-center shrink-0 self-center">
                    <div class="w-36 h-36 flex items-center justify-center">
                        {!! $qrSvg !!}
                    </div>
                    <span class="text-[10px] font-black uppercase tracking-wider text-slate-700 mt-2">Scan to Join</span>
                </div>
            </div>
        </div>
    @endif

    <!-- Business Details Form -->
    <div class="bg-white dark:bg-gray-800 rounded-3xl p-6 sm:p-8 shadow-xl border border-gray-100 dark:border-gray-700">
        <div class="pb-5 border-b border-gray-100 dark:border-gray-700 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h3 class="text-lg font-extrabold text-gray-900 dark:text-gray-100">
                    {{ $press ? __('Printing Press Business Details') : __('Set Up Your Printing Press Profile') }}
                </h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                    {{ __('Organizations linked to your press will see your business name, city, and logo under Printing Partners.') }}
                </p>
            </div>
            @if(! $isOwner)
                <span class="px-3 py-1 rounded-xl bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300 text-xs font-bold">
                    Staff View (Read-only)
                </span>
            @endif
        </div>

        <form wire:submit="saveProfile" class="mt-6 space-y-6">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                <div class="md:col-span-2">
                    <x-input-label for="press_name" :value="__('Business / Printing Press Name')" />
                    <x-text-input wire:model="name" id="press_name" type="text" class="mt-1 block w-full" required :disabled="!$isOwner" placeholder="e.g. Shree Sai Card Printers" />
                    <x-input-error :messages="$errors->get('name')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="press_mobile" :value="__('Business Contact Phone')" />
                    <x-text-input wire:model="mobile" id="press_mobile" type="tel" class="mt-1 block w-full" required :disabled="!$isOwner" placeholder="e.g. 9876543210" />
                    <x-input-error :messages="$errors->get('mobile')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="press_email" :value="__('Business Email')" />
                    <x-text-input wire:model="email" id="press_email" type="email" class="mt-1 block w-full" :disabled="!$isOwner" placeholder="e.g. orders@press.com" />
                    <x-input-error :messages="$errors->get('email')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="press_gstin" :value="__('GSTIN (Optional)')" />
                    <x-text-input wire:model="gstin" id="press_gstin" type="text" maxlength="15" class="mt-1 block w-full font-mono uppercase" :disabled="!$isOwner" placeholder="27AAAAA0000A1Z5" />
                    <x-input-error :messages="$errors->get('gstin')" class="mt-2" />
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label for="press_city" :value="__('City')" />
                        <x-text-input wire:model="city" id="press_city" type="text" class="mt-1 block w-full" required :disabled="!$isOwner" placeholder="Mumbai" />
                        <x-input-error :messages="$errors->get('city')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="press_state" :value="__('State')" />
                        <x-text-input wire:model="state" id="press_state" type="text" class="mt-1 block w-full" :disabled="!$isOwner" placeholder="Maharashtra" />
                        <x-input-error :messages="$errors->get('state')" class="mt-2" />
                    </div>
                </div>

                <div class="md:col-span-2">
                    <x-input-label for="press_address" :value="__('Shop / Office Address')" />
                    <textarea wire:model="address" id="press_address" rows="2" @disabled(!$isOwner)
                              class="mt-1 block w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-xl shadow-sm text-sm"></textarea>
                    <x-input-error :messages="$errors->get('address')" class="mt-2" />
                </div>

                <div class="md:col-span-2">
                    <x-input-label :value="__('Press Logo (Optional)')" />
                    <div class="mt-2 flex items-center gap-5">
                        @if ($logo)
                            <img src="{{ $logo->temporaryUrl() }}" alt="Logo preview" class="h-16 w-16 object-contain rounded-2xl border border-gray-200 bg-gray-50 p-1" />
                        @elseif ($currentLogoPath)
                            <img src="{{ asset('storage/' . $currentLogoPath) }}" alt="{{ $name }}" class="h-16 w-16 object-contain rounded-2xl border border-gray-200 bg-gray-50 p-1" />
                        @else
                            <div class="h-16 w-16 bg-gray-100 dark:bg-gray-900 rounded-2xl flex items-center justify-center text-gray-400 font-black">
                                {{ strtoupper(substr($name ?: 'PR', 0, 2)) }}
                            </div>
                        @endif

                        @if($isOwner)
                            <div>
                                <input type="file" wire:model="logo" id="press_logo_input" class="hidden" accept="image/*" />
                                <label for="press_logo_input" class="cursor-pointer inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-700 rounded-xl font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-wider hover:bg-gray-50 dark:hover:bg-gray-900 transition">
                                    {{ __('Upload Logo') }}
                                </label>
                                <span class="text-xs text-gray-400 block mt-1.5">{{ __('PNG or JPG up to 2MB') }}</span>
                            </div>
                        @endif
                    </div>
                    <x-input-error :messages="$errors->get('logo')" class="mt-2" />
                </div>
            </div>

            @if($isOwner)
                <div class="flex justify-end pt-3 border-t border-gray-100 dark:border-gray-700">
                    <button type="submit" wire:loading.attr="disabled" wire:target="saveProfile"
                            class="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs uppercase tracking-wider rounded-xl shadow transition cursor-pointer">
                        <span wire:loading.remove wire:target="saveProfile">{{ __('Save Press Profile') }}</span>
                        <span wire:loading wire:target="saveProfile">{{ __('Saving...') }}</span>
                    </button>
                </div>
            @endif
        </form>
    </div>

    <!-- Staff Logins Section -->
    @if($press)
        <div class="bg-white dark:bg-gray-800 rounded-3xl p-6 sm:p-8 shadow-xl border border-gray-100 dark:border-gray-700 space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-gray-100 dark:border-gray-700">
                <div>
                    <h3 class="text-lg font-extrabold text-gray-900 dark:text-gray-100">{{ __('Press Team & Staff Logins') }}</h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                        {{ __('Staff members can design templates, verify cards, and run exports for all organizations linked to your press.') }}
                    </p>
                </div>
                @if($isOwner)
                    <button type="button" wire:click="openStaffModal"
                            class="inline-flex items-center gap-2 px-4 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs uppercase tracking-wider rounded-xl shadow transition cursor-pointer self-start sm:self-auto">
                        <span>+ Add Staff Login</span>
                    </button>
                @endif
            </div>

            <div class="divide-y divide-gray-100 dark:divide-gray-700/70">
                @foreach($press->pressUsers as $member)
                    <div class="py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-full bg-indigo-50 dark:bg-indigo-950 text-indigo-600 dark:text-indigo-300 font-bold flex items-center justify-center text-xs shrink-0">
                                {{ strtoupper(substr($member->user?->name ?? 'U', 0, 2)) }}
                            </div>
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="font-bold text-sm text-gray-900 dark:text-gray-100">{{ $member->user?->name }}</span>
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-black uppercase {{ $member->role === 'owner' ? 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300' : 'bg-indigo-50 text-indigo-700 dark:bg-indigo-950/60 dark:text-indigo-300' }}">
                                        {{ $member->role }}
                                    </span>
                                </div>
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $member->user?->email }} • {{ $member->user?->mobile }}
                                </p>
                            </div>
                        </div>

                        @if($isOwner && $member->role !== 'owner')
                            <button type="button" wire:click="removeStaffMember({{ $member->id }})" wire:confirm="Remove this staff member from your printing press?"
                                    class="px-3 py-1.5 rounded-xl text-xs font-bold text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/30 transition cursor-pointer self-end sm:self-auto">
                                Remove
                            </button>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Add Staff Modal -->
    @if($showAddStaffModal)
        <div class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
            <div class="fixed inset-0 bg-gray-950/60 backdrop-blur-sm" wire:click="$set('showAddStaffModal', false)"></div>

            <div role="dialog" aria-modal="true" aria-labelledby="add-press-staff-title" class="bg-white dark:bg-gray-800 rounded-3xl shadow-2xl w-full max-w-md z-50 border border-gray-100 dark:border-gray-700 p-6 sm:p-8 space-y-5 relative">
                <div class="flex items-center justify-between pb-3 border-b border-gray-100 dark:border-gray-700">
                    <h3 id="add-press-staff-title" class="text-base font-bold text-gray-900 dark:text-gray-100">Add Printing Press Staff</h3>
                    <button type="button" wire:click="$set('showAddStaffModal', false)" class="text-gray-400 hover:text-gray-600" aria-label="Close dialog">✕</button>
                </div>

                <div class="grid grid-cols-2 gap-2 p-1 bg-gray-100 dark:bg-gray-900 rounded-2xl text-xs font-bold">
                    <button type="button" wire:click="$set('staffMode', 'existing')"
                            class="py-2 rounded-xl transition cursor-pointer {{ $staffMode === 'existing' ? 'bg-white dark:bg-gray-800 text-indigo-600 shadow-sm' : 'text-gray-500' }}">
                        Existing User
                    </button>
                    <button type="button" wire:click="$set('staffMode', 'create')"
                            class="py-2 rounded-xl transition cursor-pointer {{ $staffMode === 'create' ? 'bg-white dark:bg-gray-800 text-indigo-600 shadow-sm' : 'text-gray-500' }}">
                        Create New Staff Login
                    </button>
                </div>

                <form wire:submit="addStaffMember" class="space-y-4">
                    @if($staffMode === 'existing')
                        <div>
                            <x-input-label for="staffLookup" :value="__('Registered Mobile Number or Email')" />
                            <x-text-input wire:model="staffLookup" id="staffLookup" type="text" class="mt-1 block w-full" required placeholder="e.g. 9876543210 or operator@press.com" />
                            <x-input-error :messages="$errors->get('staffLookup')" class="mt-2" />
                        </div>
                    @else
                        <div>
                            <x-input-label for="newStaffName" :value="__('Staff Full Name')" />
                            <x-text-input wire:model="newStaffName" id="newStaffName" type="text" class="mt-1 block w-full" required placeholder="e.g. Amit Patil" />
                            <x-input-error :messages="$errors->get('newStaffName')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="newStaffEmail" :value="__('Email Address')" />
                            <x-text-input wire:model="newStaffEmail" id="newStaffEmail" type="email" class="mt-1 block w-full" required placeholder="amit@press.com" />
                            <x-input-error :messages="$errors->get('newStaffEmail')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="newStaffMobile" :value="__('10-Digit Mobile Number')" />
                            <x-text-input wire:model="newStaffMobile" id="newStaffMobile" type="tel" maxlength="10" class="mt-1 block w-full font-mono" required placeholder="9876543210" />
                            <x-input-error :messages="$errors->get('newStaffMobile')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="newStaffPassword" :value="__('Temporary Password')" />
                            <x-text-input wire:model="newStaffPassword" id="newStaffPassword" type="password" class="mt-1 block w-full" required placeholder="Minimum 8 characters" />
                            <x-input-error :messages="$errors->get('newStaffPassword')" class="mt-2" />
                        </div>
                    @endif

                    <div class="flex justify-end gap-2 pt-3 border-t border-gray-100 dark:border-gray-700">
                        <button type="button" wire:click="$set('showAddStaffModal', false)" class="px-4 py-2 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-bold text-gray-600 dark:text-gray-300">
                            Cancel
                        </button>
                        <button type="submit" class="px-5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold uppercase tracking-wider shadow cursor-pointer">
                            Add Staff
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>

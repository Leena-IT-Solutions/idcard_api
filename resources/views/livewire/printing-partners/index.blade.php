<?php

use App\Models\Export;
use App\Models\OrganizationPress;
use App\Models\PrintingPress;
use App\Models\School;
use Livewire\Volt\Component;

new class extends Component {
    public string $partnerCode = '';
    public ?int $linkToRevokeId = null;
    public bool $confirmingRevoke = false;

    public string $toastMessage = '';
    public string $toastType = 'success';

    public function mount(): void
    {
        $this->authorizeOrgAdmin();
    }

    protected function authorizeOrgAdmin(): int
    {
        $user = auth()->user();
        $schoolId = (int) session('active_school_id', 0);

        if (! $schoolId || ! $user?->isDirectOrgAdmin($schoolId)) {
            abort(403);
        }

        return $schoolId;
    }

    public function linkPressByCode(): void
    {
        $schoolId = $this->authorizeOrgAdmin();

        $this->validate([
            'partnerCode' => 'required|string|max:25',
        ], [
            'partnerCode.required' => 'Please enter the printing press partner code (e.g. PRS-XXXXXX).',
        ]);

        $code = strtoupper(trim($this->partnerCode));
        $press = PrintingPress::where('invite_code', $code)->first();

        if (! $press) {
            $this->addError('partnerCode', 'No printing press found with that partner code.');
            return;
        }

        if (! $press->isActive()) {
            $this->addError('partnerCode', 'That printing press account is currently inactive.');
            return;
        }

        $existing = OrganizationPress::where('school_id', $schoolId)
            ->where('printing_press_id', $press->id)
            ->first();

        if ($existing && $existing->status === OrganizationPress::STATUS_ACTIVE) {
            $this->addError('partnerCode', "{$press->name} already has active access to this organization.");
            return;
        }

        OrganizationPress::updateOrCreate(
            ['school_id' => $schoolId, 'printing_press_id' => $press->id],
            [
                'linked_via' => $existing ? $existing->linked_via : OrganizationPress::LINKED_CODE,
                'status' => OrganizationPress::STATUS_ACTIVE,
                'created_by' => auth()->id(),
                'revoked_by' => null,
                'revoked_at' => null,
            ]
        );

        $this->partnerCode = '';
        $this->toast("{$press->name} is now linked as a printing partner for your organization.");
    }

    public function confirmRevoke(int $linkId): void
    {
        $schoolId = $this->authorizeOrgAdmin();
        $link = OrganizationPress::where('school_id', $schoolId)->findOrFail($linkId);
        $this->linkToRevokeId = $link->id;
        $this->confirmingRevoke = true;
    }

    public function revokeAccess(): void
    {
        $schoolId = $this->authorizeOrgAdmin();
        if (! $this->linkToRevokeId) {
            return;
        }

        $link = OrganizationPress::with('press')
            ->where('school_id', $schoolId)
            ->findOrFail($this->linkToRevokeId);

        $link->update([
            'status' => OrganizationPress::STATUS_REVOKED,
            'revoked_by' => auth()->id(),
            'revoked_at' => now(),
        ]);

        $pressName = $link->press?->name ?? 'Printing press';
        $this->confirmingRevoke = false;
        $this->linkToRevokeId = null;
        $this->toast("Access revoked for {$pressName}. They can no longer view or export your organization's cards.");
    }

    public function restoreAccess(int $linkId): void
    {
        $schoolId = $this->authorizeOrgAdmin();
        $link = OrganizationPress::with('press')
            ->where('school_id', $schoolId)
            ->findOrFail($linkId);

        if (! $link->press || ! $link->press->isActive()) {
            $this->toast('This printing press account is currently suspended and cannot be restored.', 'error');
            return;
        }

        $link->update([
            'status' => OrganizationPress::STATUS_ACTIVE,
            'revoked_by' => null,
            'revoked_at' => null,
        ]);

        $this->toast("Access restored for {$link->press->name}.");
    }

    protected function toast(string $msg, string $type = 'success'): void
    {
        $this->toastMessage = $msg;
        $this->toastType = $type;
    }

    public function with(): array
    {
        $schoolId = (int) session('active_school_id', 0);
        $school = $schoolId ? School::find($schoolId) : null;

        $links = $schoolId
            ? OrganizationPress::with(['press.owner', 'revoker'])
                ->where('school_id', $schoolId)
                ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
                ->orderByDesc('updated_at')
                ->get()
            : collect();

        $exportCounts = $schoolId
            ? Export::where('school_id', $schoolId)
                ->whereNotNull('printing_press_id')
                ->selectRaw('printing_press_id, count(*) as total_exports')
                ->groupBy('printing_press_id')
                ->pluck('total_exports', 'printing_press_id')
            : collect();

        return [
            'school' => $school,
            'activeLinks' => $links->where('status', OrganizationPress::STATUS_ACTIVE),
            'revokedLinks' => $links->where('status', OrganizationPress::STATUS_REVOKED),
            'exportCounts' => $exportCounts,
        ];
    }
}; ?>

<div class="space-y-8 pb-12">
    @if($toastMessage)
        <div role="status" class="p-4 rounded-2xl flex items-center justify-between shadow-lg {{ $toastType === 'success' ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white' }}">
            <span class="font-bold text-sm">{{ $toastMessage }}</span>
            <button type="button" wire:click="$set('toastMessage', '')" class="text-white/80 hover:text-white ml-4" aria-label="Dismiss">✕</button>
        </div>
    @endif

    <!-- Data Ownership Notice & Connect Press by Code -->
    <div class="bg-white dark:bg-gray-800 rounded-3xl p-6 sm:p-8 shadow-xl border border-gray-100 dark:border-gray-700 space-y-6">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-6 pb-6 border-b border-gray-100 dark:border-gray-700">
            <div class="flex items-start gap-4">
                <div class="p-3.5 bg-indigo-50 dark:bg-indigo-950/40 text-indigo-600 dark:text-indigo-400 rounded-2xl shrink-0">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                    </svg>
                </div>
                <div>
                    <h3 class="text-xl font-extrabold text-gray-900 dark:text-gray-100">
                        Printing Partners for {{ $school?->name ?? 'Your Organization' }}
                    </h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 max-w-2xl leading-relaxed">
                        <strong>Your organization owns all its data.</strong> Linked printing presses can help design templates, verify ID cards, and export print-ready sheets (using your organization's credit wallet). They cannot access billing, delete your organization, or change user roles — and you can revoke access instantly at any time.
                    </p>
                </div>
            </div>
        </div>

        <!-- Add Press by Code Form -->
        <form wire:submit="linkPressByCode" class="flex flex-col sm:flex-row items-stretch sm:items-start gap-3">
            <div class="flex-1">
                <label for="partnerCodeInput" class="sr-only">Printing Press Partner Code</label>
                <input id="partnerCodeInput" type="text" wire:model="partnerCode" placeholder="Enter Printing Press Partner Code (e.g. PRS-7K2Q)"
                       class="w-full px-4 py-3 rounded-2xl bg-gray-50 dark:bg-gray-900 border border-gray-200 dark:border-gray-700 text-sm font-mono uppercase text-gray-900 dark:text-gray-100 focus:ring-2 focus:ring-indigo-500" />
                <x-input-error :messages="$errors->get('partnerCode')" class="mt-1.5" />
            </div>
            <button type="submit" wire:loading.attr="disabled" wire:target="linkPressByCode"
                    class="px-6 py-3 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs uppercase tracking-wider rounded-2xl shadow transition cursor-pointer shrink-0">
                <span wire:loading.remove wire:target="linkPressByCode">+ Authorize Printing Press</span>
                <span wire:loading wire:target="linkPressByCode">Linking...</span>
            </button>
        </form>
    </div>

    <!-- Active Printing Partners -->
    <div class="bg-white dark:bg-gray-800 rounded-3xl p-6 sm:p-8 shadow-xl border border-gray-100 dark:border-gray-700 space-y-5">
        <div class="flex items-center justify-between pb-4 border-b border-gray-100 dark:border-gray-700">
            <div>
                <h4 class="text-base font-extrabold text-gray-900 dark:text-gray-100">Active Printing Partners ({{ $activeLinks->count() }})</h4>
                <p class="text-xs text-gray-500 dark:text-gray-400">Presses currently authorized to prepare and export ID cards for your organization.</p>
            </div>
        </div>

        <div class="space-y-4">
            @forelse($activeLinks as $link)
                @php
                    $press = $link->press;
                    $exportsRun = (int) ($exportCounts[$link->printing_press_id] ?? 0);
                @endphp
                @if($press)
                    <div class="p-5 rounded-2xl border border-gray-100 dark:border-gray-700 bg-gray-50/70 dark:bg-gray-900/50 flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <div class="flex items-start gap-4">
                            @if($press->logo_path)
                                <img src="{{ asset('storage/' . $press->logo_path) }}" alt="{{ $press->name }}" class="w-14 h-14 rounded-2xl object-contain bg-white border border-gray-200 p-1 shrink-0" />
                            @else
                                <div class="w-14 h-14 rounded-2xl bg-indigo-600 text-white font-black text-lg flex items-center justify-center shrink-0">
                                    {{ strtoupper(substr($press->name, 0, 2)) }}
                                </div>
                            @endif

                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h5 class="text-base font-extrabold text-gray-900 dark:text-gray-100">{{ $press->name }}</h5>
                                    <span class="px-2 py-0.5 rounded-md bg-indigo-50 dark:bg-indigo-950 text-indigo-700 dark:text-indigo-300 font-mono text-[11px] font-bold">
                                        {{ $press->invite_code }}
                                    </span>
                                    @if($press->isVerified())
                                        <span class="px-2 py-0.5 rounded-md bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300 text-[10px] font-black uppercase">
                                            ✓ Verified Partner
                                        </span>
                                    @endif
                                    @if(! $press->isActive())
                                        <span class="px-2 py-0.5 rounded-md bg-rose-100 text-rose-700 text-[10px] font-black uppercase">
                                            Suspended by Platform
                                        </span>
                                    @endif
                                </div>

                                <p class="text-xs text-gray-600 dark:text-gray-300">
                                    {{ $press->city ?: 'India' }}{{ $press->state ? ', ' . $press->state : '' }}
                                    @if($press->mobile) • {{ $press->mobile }} @endif
                                    @if($press->email) • {{ $press->email }} @endif
                                </p>

                                <p class="text-[11px] text-gray-400">
                                    Linked via <strong>{{ str_replace('_', ' ', ucfirst($link->linked_via)) }}</strong> on {{ $link->created_at?->format('d M Y') }}
                                    • <strong>{{ $exportsRun }}</strong> export batch(es) completed
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 self-end md:self-center shrink-0">
                            <button type="button" wire:click="confirmRevoke({{ $link->id }})"
                                    class="px-4 py-2 rounded-xl bg-rose-50 hover:bg-rose-100 dark:bg-rose-950/40 dark:hover:bg-rose-900/60 text-rose-600 dark:text-rose-300 border border-rose-200 dark:border-rose-800 text-xs font-bold uppercase tracking-wider transition cursor-pointer">
                                Revoke Access
                            </button>
                        </div>
                    </div>
                @endif
            @empty
                <div class="py-10 text-center text-gray-400 dark:text-gray-500 border-2 border-dashed border-gray-200 dark:border-gray-700 rounded-2xl text-xs">
                    No printing presses are linked to your organization right now. Enter a press's partner code above whenever you want a press to manage or print your cards.
                </div>
            @endforelse
        </div>
    </div>

    <!-- Revoked Partners History -->
    @if($revokedLinks->isNotEmpty())
        <div class="bg-white dark:bg-gray-800 rounded-3xl p-6 sm:p-8 shadow-sm border border-gray-100 dark:border-gray-700 space-y-4">
            <h4 class="text-sm font-extrabold text-gray-700 dark:text-gray-300 uppercase tracking-wider">Previously Revoked Partners</h4>
            <div class="divide-y divide-gray-100 dark:divide-gray-700/70">
                @foreach($revokedLinks as $link)
                    @if($link->press)
                        <div class="py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                            <div>
                                <span class="font-bold text-gray-800 dark:text-gray-200">{{ $link->press->name }}</span>
                                <span class="font-mono text-gray-400 ml-1">({{ $link->press->invite_code }})</span>
                                <p class="text-[11px] text-gray-400 mt-0.5">
                                    Revoked {{ $link->revoked_at?->diffForHumans() ?? 'previously' }}
                                    @if($link->revoker) by {{ $link->revoker->name }} @endif
                                </p>
                            </div>
                            <button type="button" wire:click="restoreAccess({{ $link->id }})"
                                    class="px-3.5 py-1.5 rounded-xl bg-gray-100 hover:bg-indigo-50 dark:bg-gray-700 text-gray-700 hover:text-indigo-600 dark:text-gray-200 text-xs font-bold transition cursor-pointer self-end sm:self-auto">
                                Restore Access
                            </button>
                        </div>
                    @endif
                @endforeach
            </div>
        </div>
    @endif

    <!-- Revoke Confirmation Modal -->
    @if($confirmingRevoke)
        <div class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
            <div class="fixed inset-0 bg-gray-950/60 backdrop-blur-sm" wire:click="$set('confirmingRevoke', false)"></div>
            <div role="dialog" aria-modal="true" aria-labelledby="revoke-press-title" class="bg-white dark:bg-gray-800 rounded-3xl shadow-2xl w-full max-w-md z-50 border border-gray-100 dark:border-gray-700 p-6 sm:p-8 space-y-5 relative">
                <div class="flex items-start gap-3.5">
                    <div class="p-3 rounded-2xl bg-rose-50 dark:bg-rose-950/50 text-rose-600 shrink-0">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                        </svg>
                    </div>
                    <div>
                        <h3 id="revoke-press-title" class="text-base font-bold text-gray-900 dark:text-gray-100">Revoke Printing Press Access?</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-1.5 leading-relaxed">
                            This takes effect immediately. The printing press will lose access to your campaigns, member records, templates, and exports. Your data and templates remain safely in your organization.
                        </p>
                    </div>
                </div>

                <div class="flex justify-end gap-2.5 pt-3 border-t border-gray-100 dark:border-gray-700">
                    <button type="button" wire:click="$set('confirmingRevoke', false)" class="px-4 py-2 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-bold text-gray-700 dark:text-gray-300">
                        Cancel
                    </button>
                    <button type="button" wire:click="revokeAccess" class="px-5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold uppercase tracking-wider shadow cursor-pointer">
                        Revoke Immediately
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>

<?php

use App\Models\OrganizationPress;
use App\Models\PrintingPress;
use Livewire\Volt\Component;

new class extends Component {
    public string $search = '';
    public string $filterStatus = 'all'; // all | active | suspended | verified | unverified
    public string $toastMessage = '';

    public function mount(): void
    {
        if (! auth()->user()?->hasRole('saas_admin')) {
            abort(403);
        }
    }

    public function toggleVerify(int $pressId): void
    {
        if (! auth()->user()?->hasRole('saas_admin')) {
            abort(403);
        }

        $press = PrintingPress::findOrFail($pressId);
        $press->update([
            'verified_at' => $press->verified_at ? null : now(),
        ]);

        $this->toastMessage = $press->verified_at
            ? "{$press->name} marked as Verified Partner."
            : "Verification badge removed from {$press->name}.";
    }

    public function toggleSuspend(int $pressId): void
    {
        if (! auth()->user()?->hasRole('saas_admin')) {
            abort(403);
        }

        $press = PrintingPress::findOrFail($pressId);
        $nextStatus = $press->isActive() ? PrintingPress::STATUS_SUSPENDED : PrintingPress::STATUS_ACTIVE;
        $press->update(['status' => $nextStatus]);

        $this->toastMessage = $nextStatus === PrintingPress::STATUS_SUSPENDED
            ? "{$press->name} has been suspended."
            : "{$press->name} has been reactivated.";
    }

    public function with(): array
    {
        $query = PrintingPress::with(['owner'])
            ->withCount([
                'organizationLinks as active_orgs_count' => fn ($q) => $q->where('status', OrganizationPress::STATUS_ACTIVE),
                'pressUsers as team_count',
                'exports as exports_count',
            ]);

        if ($this->search !== '') {
            $term = '%' . trim($this->search) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('invite_code', 'like', $term)
                    ->orWhere('city', 'like', $term)
                    ->orWhere('gstin', 'like', $term)
                    ->orWhere('mobile', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhereHas('owner', fn ($oq) => $oq->where('name', 'like', $term)->orWhere('mobile', 'like', $term));
            });
        }

        match ($this->filterStatus) {
            'active' => $query->where('status', PrintingPress::STATUS_ACTIVE),
            'suspended' => $query->where('status', PrintingPress::STATUS_SUSPENDED),
            'verified' => $query->whereNotNull('verified_at'),
            'unverified' => $query->whereNull('verified_at'),
            default => null,
        };

        return [
            'presses' => $query->orderByDesc('id')->get(),
            'totalPresses' => PrintingPress::count(),
            'activePresses' => PrintingPress::where('status', PrintingPress::STATUS_ACTIVE)->count(),
            'verifiedPresses' => PrintingPress::whereNotNull('verified_at')->count(),
            'totalLinkedOrgs' => OrganizationPress::where('status', OrganizationPress::STATUS_ACTIVE)->count(),
        ];
    }
}; ?>

<div class="space-y-6 pb-12">
    @if($toastMessage)
        <div role="status" class="p-4 rounded-2xl bg-emerald-600 text-white text-sm font-bold flex items-center justify-between shadow-lg">
            <span>{{ $toastMessage }}</span>
            <button type="button" wire:click="$set('toastMessage', '')" class="text-white/80 hover:text-white ml-4" aria-label="Dismiss">✕</button>
        </div>
    @endif

    <!-- Summary KPI Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white dark:bg-gray-800 rounded-3xl p-5 border border-gray-100 dark:border-gray-700 shadow-sm">
            <span class="text-[10px] font-black uppercase tracking-widest text-gray-400">Total Presses</span>
            <p class="text-2xl font-black text-gray-900 dark:text-white mt-1">{{ number_format($totalPresses) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-800 rounded-3xl p-5 border border-gray-100 dark:border-gray-700 shadow-sm">
            <span class="text-[10px] font-black uppercase tracking-widest text-emerald-500">Active Accounts</span>
            <p class="text-2xl font-black text-emerald-600 dark:text-emerald-400 mt-1">{{ number_format($activePresses) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-800 rounded-3xl p-5 border border-gray-100 dark:border-gray-700 shadow-sm">
            <span class="text-[10px] font-black uppercase tracking-widest text-amber-500">Verified Partners</span>
            <p class="text-2xl font-black text-amber-600 dark:text-amber-400 mt-1">{{ number_format($verifiedPresses) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-800 rounded-3xl p-5 border border-gray-100 dark:border-gray-700 shadow-sm">
            <span class="text-[10px] font-black uppercase tracking-widest text-indigo-500">Active Org Links</span>
            <p class="text-2xl font-black text-indigo-600 dark:text-indigo-400 mt-1">{{ number_format($totalLinkedOrgs) }}</p>
        </div>
    </div>

    <!-- Search & Status Filter Bar -->
    <div class="bg-white dark:bg-gray-800 rounded-3xl p-5 border border-gray-100 dark:border-gray-700 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="relative flex-1">
            <input type="search" wire:model.live.debounce.200ms="search"
                   placeholder="Search by press name, invite code, city, GSTIN, owner or phone..."
                   class="w-full px-4 py-2.5 rounded-2xl bg-gray-50 dark:bg-gray-900 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-gray-100 focus:ring-2 focus:ring-indigo-500" />
        </div>
        <div class="flex flex-wrap items-center gap-1.5">
            @foreach(['all' => 'All', 'active' => 'Active', 'verified' => 'Verified', 'unverified' => 'Unverified', 'suspended' => 'Suspended'] as $key => $label)
                <button type="button" wire:click="$set('filterStatus', '{{ $key }}')"
                        class="px-3.5 py-2 rounded-xl text-xs font-bold transition cursor-pointer {{ $filterStatus === $key ? 'bg-indigo-600 text-white shadow-sm' : 'bg-gray-100 dark:bg-gray-900 text-gray-600 dark:text-gray-300 hover:bg-gray-200' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>
    </div>

    <!-- Responsive Data Table (Desktop) + Stacked Cards (Mobile) -->
    <div class="bg-white dark:bg-gray-800 rounded-3xl border border-gray-100 dark:border-gray-700 shadow-xl overflow-hidden">
        <div tabindex="0" role="region" aria-label="Registered printing presses" class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <caption class="sr-only">Registered printing press partner directory</caption>
                <thead class="bg-gray-50 dark:bg-gray-900/80 border-b border-gray-100 dark:border-gray-700 text-[10px] font-black uppercase tracking-widest text-gray-400">
                    <tr>
                        <th scope="col" class="px-6 py-4">Printing Press</th>
                        <th scope="col" class="px-4 py-4">Owner & Contact</th>
                        <th scope="col" class="px-4 py-4">City & GSTIN</th>
                        <th scope="col" class="px-4 py-4 text-center">Linked Orgs</th>
                        <th scope="col" class="px-4 py-4 text-center">Status</th>
                        <th scope="col" class="px-6 py-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700/60 text-xs">
                    @forelse($presses as $press)
                        <tr class="hover:bg-gray-50/70 dark:hover:bg-gray-900/40 transition">
                            <th scope="row" class="px-6 py-4 font-normal text-left">
                                <div class="flex items-center gap-3">
                                    <div class="w-10 h-10 rounded-2xl bg-indigo-50 dark:bg-indigo-950 text-indigo-600 dark:text-indigo-300 font-black flex items-center justify-center shrink-0">
                                        {{ strtoupper(substr($press->name, 0, 2)) }}
                                    </div>
                                    <div>
                                        <div class="font-extrabold text-sm text-gray-900 dark:text-gray-100 flex items-center gap-1.5">
                                            <span>{{ $press->name }}</span>
                                            @if($press->isVerified())
                                                <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300 text-[9px] font-black uppercase">Verified</span>
                                            @endif
                                        </div>
                                        <span class="font-mono text-[11px] text-indigo-600 dark:text-indigo-400 font-bold">{{ $press->invite_code }}</span>
                                    </div>
                                </div>
                            </th>
                            <td class="px-4 py-4 whitespace-nowrap">
                                <p class="font-bold text-gray-800 dark:text-gray-200">{{ $press->owner?->name ?? 'N/A' }}</p>
                                <p class="text-gray-500 dark:text-gray-400">{{ $press->mobile ?: $press->owner?->mobile }} • {{ $press->team_count }} staff</p>
                            </td>
                            <td class="px-4 py-4 whitespace-nowrap">
                                <p class="font-semibold text-gray-800 dark:text-gray-200">{{ $press->city ?: '—' }}{{ $press->state ? ', ' . $press->state : '' }}</p>
                                <p class="font-mono text-[11px] text-gray-400">{{ $press->gstin ?: 'No GSTIN' }}</p>
                            </td>
                            <td class="px-4 py-4 text-center whitespace-nowrap">
                                <span class="px-2.5 py-1 rounded-xl bg-indigo-50 dark:bg-indigo-950/60 text-indigo-700 dark:text-indigo-300 font-black">
                                    {{ $press->active_orgs_count }}
                                </span>
                                <span class="block text-[10px] text-gray-400 mt-0.5">{{ $press->exports_count }} exports</span>
                            </td>
                            <td class="px-4 py-4 text-center whitespace-nowrap">
                                @if($press->isActive())
                                    <span class="px-2.5 py-1 rounded-full bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 text-[10px] font-black uppercase">Active</span>
                                @else
                                    <span class="px-2.5 py-1 rounded-full bg-rose-50 dark:bg-rose-950/50 text-rose-700 dark:text-rose-300 text-[10px] font-black uppercase">Suspended</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-2">
                                    <button type="button" wire:click="toggleVerify({{ $press->id }})"
                                            class="px-3 py-1.5 rounded-xl text-[11px] font-bold transition cursor-pointer {{ $press->isVerified() ? 'bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200' : 'bg-amber-500 hover:bg-amber-600 text-white' }}">
                                        {{ $press->isVerified() ? 'Unverify' : 'Verify' }}
                                    </button>
                                    <button type="button" wire:click="toggleSuspend({{ $press->id }})"
                                            class="px-3 py-1.5 rounded-xl text-[11px] font-bold transition cursor-pointer {{ $press->isActive() ? 'bg-rose-50 hover:bg-rose-100 text-rose-600 dark:bg-rose-950/40 dark:text-rose-300' : 'bg-emerald-600 hover:bg-emerald-700 text-white' }}">
                                        {{ $press->isActive() ? 'Suspend' : 'Activate' }}
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-6 py-12 text-center text-gray-400">
                                No printing presses registered yet.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

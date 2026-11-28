<?php

use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\Tenant;

new class extends Component {
    /** From this many tenants on the menu offers a search field above the list. */
    public const SEARCH_THRESHOLD = 8;

    /** @return Collection<int, Tenant> */
    #[Computed]
    public function tenants(): Collection
    {
        return NoerdAuth::user()->accessibleTenants();
    }

    public function switchTenant(int $tenantId): void
    {
        // Membership for everybody, every tenant of the installation for a
        // super admin — the same answer the per-request membership check gives.
        abort_unless(NoerdAuth::user()->canAccessTenant($tenantId), 403);

        TenantHelper::setSelectedTenantId($tenantId);

        $redirectUrl = '/';
        $referer = request()->header('Referer');

        if ($referer) {
            // Only the PATH (+ query) of the referer is ever redirected to — the
            // header is client-supplied, so its origin is never trusted.
            $path = (string) parse_url($referer, PHP_URL_PATH);
            $query = parse_url($referer, PHP_URL_QUERY);
            $sameSiteUrl = '/' . ltrim($path, '/') . ($query ? '?' . $query : '');
            $segments = explode('/', mb_trim($path, '/'));
            $appPrefix = $segments[0] ?? null;

            if ($appPrefix) {
                // System paths that are always accessible: the setup area,
                // the apps dashboard and every core screen under the noerd
                // URL prefix (user, no-tenant, ...).
                $systemPaths = ['setup', 'noerd-apps', mb_trim(config('noerd.routes.prefix', 'noerd'), '/')];

                if (in_array($appPrefix, $systemPaths, true)) {
                    $redirectUrl = $sameSiteUrl;
                } else {
                    $newTenant = Tenant::find($tenantId);
                    $hasApp = $newTenant?->tenantApps()
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($appPrefix)])
                        ->exists();

                    if ($hasApp) {
                        $redirectUrl = $sameSiteUrl;
                    }
                }
            }
        }

        $this->redirect($redirectUrl);
    }
} ?>

@php
    $selectedTenantId = TenantHelper::getSelectedTenantId();
    $currentTenantName = $this->tenants->firstWhere('id', $selectedTenantId)?->name ?? __('Tenant');
    $canCreateTenant = NoerdAuth::user()->isAdmin()
        && config('noerd.features.new_tenant');
    $showSearch = $this->tenants->count() >= self::SEARCH_THRESHOLD;
@endphp

{{-- Reachable on every screen width: below `lg` the trigger shrinks to its icon
     (the tenant name stays readable for screen readers), the menu is the same. --}}
<x-noerd::action-menu align="left" width="w-56" wrapperClass="relative flex" panelClass="top-full">
    <x-slot:trigger>
        <x-noerd::button variant="pill"
                         icon="building-office-2"
                         @click="open = ! open"
                         class="relative"
                         x-bind:aria-expanded="open"
                         aria-haspopup="true"
                         title="{{ __('Switch Tenant') }}">
            <span class="max-w-[12rem] truncate max-lg:sr-only">{{ $currentTenantName }}</span>
            <x-icon name="chevron-down" mini class="ml-1 h-4 w-4 shrink-0 max-lg:hidden" />
        </x-noerd::button>
    </x-slot:trigger>

    {{-- The entries scroll inside the panel, so a long list never runs off the
         screen; the search field (from SEARCH_THRESHOLD tenants on) filters them
         in the browser and stays on top while scrolling. --}}
    <div x-data="{
            query: '',
            names: {{ \Illuminate\Support\Js::from($this->tenants->map(fn (Tenant $tenant): string => mb_strtolower((string) $tenant->name))->values()) }},
            matches(name) { const term = this.query.trim().toLowerCase(); return term === '' || name.includes(term) },
            get hasMatch() { return this.names.some((name) => this.matches(name)) },
         }"
         x-effect="if (! open) query = ''">
        @if($showSearch)
            <div class="border-b border-gray-100 px-2 pt-1 pb-2">
                <input type="search"
                       x-model="query"
                       data-noerd-action-menu-autofocus
                       placeholder="{{ __('Search') }}"
                       aria-label="{{ __('Search tenant') }}"
                       autocomplete="off"
                       class="block w-full rounded-md border-0 px-2.5 py-1.5 text-sm text-gray-900 ring-1 ring-gray-300 ring-inset placeholder:text-gray-400 focus:ring-2 focus:ring-gray-400 focus:ring-inset">
            </div>
        @endif

        <div class="max-h-[min(24rem,60vh)] overflow-y-auto overscroll-contain">
            @foreach($this->tenants as $tenant)
                <x-noerd::action-menu-item
                    wire:key="tenant-{{ $tenant->id }}"
                    wire:click="switchTenant({{ $tenant->id }})"
                    :active="$tenant->id === $selectedTenantId"
                    class="justify-between"
                    x-show="matches({{ \Illuminate\Support\Js::from(mb_strtolower((string) $tenant->name)) }})"
                >
                    <span class="truncate">{{ $tenant->name }}</span>
                    @if($tenant->id === $selectedTenantId)
                        <x-icon name="check" mini class="h-4 w-4 shrink-0 text-gray-500" />
                    @endif
                </x-noerd::action-menu-item>
            @endforeach

            @if($showSearch)
                <p x-show="! hasMatch"
                   x-cloak
                   class="px-4 py-2 text-sm text-gray-500">{{ __('No results found') }}</p>
            @endif
        </div>
    </div>

    @if($canCreateTenant)
        <x-noerd::action-menu-separator/>

        <x-noerd::action-menu-item :href="route('noerd.create-tenant')" navigate>
            <x-icon name="plus" mini class="h-4 w-4 shrink-0" />
            {{ __('New Tenant') }}
        </x-noerd::action-menu-item>
    @endif
</x-noerd::action-menu>

<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdUser;
use Noerd\Models\Tenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{user: NoerdUser, tenants: array<int, Tenant>}
 */
function createMemberWithTenants(int $count): array
{
    $user = NoerdUser::factory()->create();

    $tenants = [];
    foreach (range(1, $count) as $i) {
        $tenant = Tenant::factory()->create(['name' => "Tenant {$i}"]);
        $user->tenants()->attach($tenant->id);
        $tenants[] = $tenant;
    }

    TenantHelper::setSelectedTenantId($tenants[0]->id);

    return ['user' => $user, 'tenants' => $tenants];
}

it('shows the tenant switcher in the quick-menu for an admin with a single tenant', function (): void {
    $admin = NoerdUser::factory()->adminUser()->create();

    $this->actingAs($admin);

    Livewire::test('noerd::layout.quick-menu')
        ->assertSeeLivewire('noerd::layout.tenant-switcher');
});

it('hides the tenant switcher for a non-admin with a single tenant', function (): void {
    $member = createMemberWithTenants(1);

    $this->actingAs($member['user']);

    Livewire::test('noerd::layout.quick-menu')
        ->assertDontSeeLivewire('noerd::layout.tenant-switcher');
});

it('shows the tenant switcher for a non-admin with multiple tenants', function (): void {
    $member = createMemberWithTenants(2);

    $this->actingAs($member['user']);

    Livewire::test('noerd::layout.quick-menu')
        ->assertSeeLivewire('noerd::layout.tenant-switcher');
});

it('lists all tenants the user belongs to', function (): void {
    $user = NoerdUser::factory()->create();
    $alpha = Tenant::factory()->create(['name' => 'Alpha Tenant']);
    $beta = Tenant::factory()->create(['name' => 'Beta Tenant']);
    $user->tenants()->attach([$alpha->id, $beta->id]);
    TenantHelper::setSelectedTenantId($alpha->id);

    $this->actingAs($user);

    Livewire::test('noerd::layout.tenant-switcher')
        ->assertSee('Alpha Tenant')
        ->assertSee('Beta Tenant');
});

it('shows the create-tenant entry for admins', function (): void {
    $admin = NoerdUser::factory()->adminUser()->create();

    $this->actingAs($admin);

    Livewire::test('noerd::layout.tenant-switcher')
        ->assertSee(__('New Tenant'));
});

it('hides the create-tenant entry for non-admins', function (): void {
    $member = createMemberWithTenants(2);

    $this->actingAs($member['user']);

    Livewire::test('noerd::layout.tenant-switcher')
        ->assertDontSee(__('New Tenant'));
});

it('switches the selected tenant and redirects', function (): void {
    $member = createMemberWithTenants(2);
    [$first, $second] = $member['tenants'];

    $this->actingAs($member['user']);

    Livewire::test('noerd::layout.tenant-switcher')
        ->call('switchTenant', $second->id)
        ->assertRedirect('/');

    expect(TenantHelper::getSelectedTenantId())->toBe($second->id);
});

it('does not switch to a tenant the user has no access to', function (): void {
    $member = createMemberWithTenants(1);
    $foreign = Tenant::factory()->create();

    $this->actingAs($member['user']);

    Livewire::test('noerd::layout.tenant-switcher')
        ->call('switchTenant', $foreign->id);

    expect(TenantHelper::getSelectedTenantId())->toBe($member['tenants'][0]->id);
});

it('lists every tenant of the installation for a super admin', function (): void {
    $superAdmin = NoerdUser::factory()->create(['super_admin' => true]);
    $member = Tenant::factory()->create(['name' => 'Member Tenant']);
    $foreign = Tenant::factory()->create(['name' => 'Foreign Tenant']);
    $superAdmin->tenants()->attach($member->id);
    TenantHelper::setSelectedTenantId($member->id);

    $this->actingAs($superAdmin);

    Livewire::test('noerd::layout.tenant-switcher')
        ->assertSee('Member Tenant')
        ->assertSee('Foreign Tenant');
});

it('lets a super admin switch to a tenant it is no member of', function (): void {
    $superAdmin = NoerdUser::factory()->create(['super_admin' => true]);
    $member = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $superAdmin->tenants()->attach($member->id);
    TenantHelper::setSelectedTenantId($member->id);

    $this->actingAs($superAdmin);

    Livewire::test('noerd::layout.tenant-switcher')
        ->call('switchTenant', $foreign->id)
        ->assertRedirect('/');

    expect(TenantHelper::getSelectedTenantId())->toBe($foreign->id);
});

it('shows the switcher to a super admin of a single membership when more tenants exist', function (): void {
    config(['noerd.features.new_tenant' => false]);
    $superAdmin = NoerdUser::factory()->create(['super_admin' => true]);
    $member = Tenant::factory()->create();
    Tenant::factory()->create();
    $superAdmin->tenants()->attach($member->id);
    TenantHelper::setSelectedTenantId($member->id);

    $this->actingAs($superAdmin);

    Livewire::test('noerd::layout.quick-menu')
        ->assertSeeLivewire('noerd::layout.tenant-switcher');
});

it('offers a search field from eight tenants on', function (): void {
    $member = createMemberWithTenants(8);

    $this->actingAs($member['user']);

    Livewire::test('noerd::layout.tenant-switcher')
        ->assertSeeHtml('data-noerd-action-menu-autofocus')
        ->assertSee(__('No results found'));
});

it('offers no search field below eight tenants', function (): void {
    $member = createMemberWithTenants(7);

    $this->actingAs($member['user']);

    Livewire::test('noerd::layout.tenant-switcher')
        ->assertDontSeeHtml('data-noerd-action-menu-autofocus')
        ->assertSee('Tenant 7');
});

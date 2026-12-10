<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Permissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_endpoints_need_a_token(): void
    {
        $this->getJson('/api/v1/admin/roles')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_permissions_are_enforced_on_the_server(): void
    {
        foreach ([RoleName::Customer] as $role) {
            $this->getJson('/api/v1/admin/roles', $this->asUser($this->userWithRole($role)))
                ->assertForbidden()
                ->assertJsonPath('error.code', 'forbidden');
        }

        foreach ([RoleName::Support, RoleName::Compliance, RoleName::Finance, RoleName::Admin, RoleName::SuperAdmin] as $role) {
            $this->getJson('/api/v1/admin/roles', $this->asUser($this->userWithRole($role)))
                ->assertOk()
                ->assertJsonFragment(['name' => 'compliance']);
        }
    }

    public function test_role_permissions_follow_the_catalogue(): void
    {
        $admin = $this->userWithRole(RoleName::Admin);
        $support = $this->userWithRole(RoleName::Support);
        $super = $this->userWithRole(RoleName::SuperAdmin);

        $compliance = $this->userWithRole(RoleName::Compliance);
        $finance = $this->userWithRole(RoleName::Finance);

        $this->assertTrue($admin->hasPermission(Permissions::ACCOUNTS_FREEZE));
        $this->assertFalse($admin->hasPermission(Permissions::SETTINGS_MANAGE));
        $this->assertTrue($support->hasPermission(Permissions::LEDGER_VIEW));
        $this->assertFalse($support->hasPermission(Permissions::ACCOUNTS_FREEZE));
        $this->assertTrue($compliance->hasPermission(Permissions::ACCOUNTS_FREEZE));
        $this->assertFalse($compliance->hasPermission(Permissions::LEDGER_ADJUST));
        $this->assertTrue($finance->hasPermission(Permissions::LEDGER_ADJUST));
        $this->assertFalse($finance->hasPermission(Permissions::ACCOUNTS_FREEZE));
        $this->assertTrue($super->hasPermission(Permissions::SETTINGS_MANAGE));
        $this->assertTrue($super->hasPermission('anything.at.all'));
    }

    public function test_the_permission_seeder_is_idempotent(): void
    {
        $before = Role::with('permissions')->get()->mapWithKeys(fn ($r) => [$r->name => $r->permissions->pluck('name')->sort()->values()->all()]);

        $this->seed(RolesAndPermissionsSeeder::class);

        $after = Role::with('permissions')->get()->mapWithKeys(fn ($r) => [$r->name => $r->permissions->pluck('name')->sort()->values()->all()]);
        $this->assertEquals($before, $after);
        $this->assertSame(count(RoleName::cases()), Role::count());
    }
}

<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_search_users_by_any_phone_format(): void
    {
        $support = $this->userWithRole(RoleName::Support);
        $this->userWithRole(RoleName::Customer, ['name' => 'سارة', 'phone' => '+963933123456']);
        $this->userWithRole(RoleName::Customer, ['name' => 'خالد']);

        $this->getJson('/api/v1/admin/users?search=0933123456', $this->asUser($support))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'سارة')
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/admin/users?search=خالد&role=customer', $this->asUser($support))
            ->assertOk()->assertJsonCount(1, 'data');

        // Viewing is not managing.
        $target = User::where('name', 'سارة')->first();
        $this->postJson("/api/v1/admin/users/{$target->id}/suspend", ['reason' => 'اختبار'], $this->asUser($support))
            ->assertForbidden();
    }

    public function test_an_admin_suspends_a_customer_who_is_signed_out_everywhere(): void
    {
        $admin = $this->userWithRole(RoleName::Admin);
        $customer = $this->userWithRole(RoleName::Customer);
        $token = $customer->createToken('phone')->plainTextToken;

        $this->postJson("/api/v1/admin/users/{$customer->id}/suspend", ['reason' => 'احتيال مشتبه'], $this->asUser($admin))
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer $token"])->assertUnauthorized();

        $entry = AuditLog::where('action', 'user.suspended')->firstOrFail();
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertSame($customer->id, $entry->subject_id);
        $this->assertSame('احتيال مشتبه', $entry->properties['reason']);

        $this->postJson("/api/v1/admin/users/{$customer->id}/unsuspend", [], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'active');
    }

    public function test_staff_only_act_on_people_below_them_and_never_on_themselves(): void
    {
        $admin = $this->userWithRole(RoleName::Admin);
        $otherAdmin = $this->userWithRole(RoleName::Admin);
        $super = $this->userWithRole(RoleName::SuperAdmin);

        $this->postJson("/api/v1/admin/users/{$otherAdmin->id}/suspend", ['reason' => 'خلاف'], $this->asUser($admin))->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$super->id}/suspend", ['reason' => 'خلاف'], $this->asUser($admin))->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$admin->id}/suspend", ['reason' => 'خطأ'], $this->asUser($admin))
            ->assertStatus(422)->assertJsonPath('error.code', 'cannot_target_self');

        $this->postJson("/api/v1/admin/users/{$otherAdmin->id}/suspend", ['reason' => 'قرار الإدارة'], $this->asUser($super))->assertOk();
    }

    public function test_role_grants_follow_rank_and_system_roles_stay_automatic(): void
    {
        $admin = $this->userWithRole(RoleName::Admin);
        $super = $this->userWithRole(RoleName::SuperAdmin);
        $user = $this->userWithRole(RoleName::Customer);

        $this->postJson("/api/v1/admin/users/{$user->id}/roles", ['role' => 'support'], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.roles', ['customer', 'support']);
        $this->postJson("/api/v1/admin/users/{$user->id}/roles", ['role' => 'admin'], $this->asUser($admin))->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$user->id}/roles", ['role' => 'customer'], $this->asUser($super))
            ->assertStatus(422)->assertJsonPath('error.code', 'role_not_assignable');

        $this->postJson("/api/v1/admin/users/{$user->id}/roles", ['role' => 'admin'], $this->asUser($super))->assertOk();
        // Now an admin, the user is out of the other admin's reach.
        $this->deleteJson("/api/v1/admin/users/{$user->id}/roles/support", [], $this->asUser($admin))->assertForbidden();
        $this->deleteJson("/api/v1/admin/users/{$user->id}/roles/admin", [], $this->asUser($super))->assertOk();

        $this->assertSame(
            ['user.role_granted', 'user.role_granted', 'user.role_revoked'],
            AuditLog::orderBy('id')->pluck('action')->all(),
        );
    }
}

<?php

namespace Tests\Feature;

use App\Modules\Identity\Enums\RoleName;
use App\Shared\Audit\Audit;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_entries_are_append_only_even_for_raw_sql(): void
    {
        $user = $this->userWithRole(RoleName::Customer);
        $entry = $this->app->make(Audit::class)->record('test.action', $user, ['x' => 1], $user);

        $this->assertDatabaseRejects(fn () => DB::table('audit_logs')->where('id', $entry->id)->update(['action' => 'forged']));
        $this->assertDatabaseRejects(fn () => DB::table('audit_logs')->where('id', $entry->id)->delete());
        $this->assertSame('test.action', AuditLog::find($entry->id)->action);

        $this->expectException(LogicException::class);
        $entry->update(['action' => 'forged']);
    }

    public function test_secrets_are_redacted_before_writing(): void
    {
        $entry = $this->app->make(Audit::class)->record('test.action', null, [
            'password' => 'secret123',
            'nested' => ['token' => 'abc', 'code' => '123456', 'kept' => 'ok'],
        ]);

        $this->assertSame('[محذوف]', $entry->properties['password']);
        $this->assertSame('[محذوف]', $entry->properties['nested']['token']);
        $this->assertSame('[محذوف]', $entry->properties['nested']['code']);
        $this->assertSame('ok', $entry->properties['nested']['kept']);
        $this->assertStringNotContainsString('secret123', DB::table('audit_logs')->value('properties'));
    }

    public function test_the_audit_log_is_readable_with_audit_view_and_filterable(): void
    {
        $admin = $this->userWithRole(RoleName::Admin);
        $audit = $this->app->make(Audit::class);
        $audit->record('account.frozen', null, [], $admin);
        $audit->record('account.unfrozen', null, [], $admin);
        $audit->record('store.created', null, [], $admin);

        $this->getJson('/api/v1/admin/audit-logs', $this->asUser($this->userWithRole(RoleName::Support)))->assertForbidden();

        $this->getJson('/api/v1/admin/audit-logs?action=account.', $this->asUser($admin))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.action', 'account.unfrozen') // newest first
            ->assertJsonPath('data.0.actor.id', $admin->id);
        $this->getJson('/api/v1/admin/audit-logs?action=store.created', $this->asUser($admin))
            ->assertOk()->assertJsonCount(1, 'data');
    }
}

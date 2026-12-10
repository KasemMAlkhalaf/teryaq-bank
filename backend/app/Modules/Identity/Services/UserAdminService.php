<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Staff actions on accounts. The route already requires `users.manage`; on
 * top of that a staff member may only act on people below them:
 * support, compliance, finance < admin < super_admin. Nobody acts on their own account here.
 */
class UserAdminService
{
    /** Roles granted by hand. customer follows from sign-up. */
    public const ASSIGNABLE = [RoleName::Support, RoleName::Compliance, RoleName::Finance, RoleName::Admin, RoleName::SuperAdmin];

    public function __construct(private readonly Audit $audit) {}

    public function suspend(User $actor, User $target, string $reason): User
    {
        $this->assertCanManage($actor, $target);
        if (! $target->isActive()) {
            throw new DomainException('already_suspended', 'الحساب موقوف مسبقاً.', 409);
        }

        DB::transaction(function () use ($actor, $target, $reason) {
            $target->suspend($reason);
            $this->audit->record('user.suspended', $target, ['reason' => $reason], $actor);
        });

        return $target;
    }

    public function unsuspend(User $actor, User $target): User
    {
        $this->assertCanManage($actor, $target);
        if ($target->isActive()) {
            throw new DomainException('not_suspended', 'الحساب غير موقوف.', 409);
        }

        DB::transaction(function () use ($actor, $target) {
            $target->unsuspend();
            $this->audit->record('user.unsuspended', $target, [], $actor);
        });

        return $target;
    }

    public function grantRole(User $actor, User $target, RoleName $role): User
    {
        $this->assertCanAssign($actor, $target, $role);
        if ($target->hasRole($role)) {
            throw new DomainException('role_already_granted', 'لدى المستخدم هذا الدور مسبقاً.', 409);
        }

        DB::transaction(function () use ($actor, $target, $role) {
            $target->assignRole($role);
            $this->audit->record('user.role_granted', $target, ['role' => $role->value], $actor);
        });

        return $target;
    }

    public function revokeRole(User $actor, User $target, RoleName $role): User
    {
        $this->assertCanAssign($actor, $target, $role);
        if (! $target->hasRole($role)) {
            throw new DomainException('role_not_granted', 'ليس لدى المستخدم هذا الدور.', 409);
        }

        DB::transaction(function () use ($actor, $target, $role) {
            $target->removeRole($role);
            $this->audit->record('user.role_revoked', $target, ['role' => $role->value], $actor);
        });

        return $target;
    }

    /** 0 customer, 1 support/compliance/finance, 2 admin, 3 super_admin. */
    public static function rank(User $user): int
    {
        return match (true) {
            $user->hasRole(RoleName::SuperAdmin) => 3,
            $user->hasRole(RoleName::Admin) => 2,
            $user->hasRole(RoleName::Support, RoleName::Compliance, RoleName::Finance) => 1,
            default => 0,
        };
    }

    private static function roleRank(RoleName $role): int
    {
        return match ($role) {
            RoleName::SuperAdmin => 3,
            RoleName::Admin => 2,
            RoleName::Support, RoleName::Compliance, RoleName::Finance => 1,
            default => 0,
        };
    }

    private function assertCanManage(User $actor, User $target): void
    {
        if ($actor->is($target)) {
            throw new DomainException('cannot_target_self', 'لا يمكنك تنفيذ هذا الإجراء على حسابك.', 422);
        }
        // A super admin may act on anyone else; everyone else only below them.
        if (! $actor->hasRole(RoleName::SuperAdmin) && self::rank($actor) <= self::rank($target)) {
            throw new AuthorizationException;
        }
    }

    private function assertCanAssign(User $actor, User $target, RoleName $role): void
    {
        if (! in_array($role, self::ASSIGNABLE, true)) {
            throw new DomainException('role_not_assignable', 'هذا الدور يُمنح تلقائياً ولا يُعدَّل يدوياً.', 422);
        }
        $this->assertCanManage($actor, $target);
        if (! $actor->hasRole(RoleName::SuperAdmin) && self::rank($actor) <= self::roleRank($role)) {
            throw new AuthorizationException;
        }
    }
}

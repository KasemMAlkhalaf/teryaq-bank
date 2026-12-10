<?php

namespace App\Modules\Identity\Enums;

/** Platform roles. Merchants (Phase 3) get their own role then. */
enum RoleName: string
{
    case Customer = 'customer';
    case Agent = 'agent';
    case Support = 'support';
    case Compliance = 'compliance';
    case Finance = 'finance';
    case Admin = 'admin';
    case SuperAdmin = 'super_admin';
}

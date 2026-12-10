<?php

namespace App\Modules\Identity\Events;

use App\Modules\Identity\Models\User;

/**
 * The user proved they hold their number (first completed sign-in, or a
 * password reset). Dispatched inside the same transaction; the Wallets
 * module listens and opens the wallet.
 */
final class PhoneVerified
{
    public function __construct(public readonly User $user) {}
}

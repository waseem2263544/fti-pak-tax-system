<?php

namespace App\Mcp;

use App\Models\User;

/**
 * The team member Claude acts as: FTI_MCP_ACTOR_EMAIL if set, else the first
 * administrator. The controller signs this user in for the request, so
 * created_by, comment authors and the activity log all name them, and the log
 * marks the change "via Claude".
 */
class Actor
{
    private static ?User $user = null;

    public static function user(): ?User
    {
        if (self::$user) {
            return self::$user;
        }

        $email = (string) config('services.wht_mcp.actor_email', '');

        return self::$user = ($email !== '' ? User::where('email', $email)->first() : null)
            ?? User::whereHas('roles', fn($q) => $q->where('name', 'admin'))->orderBy('id')->first()
            ?? User::orderBy('id')->first();
    }
}

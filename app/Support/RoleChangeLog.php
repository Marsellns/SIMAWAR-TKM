<?php

namespace App\Support;

use App\Models\User;

/**
 * Role changes live in the permission pivot table, which the model audit
 * trail cannot see. Record them explicitly so the Activity Log shows who
 * granted which access to whom.
 */
final class RoleChangeLog
{
    /**
     * Replace the user's roles and record old → new in the Activity Log.
     *
     * @param  list<string>  $roles
     */
    public static function sync(User $user, array $roles, string $reason): void
    {
        $old = $user->getRoleNames()->sort()->values()->all();
        $user->syncRoles($roles);
        $new = $user->fresh()->getRoleNames()->sort()->values()->all();

        if ($old === $new) {
            return;
        }

        activity()
            ->performedOn($user)
            ->causedBy(auth()->user())
            ->event('updated')
            ->withProperties([
                'old' => ['roles' => $old === [] ? '(none)' : implode(', ', $old)],
                'attributes' => ['roles' => implode(', ', $new)],
                'reason' => $reason,
            ])
            ->log('updated');
    }
}

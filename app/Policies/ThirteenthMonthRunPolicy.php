<?php

namespace App\Policies;

use App\Models\ThirteenthMonthRun;
use App\Models\User;

class ThirteenthMonthRunPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('thirteenth-months.view');
    }

    public function view(User $user, ThirteenthMonthRun $run): bool
    {
        return $user->can('thirteenth-months.view') && $user->canAccessCompany($run->company);
    }

    public function create(User $user): bool
    {
        return $user->can('thirteenth-months.create');
    }

    public function update(User $user, ThirteenthMonthRun $run): bool
    {
        return $run->isDraft()
            && $user->can('thirteenth-months.edit')
            && $user->canAccessCompany($run->company);
    }

    public function delete(User $user, ThirteenthMonthRun $run): bool
    {
        return $run->isDraft()
            && $user->can('thirteenth-months.delete')
            && $user->canAccessCompany($run->company);
    }

    public function finalize(User $user, ThirteenthMonthRun $run): bool
    {
        return $run->isDraft()
            && $user->can('thirteenth-months.finalize')
            && $user->canAccessCompany($run->company);
    }

    public function reopen(User $user, ThirteenthMonthRun $run): bool
    {
        return ! $run->isDraft()
            && $user->can('thirteenth-months.reopen')
            && $user->canAccessCompany($run->company);
    }

    public function export(User $user, ThirteenthMonthRun $run): bool
    {
        return $user->can('thirteenth-months.export') && $user->canAccessCompany($run->company);
    }
}

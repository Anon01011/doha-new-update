<?php
namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

trait BelongsToEmployeeBranch
{
    /**
     * The "booted" method of the model.
     *
     * @return void
     */
    protected static function bootBelongsToEmployeeBranch()
    {
        static::addGlobalScope('employee_branch', function (Builder $builder) {
            if (app()->runningInConsole()) {
                return;
            }

            // Guard against recursive resolution while the guard is still
            // authenticating the user.
            if (!Auth::hasUser()) {
                return;
            }

            $user = Auth::user();

            if (!$user) {
                return;
            }

            // Admins have unrestricted access to all branches, matching the
            // behaviour of the BelongsToCompany scope.
            if ($user->isAdmin()) {
                return;
            }

            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $selfEmployeeId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);

            if ($assignedCompanyIds->isEmpty() && $subordinateIds->isEmpty() && !$selfEmployeeId) {
                // Non-admin with no company, subordinates, or linked employee sees no rows.
                $builder->whereRaw('1 = 0');
                return;
            }

            $builder->whereHas('employee', function ($query) use ($assignedCompanyIds, $subordinateIds, $selfEmployeeId) {
                $query->withoutGlobalScope('company')->where(function ($sub) use ($assignedCompanyIds, $subordinateIds, $selfEmployeeId) {
                    $added = false;
                    if ($assignedCompanyIds->isNotEmpty()) {
                        $sub->whereIn('company_id', $assignedCompanyIds);
                        $added = true;
                    }
                    if ($subordinateIds->isNotEmpty()) {
                        if ($added) {
                            $sub->orWhereIn('id', $subordinateIds);
                        } else {
                            $sub->whereIn('id', $subordinateIds);
                            $added = true;
                        }
                    }
                    if ($selfEmployeeId) {
                        if ($added) {
                            $sub->orWhere('id', $selfEmployeeId);
                        } else {
                            $sub->where('id', $selfEmployeeId);
                        }
                    }
                });
            });
        });
    }
}
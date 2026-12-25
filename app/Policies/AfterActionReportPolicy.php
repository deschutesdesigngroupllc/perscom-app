<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AfterActionReport;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\User;
use App\Services\AfterActionReportService;
use App\Services\ChainOfCommandService;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class AfterActionReportPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the member may open the list of reports.
     *
     * The list itself only holds the reports the member may read.
     */
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser instanceof User || $this->viewEvery($authUser);
    }

    /**
     * Determine whether the member may read every report.
     */
    public function viewEvery(AuthUser $authUser): bool
    {
        return $authUser->can('view_any_after_action_report')
            || $authUser->can('view_after_action_report')
            || $this->isStaff($authUser);
    }

    public function view(AuthUser $authUser, ?AfterActionReport $afterActionReport = null): bool
    {
        if (! $afterActionReport instanceof AfterActionReport) {
            return $this->viewAny($authUser);
        }

        return $this->viewEvery($authUser)
            || ($authUser instanceof User && AfterActionReportService::canRead($authUser, $afterActionReport));
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('create_after_action_report')
            || $this->isStaff($authUser)
            || ($authUser instanceof User && ChainOfCommandService::isLeader($authUser));
    }

    /**
     * Determine whether the member may change the report while it is a draft.
     */
    public function update(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $afterActionReport->isDraft()
            && ($authUser->can('update_after_action_report') || $this->canFile($authUser, $afterActionReport));
    }

    /**
     * Determine whether the member may submit the draft.
     */
    public function submit(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $this->update($authUser, $afterActionReport);
    }

    /**
     * Determine whether the member may mark the report Reviewed.
     */
    public function review(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $afterActionReport->status === AfterActionReportStatus::SUBMITTED
            && $authUser instanceof User
            && AfterActionReportService::canReview($authUser, $afterActionReport);
    }

    /**
     * Determine whether the member may return the report for correction.
     */
    public function returnForCorrection(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $afterActionReport->canBeReturned()
            && $authUser instanceof User
            && AfterActionReportService::canReview($authUser, $afterActionReport);
    }

    /**
     * Determine whether the member may amend the report after it was submitted.
     */
    public function amend(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $authUser instanceof User && AfterActionReportService::canAmend($authUser, $afterActionReport);
    }

    public function delete(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $authUser->can('delete_after_action_report')
            || ($afterActionReport->isDraft() && $this->canFile($authUser, $afterActionReport));
    }

    public function restore(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $authUser->can('restore_after_action_report');
    }

    public function forceDelete(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $authUser->can('force_delete_after_action_report');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('force_delete_any_after_action_report');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('restore_any_after_action_report');
    }

    public function replicate(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $authUser->can('replicate_after_action_report');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('reorder_after_action_report');
    }

    protected function isStaff(AuthUser $authUser): bool
    {
        return $authUser instanceof User && ChainOfCommandService::isStaff($authUser);
    }

    protected function canFile(AuthUser $authUser, AfterActionReport $afterActionReport): bool
    {
        return $authUser instanceof User && AfterActionReportService::canFile(
            $authUser,
            $afterActionReport->evolution,
            $afterActionReport->unit,
        );
    }
}

<?php

namespace App\Modules\Leave\Infrastructure\Services;

use App\Modules\Leave\Contracts\PendingLeaveDirectory;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use App\Modules\Leave\Infrastructure\Models\RequestApproval;

final class EloquentPendingLeaveDirectory implements PendingLeaveDirectory
{
    public function pendingRequests(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return AdministrativeRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('request_type', [
                AdministrativeRequest::TYPE_CUTI,
                AdministrativeRequest::TYPE_IZIN,
            ])
            ->whereIn('status', [
                AdministrativeRequest::STATUS_SUBMITTED,
                AdministrativeRequest::STATUS_UNDER_REVIEW,
            ])
            ->whereHas('approvals', fn ($query) => $query
                ->where('status', RequestApproval::STATUS_PENDING))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (AdministrativeRequest $request): array => [
                'id' => $request->id,
                'employee_id' => $request->employee_id,
                'request_type' => $request->request_type,
                'category' => $request->category,
                'start_date' => $request->start_date->toDateString(),
                'end_date' => $request->end_date->toDateString(),
                'submitted_at' => $request->submitted_at?->toIso8601String(),
            ])
            ->all();
    }
}

<?php

namespace App\Modules\Leave\Infrastructure\Services;

use App\Modules\Leave\Contracts\ApprovedLeaveDirectory;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use Carbon\CarbonImmutable;

final class EloquentApprovedLeaveDirectory implements ApprovedLeaveDirectory
{
    public function approvedDatesFor(int $employeeId, string $from, string $to): array
    {
        $requests = AdministrativeRequest::query()
            ->where('employee_id', $employeeId)
            ->whereIn('request_type', [AdministrativeRequest::TYPE_CUTI, AdministrativeRequest::TYPE_IZIN])
            ->where('status', AdministrativeRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $to)
            ->whereDate('end_date', '>=', $from)
            ->get();

        $fromDate = CarbonImmutable::parse($from);
        $toDate = CarbonImmutable::parse($to);
        $dates = [];

        foreach ($requests as $request) {
            $start = $request->start_date->toImmutable();
            $end = $request->end_date->toImmutable();

            if ($start->lessThan($fromDate)) {
                $start = $fromDate;
            }

            if ($end->greaterThan($toDate)) {
                $end = $toDate;
            }

            for ($cursor = $start; $cursor->lessThanOrEqualTo($end); $cursor = $cursor->addDay()) {
                $dates[$cursor->toDateString()] = true;
            }
        }

        return array_keys($dates);
    }
}

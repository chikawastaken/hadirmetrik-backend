<?php

namespace App\Modules\Leave\Infrastructure\Services;

use App\Modules\Leave\Contracts\ApprovedLeaveDirectory;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class EloquentApprovedLeaveDirectory implements ApprovedLeaveDirectory
{
    public function approvedDatesFor(int $employeeId, string $from, string $to): array
    {
        $requests = $this->requestsFor([$employeeId], $from, $to);
        $dates = [];

        foreach ($requests as $request) {
            foreach ($this->datesFor($request, $from, $to) as $date) {
                $dates[$date] = true;
            }
        }

        return array_keys($dates);
    }

    public function approvedDatesByEmployee(array $employeeIds, string $from, string $to): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $byEmployee = [];

        foreach ($this->requestsFor($employeeIds, $from, $to) as $request) {
            foreach ($this->datesFor($request, $from, $to) as $date) {
                $byEmployee[$request->employee_id][$date] = true;
            }
        }

        $result = [];

        foreach ($byEmployee as $employeeId => $dates) {
            $result[$employeeId] = array_keys($dates);
        }

        return $result;
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, AdministrativeRequest>
     */
    private function requestsFor(array $employeeIds, string $from, string $to): Collection
    {
        return AdministrativeRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('request_type', [AdministrativeRequest::TYPE_CUTI, AdministrativeRequest::TYPE_IZIN])
            ->where('status', AdministrativeRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $to)
            ->whereDate('end_date', '>=', $from)
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return list<string>
     */
    private function datesFor(AdministrativeRequest $request, string $from, string $to): array
    {
        $fromDate = CarbonImmutable::parse($from);
        $toDate = CarbonImmutable::parse($to);
        $dates = [];

        $start = $request->start_date->toImmutable();
        $end = $request->end_date->toImmutable();

        if ($start->lessThan($fromDate)) {
            $start = $fromDate;
        }

        if ($end->greaterThan($toDate)) {
            $end = $toDate;
        }

        for ($cursor = $start; $cursor->lessThanOrEqualTo($end); $cursor = $cursor->addDay()) {
            $dates[] = $cursor->toDateString();
        }

        return $dates;
    }
}

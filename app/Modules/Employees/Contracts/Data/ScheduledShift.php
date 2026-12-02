<?php

namespace App\Modules\Employees\Contracts\Data;

final readonly class ScheduledShift
{
    public function __construct(
        public int $shiftId,
        public string $name,
        public string $startTime,
        public string $endTime,
        public string $timezone,
        public bool $isOvernight,
    ) {}
}

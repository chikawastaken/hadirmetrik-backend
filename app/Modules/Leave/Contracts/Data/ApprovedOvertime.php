<?php

namespace App\Modules\Leave\Contracts\Data;

final readonly class ApprovedOvertime
{
    public function __construct(
        public int $requestId,
        public string $date,
        public float $hours,
    ) {}
}

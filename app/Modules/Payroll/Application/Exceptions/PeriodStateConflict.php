<?php

namespace App\Modules\Payroll\Application\Exceptions;

use App\Shared\Exceptions\ApiException;

final class PeriodStateConflict extends ApiException
{
    public function __construct(string $message = 'Status periode penggajian tidak dapat diubah saat ini.', string $code = 'STATE_NOT_TRANSITIONABLE')
    {
        parent::__construct($message, 409, ['code' => [$code]]);
    }
}

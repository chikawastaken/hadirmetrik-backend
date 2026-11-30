<?php

namespace App\Modules\Payroll\Application\Exceptions;

use App\Shared\Exceptions\ApiException;

final class StatementNotFound extends ApiException
{
    public function __construct(string $message = 'Slip gaji tidak ditemukan.')
    {
        parent::__construct($message, 404);
    }
}

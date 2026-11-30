<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payroll\Application\ReviewStatement\ReviewSalaryStatement;
use App\Modules\Payroll\Http\Presenters\SalaryStatementPresenter;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\Request;

final class HrSalaryStatementController extends Controller
{
    public function __construct(
        private readonly ReviewSalaryStatement $reviewer,
        private readonly SalaryStatementPresenter $presenter,
    ) {}

    public function review(Request $request, int $id): ApiResponse
    {
        $statement = $this->reviewer->execute($id, (int) $request->user()->getAuthIdentifier());

        return ApiResponse::success(
            ['statement' => $this->presenter->detail($statement)],
            'Slip gaji ditandai ditinjau.',
        );
    }
}

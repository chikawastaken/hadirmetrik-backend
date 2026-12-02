<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payroll\Application\AddAdjustment\AddSalaryAdjustment;
use App\Modules\Payroll\Application\PublishStatement\PublishSalaryStatement;
use App\Modules\Payroll\Application\ReviewStatement\ReviewSalaryStatement;
use App\Modules\Payroll\Application\SupersedeStatement\SupersedeSalaryStatement;
use App\Modules\Payroll\Http\Presenters\SalaryStatementPresenter;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\Request;

final class HrSalaryStatementController extends Controller
{
    public function __construct(
        private readonly ReviewSalaryStatement $reviewer,
        private readonly AddSalaryAdjustment $adjustments,
        private readonly SupersedeSalaryStatement $superseder,
        private readonly PublishSalaryStatement $publisher,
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

    public function adjust(Request $request, int $id): ApiResponse
    {
        $validated = $request->validate([
            'kind' => ['required', 'in:earning,deduction'],
            'label' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'explanation' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $statement = $this->adjustments->execute(
            $id,
            $validated,
            (int) $request->user()->getAuthIdentifier(),
        );

        return ApiResponse::success(
            ['statement' => $this->presenter->detail($statement)],
            'Penyesuaian slip gaji disimpan.',
        );
    }

    public function supersede(Request $request, int $id): ApiResponse
    {
        $statement = $this->superseder->execute(
            $id,
            (int) $request->user()->getAuthIdentifier(),
        );

        return ApiResponse::success(
            ['statement' => $this->presenter->detail($statement)],
            'Versi baru slip gaji dibuat.',
        );
    }

    public function publish(Request $request, int $id): ApiResponse
    {
        $statement = $this->publisher->execute(
            $id,
            (int) $request->user()->getAuthIdentifier(),
        );

        return ApiResponse::success(
            ['statement' => $this->presenter->detail($statement)],
            'Versi baru slip gaji dipublikasikan.',
        );
    }
}

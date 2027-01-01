<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\FinancialYearService;
use App\Support\BookYears;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Accounts → Financial years: see every year, close one, reopen the latest, correct an opening balance. */
class FinancialYearController extends Controller
{
    private const AMOUNT = ['required', 'integer', 'min:-10000000000', 'max:10000000000'];

    public function __construct(private FinancialYearService $years) {}

    public function index(): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();

        return $this->ok(['years' => $this->years->list(), 'start_month' => BookYears::startMonth($tenant), 'has_opening' => BookYears::openings($tenant) !== []]);
    }

    public function check(Request $request): JsonResponse
    {
        return $this->ok($this->years->check($request->validate(['from' => ['required', 'date_format:Y-m-d']])['from']));
    }

    public function close(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'cash' => self::AMOUNT, 'bank' => self::AMOUNT]);
        $year = $this->years->close($data['from'], $data['cash'], $data['bank'], $request->user());

        return $this->ok($year, "Financial year {$year['label']} is closed.");
    }

    public function reopen(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:500']],
            ['reason.required' => 'Say why it is being reopened.']);
        $year = $this->years->reopen($data['from'], $data['reason']);

        return $this->ok($year, "Financial year {$year['label']} is open again.");
    }

    public function opening(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'cash' => self::AMOUNT,
            'bank' => self::AMOUNT,
            // The day the company starts its books here: only asked, and only used, the first time.
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $date = BookYears::openings(app(TenantContext::class)->tenant()) === [] ? ($data['date'] ?? null) : null;
        $year = $this->years->setOpening($date ?? $data['from'], $data['cash'], $data['bank'], $date);

        return $this->ok($year, 'Opening balance saved.');
    }
}

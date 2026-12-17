<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Investor;
use Modules\Core\Services\InvestorService;

/** What a part-owner sees: only his own buildings and his own part of them. */
class InvestorPortalController
{
    public function __construct(private readonly InvestorService $investors) {}

    public function index(Request $request): Response
    {
        $investor = Investor::query()->where('user_id', $request->user()->id)->where('is_active', true)->first();

        return $this->render($request, $investor, true);
    }

    public function render(Request $request, ?Investor $investor, bool $portal): Response
    {
        $last = today()->subMonthNoOverflow();   // by default the last full month
        $year = $request->integer('year') ?: $last->year;
        $month = $request->has('month') ? (is_numeric($request->input('month')) ? max(1, min(12, $request->integer('month'))) : null) : $last->month;
        $statement = null;
        if ($investor) {
            [$from, $to] = $this->investors->period($year, $month);
            $statement = $this->investors->statement($investor, $from, $to);
        }

        return Inertia::render('Core/Investors/Statement', [
            'investor' => $investor?->only(['id', 'name', 'email']),
            'portal' => $portal,
            'filters' => ['year' => $year, 'month' => $month],
            'years' => range(today()->year - 4, today()->year),
            'statement' => $statement,
        ]);
    }
}
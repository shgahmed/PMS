<?php

namespace Modules\Core\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Core\Models\Investor;
use Modules\Core\Services\InvestorMailer;
use Modules\Core\Services\InvestorService;

/** Part-owners: who they are, which buildings they hold, and their statements. For the owner and general manager. */
class InvestorController
{
    public function __construct(private readonly InvestorService $investors, private readonly InvestorMailer $mailer) {}

    public function index(): Response
    {
        $rows = Investor::query()->with(['shares.building:id,name', 'user:id,name,email'])->orderBy('name')->get()->map(fn (Investor $i) => [
            'id' => $i->id, 'name' => $i->name, 'phone' => $i->phone, 'email' => $i->email, 'is_active' => $i->is_active,
            'login' => $i->user?->email,
            'shares' => $i->shares->map(fn ($s) => ['building' => $s->building?->name, 'percent' => (string) $s->share_percent])->sortBy('building')->values(),
        ]);

        return Inertia::render('Core/Investors/Index', ['investors' => $rows]);
    }

    public function create(): Response
    {
        return Inertia::render('Core/Investors/Form', ['investor' => null] + $this->formData(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $investor = Investor::create($data['investor']);
        $this->investors->saveShares($investor, $data['shares']);

        return redirect()->route('core.investors.index')->with('success', 'Investor saved.');
    }

    public function edit(Investor $investor): Response
    {
        return Inertia::render('Core/Investors/Form', [
            'investor' => $investor->only(['id', 'name', 'phone', 'email', 'user_id', 'email_statements', 'is_active', 'note']) + [
                'shares' => $investor->shares->map(fn ($s) => ['building_id' => $s->building_id, 'share_percent' => (string) $s->share_percent])->values(),
            ],
        ] + $this->formData($investor));
    }

    public function update(Request $request, Investor $investor): RedirectResponse
    {
        $data = $this->validated($request, $investor);
        $investor->update($data['investor']);
        $this->investors->saveShares($investor, $data['shares']);

        return redirect()->route('core.investors.index')->with('success', 'Investor updated.');
    }

    public function destroy(Investor $investor): RedirectResponse
    {
        $investor->delete();

        return redirect()->route('core.investors.index')->with('success', 'Investor deleted.');
    }

    public function statement(Request $request, Investor $investor): Response
    {
        return app(InvestorPortalController::class)->render($request, $investor, false);
    }

    /** Mail one month's statement now (again, when asked for). */
    public function mail(Request $request, Investor $investor): RedirectResponse
    {
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'month' => ['required', 'integer', 'between:1,12']]);
        $month = Carbon::create((int) $data['year'], (int) $data['month'], 1);

        $result = $this->mailer->send($investor, $month, true);
        $messages = [
            InvestorMailer::SENT => 'Statement sent to '.$investor->email.'.',
            InvestorMailer::NO_EMAIL => 'This investor has no e-mail address.',
            InvestorMailer::NOTHING => 'This investor holds no building, so there is nothing to send.',
            InvestorMailer::FAILED => 'The e-mail could not be sent. Check the mail settings.',
        ];

        return back()->with($result === InvestorMailer::SENT ? 'success' : 'error', $messages[$result] ?? $result);
    }

    /** @return array<string, mixed> */
    private function formData(?Investor $investor): array
    {
        $taken = Investor::query()->whereNotNull('user_id')->when($investor, fn ($q) => $q->where('id', '!=', $investor->id))->pluck('user_id');

        return [
            'buildings' => Building::query()->orderBy('name')->get(['id', 'name']),
            'users' => User::query()->role('investor')->whereNotIn('id', $taken)->orderBy('name')->get(['id', 'name', 'email']),
        ];
    }

    /** @return array{investor: array<string, mixed>, shares: list<array<string, mixed>>} */
    private function validated(Request $request, ?Investor $investor): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'user_id' => ['nullable', 'integer', 'exists:users,id', Rule::unique('core_investors', 'user_id')->ignore($investor?->id)],
            'email_statements' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:250'],
            'shares' => ['nullable', 'array', 'max:100'],
            'shares.*.building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'shares.*.share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        if (! empty($data['user_id']) && ! User::query()->whereKey($data['user_id'])->role('investor')->exists()) {
            throw ValidationException::withMessages(['user_id' => 'This login does not have the "investor" role.']);
        }

        $shares = $data['shares'] ?? [];
        unset($data['shares']);

        return ['investor' => $data, 'shares' => $shares];
    }
}
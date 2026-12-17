<?php

namespace Modules\Rental\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\Message;
use Modules\Core\Services\MessageService;
use Modules\Rental\Services\TenantNotifier;

class MessageController extends Controller
{
    use ScopesBuildings;

    public function __construct(private readonly MessageService $sms, private readonly TenantNotifier $notifier) {}

    public function index(Request $request): Response
    {
        $messages = Message::query()->visibleTo($request->user())
            ->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->input('event'), fn ($q, $e) => $q->where('event', $e))
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when(trim((string) $request->input('search')), fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('recipient_name', 'like', "%$s%")->orWhere('recipient_phone', 'like', "%$s%")->orWhere('body', 'like', "%$s%")))
            ->with('building:id,name')
            ->latest('id')->paginate(30)->withQueryString()
            ->through(fn (Message $m) => [
                'id' => $m->id, 'event' => $m->event, 'status' => $m->status, 'recipient_name' => $m->recipient_name,
                'recipient_phone' => $m->recipient_phone, 'body' => $m->body, 'error' => $m->error, 'provider' => $m->provider,
                'building' => $m->building?->name, 'at' => $m->created_at->format('Y-m-d H:i'),
            ]);

        return Inertia::render('Rental/Messages/Index', [
            'messages' => $messages,
            'filters' => $request->only(['status', 'event', 'building_id', 'search']),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'statuses' => Message::STATUSES,
            'events' => Message::query()->visibleTo($request->user())->distinct()->orderBy('event')->pluck('event'),
            'enabled' => $this->sms->enabled(),
            'driver' => config('cpms.sms.driver'),
            'canSend' => $request->user()->can('rental.messages.send'),
        ]);
    }

    public function compose(Request $request): Response
    {
        $building = $request->integer('building_id') ? $this->visibleBuildings($request)->find($request->integer('building_id')) : null;
        $who = $request->input('who') === 'dues' ? 'dues' : 'all';

        return Inertia::render('Rental/Messages/Compose', [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'building_id' => $building?->id,
            'who' => $who,
            'recipients' => $building ? $this->notifier->audience($building, $who)->map(fn ($t) => [
                'id' => $t->id, 'name' => $t->name, 'phone' => $t->phone, 'valid' => $this->sms->normalizePhone($t->phone) !== null, 'opted_out' => (bool) $t->sms_opt_out,
            ])->values() : [],
            'enabled' => $this->sms->enabled(),
        ]);
    }

    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'integer', 'exists:core_buildings,id'],
            'who' => ['required', Rule::in(['all', 'dues'])],
            'text' => ['required', 'string', 'max:480'],
        ]);
        $this->authorizeBuilding($request, (int) $data['building_id']);

        if (! $this->sms->enabled()) {
            throw ValidationException::withMessages(['text' => 'SMS is switched off. Set SMS_ENABLED=true in .env.']);
        }

        $r = $this->notifier->announce(Building::findOrFail($data['building_id']), $data['who'], $data['text'], $request->user());

        return redirect()->route('rental.messages.index')->with('success', "{$r['sent']} sent, {$r['failed']} failed, {$r['skipped']} skipped.");
    }

    public function retry(Request $request, Message $message): RedirectResponse
    {
        abort_unless($message->building_id !== null || Building::seesAll($request->user()), 403);
        if ($message->building_id !== null) {
            $this->authorizeBuilding($request, $message->building_id);
        }

        $result = $this->sms->retry($message);

        return back()->with($result->status === 'sent' ? 'success' : 'error', $result->status === 'sent' ? 'Message sent.' : 'Could not send it again.');
    }
}

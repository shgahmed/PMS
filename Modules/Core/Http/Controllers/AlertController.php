<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** A person's own alerts (late tasks, overdue bills, stale complaints ...). */
class AlertController
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $unreadOnly = $request->boolean('unread');

        $alerts = $user->notifications()->when($unreadOnly, fn ($q) => $q->whereNull('read_at'))
            ->latest()->paginate(20)->withQueryString()
            ->through(fn ($n) => [
                'id' => $n->id, 'kind' => $n->data['kind'] ?? 'unknown', 'level' => $n->data['level'] ?? 'warn',
                'params' => $n->data['params'] ?? [], 'url' => $n->data['url'] ?? null,
                'read' => $n->read_at !== null, 'at' => $n->created_at->toDateTimeString(),
            ]);

        return Inertia::render('Core/Alerts/Index', [
            'alerts' => $alerts,
            'unread' => $user->unreadNotifications()->count(),
            'filters' => ['unread' => $unreadOnly],
        ]);
    }

    /** Mark one as read and go to what it is about. */
    public function open(Request $request, string $id): RedirectResponse
    {
        $n = $request->user()->notifications()->whereKey($id)->firstOrFail();
        $n->markAsRead();

        $url = $n->data['url'] ?? null;

        return $url && str_starts_with($url, url('/')) ? redirect($url) : redirect()->route('core.alerts.index');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('success', 'All alerts marked as read.');
    }
}

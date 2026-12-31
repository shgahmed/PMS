<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Models\Notice;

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
            'preview' => $this->noticePreview($request),
        ]);
    }

    /** Mark one as read. A notice stays on this page and opens as a preview. */
    public function open(Request $request, string $id): RedirectResponse
    {
        $n = $request->user()->notifications()->whereKey($id)->firstOrFail();
        $n->markAsRead();

        if (($n->data['kind'] ?? '') === 'notice_posted') {
            return redirect()->route('core.alerts.index', ['preview' => $n->id]);
        }

        $target = $this->internalPath($n->data['url'] ?? null);

        // Pay requests sent before "Make payment" existed still point at the bill PDF.
        if (($n->data['kind'] ?? '') === 'bill_pay' && preg_match('#^/rental/bills/(\d+)/pdf$#', (string) $target, $m)
            && \Modules\Rental\Support\CustomerAccess::canMakePayment($request->user())) {
            $target = '/rental/payments/make?bill_id='.$m[1];
        }

        return $target ? redirect($target) : redirect()->route('core.alerts.index');
    }

    /**
     * Alerts store either a path or a full URL. Host and port can differ from the
     * page the person is on (localhost vs 127.0.0.1, or an old APP_URL), so only
     * the path is followed, and only when it stays inside this app.
     */
    private function internalPath(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        $parts = parse_url($url);
        $path = $parts['path'] ?? null;
        if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        $host = $parts['host'] ?? null;
        if (is_string($host) && ! $this->sameAppHost($host)) {
            return null;
        }

        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function sameAppHost(string $host): bool
    {
        $known = array_filter([
            request()->getHost(),
            parse_url((string) config('app.url'), PHP_URL_HOST),
            'localhost',
            '127.0.0.1',
            '::1',
        ]);

        foreach ($known as $allowed) {
            if (strcasecmp($host, (string) $allowed) === 0) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function noticePreview(Request $request): ?array
    {
        $id = $request->string('preview')->toString();
        if ($id === '') {
            return null;
        }

        $alert = $request->user()->notifications()->whereKey($id)->first();
        if (! $alert || ($alert->data['kind'] ?? '') !== 'notice_posted') {
            return null;
        }

        $noticeId = (int) ($alert->data['params']['notice_id'] ?? 0);
        if ($noticeId < 1 && preg_match('/^notice_posted:(\d+)$/', (string) ($alert->data['key'] ?? ''), $m)) {
            $noticeId = (int) $m[1];
        }

        $notice = $noticeId > 0
            ? Notice::query()->visibleTo($request->user())->with(['building:id,name', 'creator:id,name'])->find($noticeId)
            : null;

        if (! $notice) {
            return ['missing' => true, 'title' => (string) ($alert->data['params']['title'] ?? '')];
        }

        return [
            'missing' => false,
            'title' => $notice->title,
            'body' => $notice->body,
            'building' => $notice->building?->name,
            'starts_on' => $notice->starts_on->toDateString(),
            'ends_on' => $notice->ends_on?->toDateString(),
            'is_pinned' => $notice->is_pinned,
            'by' => $notice->creator?->name,
        ];
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('success', 'All alerts marked as read.');
    }
}

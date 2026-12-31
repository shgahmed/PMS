<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Middleware;
use Modules\Core\Services\AccessService;
use Modules\Core\Services\ApprovalService;
use Modules\Core\Support\CompanyPad;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user('web');   // never the tenant guard: portal pages have no staff user
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'companyPad' => function () {
                $pad = app(CompanyPad::class)->profile();
                unset($pad['logo_path']);

                return $pad;
            },
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar' => $user->avatar,
                    'email_verified_at' => $user->email_verified_at,
                ] : null,
                'roles' => fn () => $user ? $user->getRoleNames()->values() : [],
                'permissions' => fn () => $this->permissionsFor($user),
                'deniedPermissions' => fn () => $user && method_exists($user, 'permissionOverrides')
                    ? $user->permissionOverrides->where('effect', 'deny')->pluck('permission')->values()
                    : [],
                'approvalPerson' => fn () => $user
                    ? in_array((int) $user->id, app(ApprovalService::class)->allApprovalPersonIds(), true)
                    : false,
            ],
            'alertsUnread' => fn () => $user ? $user->unreadNotifications()->count() : 0,
            // set only on the tenant portal pages
            'portalTenant' => fn () => ($t = Auth::guard('tenant')->user()) ? ['id' => $t->id, 'name' => $t->name] : null,
            'portalAlerts' => function () {
                $t = Auth::guard('tenant')->user();
                if (! $t) {
                    return [];
                }

                return $t->unreadNotifications()->latest()->limit(5)->get()
                    ->filter(fn ($n) => ($n->data['kind'] ?? '') === 'complaint_closed')
                    ->map(fn ($n) => [
                        'id' => $n->id,
                        'ticket' => $n->data['params']['ticket'] ?? '',
                        'title' => $n->data['params']['title'] ?? '',
                    ])->values();
            },
            'modules' => array_keys(array_filter(['core' => true, ...config('cpms.modules', [])])),
            'locale' => app()->getLocale(),
            'locales' => config('cpms.locales'),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'created_department' => fn () => $request->session()->get('created_department'),
                'created_type' => fn () => $request->session()->get('created_type'),
                'created_vendor' => fn () => $request->session()->get('created_vendor'),
            ],
        ]);
    }

    /** @return list<string> */
    private function permissionsFor($user): array
    {
        if (! $user) {
            return [];
        }

        return app(AccessService::class)->effective($user);
    }
}

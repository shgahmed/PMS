<?php

namespace Modules\Rental\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Services\PortalOtpService;

class PortalAuthController extends Controller
{
    public function __construct(private readonly PortalOtpService $otp) {}

    public function create(Request $request): Response|RedirectResponse
    {
        if (Auth::guard('tenant')->check()) {
            return redirect()->route('portal.home');
        }

        return Inertia::render('Portal/Login', [
            'phone' => $request->session()->get('portal_phone'),
            'resendSeconds' => (int) config('cpms.portal.otp_resend_seconds', 60),
        ]);
    }

    /** Step 1: "text me a code". */
    public function sendCode(Request $request): RedirectResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:30']]);

        $result = $this->otp->request($data['phone'], $request->ip());
        if ($result === 'invalid') {
            throw ValidationException::withMessages(['phone' => 'Enter a valid mobile number, e.g. 01712345678.']);
        }
        if ($result === 'wait') {
            throw ValidationException::withMessages(['phone' => 'A code was sent a moment ago. Please wait a minute before asking for another.']);
        }

        $request->session()->put('portal_phone', $data['phone']);

        return redirect()->route('portal.login')->with('success', 'If this number is registered with us, a code has been sent.');
    }

    /** Step 2: the code. */
    public function verify(Request $request): RedirectResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:30'], 'code' => ['required', 'string', 'max:10']]);

        $tenant = $this->otp->verify($data['phone'], $data['code']);
        if (! $tenant) {
            throw ValidationException::withMessages(['code' => 'The code is wrong or has expired.']);
        }

        Auth::guard('tenant')->login($tenant);
        $request->session()->regenerate();
        $request->session()->forget('portal_phone');
        $tenant->forceFill(['portal_last_login_at' => now()])->saveQuietly();

        return redirect()->intended(route('portal.home'));
    }

    /** "Not my number" - go back to step 1. */
    public function reset(Request $request): RedirectResponse
    {
        $request->session()->forget('portal_phone');

        return redirect()->route('portal.login');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('tenant')->logout();
        $request->session()->regenerateToken();

        return redirect()->route('portal.login');
    }
}

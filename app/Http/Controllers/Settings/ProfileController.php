<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information (and optional profile picture).
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->fill($request->safe()->only(['name', 'email']));

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($request->boolean('remove_avatar')) {
            $this->clearAvatar($user);
        } elseif ($request->hasFile('avatar')) {
            $this->storeAvatar($user, $request->file('avatar'));
        }

        return to_route('profile.edit')->with('success', 'Profile updated.');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    private function storeAvatar(User $user, UploadedFile $file): void
    {
        $this->clearAvatar($user);
        $user->forceFill([
            'avatar_path' => $file->store('avatars', 'public'),
        ])->save();
    }

    private function clearAvatar(User $user): void
    {
        if (! $user->avatar_path) {
            return;
        }

        Storage::disk('public')->delete($user->avatar_path);
        Storage::disk('local')->delete($user->avatar_path);
        $user->forceFill(['avatar_path' => null])->save();
    }
}

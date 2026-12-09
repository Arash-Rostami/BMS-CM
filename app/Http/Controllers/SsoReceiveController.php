<?php

namespace App\Http\Controllers;

use App\Filament\Resources\Master\UserResource\Enums\UserStatus;
use App\Models\User;
use App\Services\SsoTokenService;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SsoReceiveController extends Controller
{
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $user = $this->resolve($request);

        if (is_string($user)) {
            Log::warning('sso receive denied', ['reason' => $user]);

            return response()->view('sso.denied', [], 403);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect($this->target($request->input('next')));
    }

    private function resolve(Request $request): User|string
    {
        $assertion = $request->input('assertion');

        $origins = (array) config('sso.origins');

        if (! config('sso.issuer') || ! config('sso.audience') || ! config('sso.public_keys') || $origins === []) {
            return 'disabled';
        }

        if (! in_array($request->headers->get('Origin'), $origins, true)) {
            return 'origin';
        }

        if (! is_string($assertion)) {
            return 'missing_assertion';
        }

        $claims = SsoTokenService::verify($assertion, config('sso.public_keys'), config('sso.issuer'), config('sso.audience'));

        if ($claims === null) {
            return 'invalid_token';
        }

        if (! is_string($claims['jti'] ?? null) || $claims['jti'] === '' || ! Cache::add('sso-jti:'.$claims['jti'], 1, 150)) {
            return 'replay';
        }

        if (! is_string($claims['email'] ?? null) || trim($claims['email']) === '') {
            return 'no_email';
        }

        $needle = mb_strtolower(trim($claims['email']));
        $users = User::whereRaw('lower(trim('.config('sso.email_column').')) = ?', [$needle])->limit(2)->get();

        if ($users->count() !== 1) {
            return 'user_match';
        }

        $user = $users->first();

        if (mb_strtolower(trim((string) $user->{config('sso.email_column')})) !== $needle) {
            return 'user_match';
        }

        if ($user->status === UserStatus::INACTIVE->value || ! $user->canAccessPanel(Filament::getPanel('dashboard'))) {
            return 'user_blocked';
        }

        return $user;
    }

    private function target(mixed $next): string
    {
        $safe = is_string($next)
            && preg_match('#^/(?!/)#', $next)
            && ! preg_match('#\\\\|\.\.|://|^/[a-z][a-z0-9+.-]*:|[\x00-\x1F]#i', $next);

        return $safe ? $next : '/dashboard';
    }
}

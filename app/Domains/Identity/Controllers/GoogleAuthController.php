<?php

declare(strict_types=1);

namespace App\Domains\Identity\Controllers;

use App\Domains\Billing\Services\SystemMailerService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class GoogleAuthController extends Controller
{
    public function redirect(): RedirectResponse|JsonResponse
    {
        $clientId = $this->getSetting('oauth.google_client_id', (string) env('GOOGLE_CLIENT_ID', ''));
        if ($clientId === '') {
            return redirect('/#hams_oauth_error=' . urlencode('Google Sign-In is not configured yet. Ask the Super Admin to enter Google OAuth Client ID & Secret.'));
        }

        $redirectUri = rtrim((string) config('app.url', url('/')), '/') . '/api/v1/auth/google/callback';
        $state = Str::random(32);

        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'online',
            'prompt' => 'select_account',
            'state' => $state,
        ]);

        return redirect('https://accounts.google.com/o/oauth2/v2/auth?' . $query);
    }

    public function callback(Request $request): RedirectResponse
    {
        $code = (string) $request->query('code', '');
        if ($code === '') {
            return redirect('/#hams_oauth_error=' . urlencode('Google sign-in was cancelled or failed.'));
        }

        $clientId = $this->getSetting('oauth.google_client_id', (string) env('GOOGLE_CLIENT_ID', ''));
        $clientSecret = $this->getSetting('oauth.google_client_secret', (string) env('GOOGLE_CLIENT_SECRET', ''));
        $redirectUri = rtrim((string) config('app.url', url('/')), '/') . '/api/v1/auth/google/callback';

        if ($clientId === '' || $clientSecret === '') {
            return redirect('/#hams_oauth_error=' . urlencode('Google OAuth credentials are incomplete.'));
        }

        $tokenResp = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ]);

        if (!$tokenResp->successful() || empty($tokenResp->json('access_token'))) {
            return redirect('/#hams_oauth_error=' . urlencode('Failed to exchange Google authorization code.'));
        }

        $userInfoResp = Http::withToken((string) $tokenResp->json('access_token'))
            ->timeout(20)
            ->get('https://www.googleapis.com/oauth2/v3/userinfo');

        if (!$userInfoResp->successful() || empty($userInfoResp->json('email'))) {
            return redirect('/#hams_oauth_error=' . urlencode('Unable to retrieve Google account email.'));
        }

        $email = strtolower(trim((string) $userInfoResp->json('email')));
        $name = trim((string) ($userInfoResp->json('name') ?: explode('@', $email)[0]));

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $mode = config('hams.deployment_mode', 'standalone');
            if ($mode === 'standalone') {
                $tenant = Tenant::query()->where('mode', 'standalone')->firstOrFail();
            } else {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)) . '-' . random_int(1000, 9999);
                $tenant = Tenant::query()->create([
                    'slug' => $slug,
                    'name' => $name,
                    'mode' => 'saas',
                    'status' => 'active',
                    'db_tier' => 'shared',
                    'db_connection_key' => 'shared',
                ]);
            }

            $user = User::query()->create([
                'primary_tenant_id' => $tenant->id,
                'name' => $name,
                'email' => $email,
                'password' => Str::random(32),
                'email_verified_at' => now(),
                'is_active' => true,
            ]);

            $mailer = app(SystemMailerService::class);
            $mailer->sendWelcomeEmail($user->email, $user->name);
            $mailer->sendSubscriptionEncouragementEmail($user->email, $user->name);
        } elseif (!$user->is_active) {
            return redirect('/#hams_oauth_error=' . urlencode('This account is disabled.'));
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $token = $user->createToken('hams-google-oauth')->plainTextToken;

        return redirect('/#hams_oauth_token=' . urlencode($token));
    }

    public function getAdminOauthSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $rows = DB::table('system_settings')
            ->whereIn('setting_key', ['oauth.google_client_id', 'oauth.google_client_secret'])
            ->get()
            ->keyBy('setting_key');

        return response()->json([
            'data' => [
                'google_client_id' => $rows->get('oauth.google_client_id')->setting_value ?? '',
                'google_client_secret_configured' => $rows->has('oauth.google_client_secret') && !empty($rows->get('oauth.google_client_secret')->setting_value),
                'callback_url' => rtrim((string) config('app.url', url('/')), '/') . '/api/v1/auth/google/callback',
            ],
        ]);
    }

    public function saveAdminOauthSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $v = $request->validate([
            'google_client_id' => ['required', 'string', 'max:255'],
            'google_client_secret' => ['nullable', 'string', 'max:255'],
        ]);

        DB::table('system_settings')->updateOrInsert(
            ['setting_key' => 'oauth.google_client_id'],
            ['setting_value' => trim($v['google_client_id']), 'is_encrypted' => false, 'updated_at' => now(), 'created_at' => now()]
        );

        if (!empty($v['google_client_secret']) && trim((string) $v['google_client_secret']) !== '') {
            DB::table('system_settings')->updateOrInsert(
                ['setting_key' => 'oauth.google_client_secret'],
                ['setting_value' => Crypt::encryptString(trim((string) $v['google_client_secret'])), 'is_encrypted' => true, 'updated_at' => now(), 'created_at' => now()]
            );
        }

        return response()->json(['message' => 'Google OAuth credentials saved securely (Client Secret AES-256 encrypted).']);
    }

    private function getSetting(string $key, string $fallback = ''): string
    {
        $row = DB::table('system_settings')->where('setting_key', $key)->first();
        if (!$row || empty($row->setting_value)) {
            return $fallback;
        }

        return $row->is_encrypted ? Crypt::decryptString($row->setting_value) : (string) $row->setting_value;
    }
}

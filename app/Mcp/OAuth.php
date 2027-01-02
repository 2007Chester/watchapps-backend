<?php

namespace App\Mcp;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

final class OAuth
{
    public const ISSUER = 'https://api.watchapps.ru';

    public const URL = self::ISSUER.'/mcp';

    public const DEV = 'https://dev.watchapps.ru';

    public const SCOPES = ['watchfaces.read', 'drafts.write', 'reviews.read', 'reviews.write'];

    public const CALLBACK = 'https://chatgpt.com/connector_platform_oauth_redirect';

    private const GRANTS = ['authorization_code', 'refresh_token'];

    private const LIFETIME = 2592000;

    public function resource()
    {
        return response()->json(['resource' => self::URL, 'authorization_servers' => [self::ISSUER],
            'scopes_supported' => self::SCOPES, 'bearer_methods_supported' => ['header']]);
    }

    public function metadata()
    {
        return response()->json(['issuer' => self::ISSUER, 'authorization_endpoint' => self::DEV.'/api/mcp/authorize',
            'token_endpoint' => self::ISSUER.'/oauth/token', 'registration_endpoint' => self::ISSUER.'/oauth/register',
            'authorization_response_iss_parameter_supported' => true, 'grant_types_supported' => self::GRANTS,
            'response_types_supported' => ['code'], 'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => self::SCOPES, 'code_challenge_methods_supported' => ['S256']]);
    }

    private function error(string $name)
    {
        return response()->json(['error' => $name], 400, ['Cache-Control' => 'no-store']);
    }

    private static function allowedRedirect(string $uri): bool
    {
        if ($uri === self::CALLBACK) {
            return true;
        }

        return preg_match('~^http://127[.]0[.]0[.]1:([1-9][0-9]{3,4})/callback$~D', $uri, $port) === 1
            && (int) $port[1] >= 1024 && (int) $port[1] <= 65535;
    }

    private function client(string $id, string $redirect): string
    {
        // Preserve existing ChatGPT registrations. Native clients bind their exact loopback URI.
        $data = $redirect === self::CALLBACK ? 'watchapps-chatgpt:'.$id : 'watchapps-native:'.$id.':'.$redirect;

        return $id.'.'.hash_hmac('sha256', $data, config('app.key'));
    }

    public function register(Request $r)
    {
        $uris = $r->input('redirect_uris');
        if (! is_array($uris) || ! array_is_list($uris) || count($uris) !== 1 || ! is_string($uris[0]) || ! self::allowedRedirect($uris[0])) {
            return $this->error('invalid_redirect_uri');
        }
        $redirect = $uris[0];
        if ($r->input('token_endpoint_auth_method', 'none') !== 'none') {
            return $this->error('invalid_client_metadata');
        }

        return response()->json(['client_id' => $this->client(bin2hex(random_bytes(16)), $redirect),
            'redirect_uris' => [$redirect], 'grant_types' => self::GRANTS, 'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none', 'client_name' => $redirect === self::CALLBACK ? 'ChatGPT' : 'Desktop MCP'], 201, ['Cache-Control' => 'no-store']);
    }

    private static function key(string $kind, string $id): string
    {
        return 'mcp:'.$kind.':'.hash('sha256', $id);
    }

    private static function issue(string $kind, array $data, int $ttl): string
    {
        $id = bin2hex(random_bytes(32));
        Cache::put(self::key($kind, $id), $data, $ttl);

        return $id;
    }

    private function consume(string $kind, string $id): ?array
    {
        $key = self::key($kind, $id);

        return Cache::lock($key.':lock', 10)->get(fn () => Cache::pull($key)) ?: null;
    }

    public function authorize(Request $r)
    {
        $a = $r->query();
        foreach (['client_id', 'redirect_uri', 'state', 'code_challenge', 'resource'] as $k) {
            if (! is_string($a[$k] ?? null) || $a[$k] === '' || strlen($a[$k]) > 2048) {
                return $this->error('invalid_request');
            }
        }
        $id = substr($a['client_id'], 0, 32);
        if (! self::allowedRedirect($a['redirect_uri']) || ! hash_equals($this->client($id, $a['redirect_uri']), $a['client_id']) ||
            $a['resource'] !== self::URL || ($a['response_type'] ?? null) !== 'code' ||
            ($a['code_challenge_method'] ?? null) !== 'S256' || ! preg_match('/^[\w-]{43}$/D', $a['code_challenge'])) {
            return $this->error('invalid_request');
        }
        $scope = $a['scope'] ?? implode(' ', self::SCOPES);
        if (! is_string($scope) || array_diff(explode(' ', $scope), self::SCOPES)) {
            return $this->error('invalid_scope');
        }
        $pending = self::issue('pending', ['client' => $a['client_id'], 'redirect' => $a['redirect_uri'], 'aud' => $a['resource'], 'state' => $a['state'],
            'challenge' => $a['code_challenge'], 'scope' => $scope], 600);

        return $this->page($pending, $scope, $a['redirect_uri'] !== self::CALLBACK);
    }

    public function page(string $pending = '', string $scope = '', bool $desktop = false)
    {
        $nonce = bin2hex(random_bytes(16));

        return response(view('mcp.access', compact('nonce', 'pending', 'scope', 'desktop')), 200, [
            'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        ]);
    }

    public static function eligible(?User $u): bool
    {
        return $u && $u->email_verified_at && $u->onboarding_completed
            && $u->developer_request_status === 'approved' && $u->developer_verified_by_admin
            && ! $u->banned_at && ! $u->developer_banned_at && $u->hasAnyRole(['developer']);
    }

    public function decision(Request $r)
    {
        $u = $r->user();
        abort_unless($r->isJson() && $r->bearerToken() && $r->header('Origin') === self::DEV, 403);
        $action = $r->input('action');
        $epoch = 'mcp:epoch:'.$u->id;
        if ($action === 'revoke') {
            Cache::forget($epoch);

            return response()->json(['revoked' => true]);
        }
        if (! self::eligible($u)) {
            return response()->json(['error' => 'developer_not_approved'], 403, ['Cache-Control' => 'no-store']);
        }
        if ($action === 'download') {
            $disk = Storage::disk('local');
            $file = 'mcp/watch-apps.zip';
            if (! $disk->exists($file)) {
                return response()->json(['error' => 'package_unavailable'], 503, ['Cache-Control' => 'no-store']);
            }

            return $disk->download($file, 'watch-apps.zip', [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        if ($action === 'account') {
            return response()->json(['account' => $u->email], 200, ['Cache-Control' => 'no-store']);
        }
        if (! in_array($action, ['approve', 'read', 'deny'], true) || ! is_string($r->input('pending'))) {
            return $this->error('invalid_request');
        }
        $p = $this->consume('pending', $r->input('pending'));
        if (! $p) {
            return $this->error('invalid_request');
        }
        $params = ['state' => $p['state'], 'iss' => self::ISSUER];
        if ($action === 'deny') {
            $params['error'] = 'access_denied';
        } else {
            if ($action === 'read') {
                $read = array_intersect(['watchfaces.read', 'reviews.read'], explode(' ', $p['scope']));
                if (! $read) {
                    return $this->error('invalid_scope');
                }
                $p['scope'] = implode(' ', $read);
            }
            Cache::add($epoch, bin2hex(random_bytes(16)));
            $p['epoch'] = Cache::get($epoch);
            $p['uid'] = $u->id;
            $p['expires'] = time() + self::LIFETIME;
            unset($p['state']);
            $params['code'] = self::issue('code', $p, 120);
        }

        return response()->json(['redirect' => ($p['redirect'] ?? self::CALLBACK).'?'.http_build_query($params)], 200, ['Cache-Control' => 'no-store']);
    }

    public static function owner(?array $grant): ?User
    {
        if (! $grant || $grant['aud'] !== self::URL || $grant['expires'] <= time() || empty($grant['epoch']) ||
            Cache::get('mcp:epoch:'.$grant['uid']) !== $grant['epoch']) {
            return null;
        }
        $u = User::find($grant['uid']);

        if (! self::eligible($u)) {
            Cache::forget('mcp:epoch:'.$grant['uid']);

            return null;
        }

        return $u;
    }

    public static function access(Request $r): ?array
    {
        $token = $r->bearerToken();

        return $token ? Cache::get(self::key('access', $token)) : null;
    }

    public function token(Request $r)
    {
        $type = $r->input('grant_type');
        if (! in_array($type, self::GRANTS, true)) {
            return $this->error('unsupported_grant_type');
        }
        $kind = $type === 'authorization_code' ? 'code' : 'refresh_token';
        $id = $r->input($kind);
        if (! is_string($id) || $r->input('resource', self::URL) !== self::URL || $r->query()) {
            return $this->error('invalid_request');
        }
        $p = $this->consume($kind, $id);
        if (! self::owner($p) || $r->input('client_id') !== $p['client']) {
            return $this->error('invalid_grant');
        }
        if ($kind === 'code') {
            $v = $r->input('code_verifier');
            if ($r->input('redirect_uri') !== ($p['redirect'] ?? self::CALLBACK) || ! is_string($v) || ! preg_match('/^[a-zA-Z0-9._~-]{43,128}$/D', $v)
                || ! hash_equals($p['challenge'], rtrim(strtr(base64_encode(hash('sha256', $v, true)), '+/', '-_'), '='))) {
                return $this->error('invalid_grant');
            }
            unset($p['challenge']);
        }
        $ttl = $p['expires'] - time();

        return response()->json(['token_type' => 'Bearer', 'expires_in' => min(1800, $ttl), 'scope' => $p['scope'],
            'access_token' => self::issue('access', $p, min(1800, $ttl)),
            'refresh_token' => self::issue('refresh_token', $p, $ttl)], 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}

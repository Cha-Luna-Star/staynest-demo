<?php
use Firebase\JWT\JWT;
use Firebase\JWT\JWK;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function actor(array $allowed): object
{
    $token = request()->bearerToken();
    abort_unless($token, 401);
    try {
        $keys = Http::timeout(4)->get('http://keycloak:8080/realms/staynest/protocol/openid-connect/certs')->throw()->json();
        $claims = JWT::decode($token, JWK::parseKeySet($keys, 'RS256'));
    } catch (Throwable) {
        abort(401);
    }
    abort_unless(($claims->iss ?? null) === 'http://localhost:8080/realms/staynest'
        && in_array('staynest-api', (array) ($claims->aud ?? []), true)
        && isset($claims->sub, $claims->exp), 401);
    abort_unless(array_intersect($claims->realm_access->roles ?? [], $allowed), 403);
    return $claims;
}

function internalOnly(): void
{
    abort_unless(hash_equals(getenv('INTERNAL_KEY'), request()->header('X-Internal-Key', '')), 403);
}

function serviceCall(string $service, string $path, ?array $body = null): mixed
{
    $client = Http::acceptJson()->timeout(6)->withHeader('X-Internal-Key', getenv('INTERNAL_KEY'));
    $url = "http://$service:8000/internal/$path";
    $response = $body === null ? $client->get($url) : $client->post($url, $body);
    abort_unless($response->successful(), $response->status(), $response->json('message') ?? 'Service request failed');
    return $response->json();
}

function queueDomainEvent(string $type, string $correlation, array $data): void
{
    $id = (string) Str::uuid();
    DB::table('outbox')->insert(['id' => $id, 'body' => json_encode([
        'id' => $id, 'type' => $type, 'version' => 1, 'correlation_id' => $correlation,
        'occurred_at' => gmdate('c'), 'data' => $data,
    ], JSON_THROW_ON_ERROR)]);
}

function integrationLog(array $event, string $message): void
{
    DB::table('integration_logs')->insert([
        'id' => $event['id'], 'correlation_id' => $event['correlation_id'], 'message' => $message,
    ]);
}

function expireHolds(): void
{
    $ids = DB::table('holds')->where('status', 'pending')->whereRaw('expires_at <= UTC_TIMESTAMP()')->limit(100)->pluck('id');
    foreach ($ids as $id) {
        DB::transaction(function () use ($id): void {
            $hold = DB::table('holds')->where('id', $id)->lockForUpdate()->first();
            if ($hold->status === 'pending' && strtotime($hold->expires_at) <= time()) {
                DB::table('holds')->where('id', $id)->update(['status' => 'expired']);
                queueDomainEvent('inventory.updated', $id, ['room_id' => $hold->room_id, 'status' => 'expired']);
            }
        }, 3);
    }
}

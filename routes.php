<?php
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/common.php';

Route::get('/internal/inspect', function () {
    internalOnly();
    $table = match (getenv('SERVICE')) {
        'booking' => 'bookings', 'inventory' => 'holds', 'payment' => 'payments', default => 'integration_logs',
    };
    return ['records' => DB::table($table)->limit(100)->get(),
        'logs' => DB::table('integration_logs')->latest('created_at')->limit(50)->get()];
});

switch (getenv('SERVICE')) {
    case 'booking':
        Route::get('/', fn () => response()->file(__DIR__.'/public/demo.html'));
        Route::post('/api/bookings', function () {
            $user = actor(['Guest', 'Admin']);
            $input = request()->validate([
                'room_id' => 'required|uuid', 'request_id' => 'required|uuid',
                'arrival' => 'required|date_format:Y-m-d|after_or_equal:today',
                'departure' => 'required|date_format:Y-m-d|after:arrival',
            ]);
            abort_if((strtotime($input['departure']) - strtotime($input['arrival'])) > 30 * 86400, 422, 'Maximum stay is 30 nights.');
            $id = Ramsey\Uuid\Uuid::uuid5('52bda9cb-a382-4bec-bb56-eb560e37effd', $user->sub.':'.$input['request_id'])->toString();
            $hold = serviceCall('inventory', 'hold', $input + ['id' => $id]);
            $inserted = DB::table('bookings')->insertOrIgnore($input + [
                'id' => $id, 'owner' => $user->sub, 'status' => $hold['status'],
                'amount' => $hold['amount'], 'expires_at' => $hold['expires_at'],
            ]);
            return response()->json(DB::table('bookings')->find($id), $inserted ? 201 : 200);
        });
        Route::get('/api/bookings/{id}', function ($id) {
            $user = actor(['Guest', 'Admin']);
            $booking = DB::table('bookings')->find($id);
            abort_unless($booking && ($booking->owner === $user->sub || in_array('Admin', $user->realm_access->roles)), 404);
            return response()->json($booking);
        });
        Route::post('/api/bookings/{id}/cancel', function ($id) {
            $user = actor(['Guest', 'Admin']);
            $booking = DB::table('bookings')->find($id);
            abort_unless($booking && ($booking->owner === $user->sub || in_array('Admin', $user->realm_access->roles)), 404);
            serviceCall('inventory', "transition/$id", ['status' => 'cancelled']);
            DB::table('bookings')->where('id', $id)->where('status', 'pending')->update(['status' => 'cancelled']);
            return response()->json(DB::table('bookings')->find($id));
        });
        Route::get('/internal/booking/{id}', function ($id) {
            internalOnly();
            $booking = DB::table('bookings')->find($id);
            abort_unless($booking, 404);
            return response()->json($booking);
        });
        Route::get('/api/admin', function () {
            actor(['Admin']);
            $result = [];
            foreach (['booking', 'inventory', 'payment', 'notification', 'channel'] as $service) {
                $result[$service] = serviceCall($service, 'inspect');
            }
            return $result;
        });
        break;

    case 'inventory':
        Route::get('/api/rooms', function () {
            actor(['Guest', 'Host', 'Admin']);
            $dates = request()->validate(['arrival' => 'required|date_format:Y-m-d', 'departure' => 'required|date_format:Y-m-d|after:arrival']);
            $cache = new Predis\Client('tcp://redis:6379?timeout=1');
            try {
                $rooms = json_decode($cache->get('room-catalog') ?? 'null');
                if ($rooms === null) {
                    $rooms = DB::table('rooms')->orderBy('property')->get()->all();
                    $cache->setex('room-catalog', 30, json_encode($rooms));
                }
            } catch (Predis\Connection\ConnectionException) {
                $rooms = DB::table('rooms')->orderBy('property')->get()->all();
            }
            $unavailable = overlapping($dates)->pluck('room_id')->all();
            foreach ($rooms as $room) {
                $room->available = !in_array($room->id, $unavailable, true);
            }
            return $rooms;
        });
        Route::post('/internal/hold', function () {
            internalOnly();
            $input = request()->only('id', 'room_id', 'arrival', 'departure');
            return DB::transaction(function () use ($input) {
                $room = DB::table('rooms')->where('id', $input['room_id'])->lockForUpdate()->first();
                abort_unless($room, 404);
                $existing = DB::table('holds')->find($input['id']);
                if ($existing) {
                    abort_if($existing->room_id !== $input['room_id'] || $existing->arrival !== $input['arrival']
                        || $existing->departure !== $input['departure'], 409, 'Request ID already used with different details.');
                    return response()->json($existing);
                }
                abort_if(overlapping($input)->where('room_id', $room->id)->exists(), 409, 'Room unavailable.');
                $nights = (int) ((strtotime($input['departure']) - strtotime($input['arrival'])) / 86400);
                $hold = $input + ['status' => 'pending', 'expires_at' => gmdate('Y-m-d H:i:s', time() + (int) getenv('HOLD_SECONDS')),
                    'amount' => bcmul((string) $room->nightly, (string) $nights, 2)];
                DB::table('holds')->insert($hold);
                queueDomainEvent('inventory.updated', $hold['id'], ['room_id' => $room->id, 'status' => 'pending']);
                return $hold;
            }, 3);
        });
        Route::post('/internal/transition/{id}', function ($id) {
            internalOnly();
            $target = request()->input('status');
            abort_unless(in_array($target, ['confirmed', 'cancelled'], true), 422);
            return DB::transaction(function () use ($id, $target) {
                $hold = DB::table('holds')->where('id', $id)->lockForUpdate()->first();
                abort_unless($hold, 404);
                if ($hold->status === 'pending' && strtotime($hold->expires_at) > time()) {
                    DB::table('holds')->where('id', $id)->update(['status' => $target]);
                    queueDomainEvent('inventory.updated', $id, ['room_id' => $hold->room_id, 'status' => $target]);
                    $hold->status = $target;
                }
                abort_unless($target === 'confirmed' || $hold->status === 'cancelled', 409, 'Hold can no longer be cancelled.');
                return response()->json($hold);
            }, 3);
        });
        break;

    case 'payment':
        require __DIR__.'/payments.php';
        break;
}

function overlapping(array $dates): mixed
{
    return DB::table('holds')->where('arrival', '<', $dates['departure'])->where('departure', '>', $dates['arrival'])
        ->where(function ($active): void {
            $active->where('status', 'confirmed')->orWhere(function ($pending): void {
                $pending->where('status', 'pending')->whereRaw('expires_at > UTC_TIMESTAMP()');
            });
        });
}

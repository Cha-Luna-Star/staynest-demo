<?php
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

function paymentBooking(string $bookingId): array
{
    $user = actor(['Guest', 'Admin']);
    $booking = serviceCall('booking', "booking/$bookingId");
    abort_unless($booking['owner'] === $user->sub || in_array('Admin', $user->realm_access->roles), 404);
    return $booking;
}

function processWebhook(string $body, string $signature): object
{
    abort_unless(hash_equals(hash_hmac('sha256', $body, getenv('WEBHOOK_SECRET')), $signature), 401, 'Invalid signature.');
    $payload = json_decode($body, true);
    abort_unless(is_array($payload), 422, "Expected a webhook object.");
    $data = Validator::make($payload, [
        'id' => 'required|uuid', 'payment_id' => 'required|uuid', 'status' => 'required|in:succeeded,failed',
    ])->validate();
    return DB::transaction(function () use ($data) {
        $payment = DB::table('payments')->where('id', $data['payment_id'])->lockForUpdate()->first();
        abort_unless($payment, 404);
        if ($payment->status === 'pending' && DB::table('webhooks')->insertOrIgnore(['id' => $data['id'], 'payment_id' => $payment->id])) {
            $payment->status = $data['status'];
            DB::table('payments')->where('id', $payment->id)->update(['status' => $payment->status]);
            queueDomainEvent('payment.'.$payment->status, $payment->booking_id, [
                'payment_id' => $payment->id, 'amount' => $payment->amount,
            ]);
        }
        return $payment;
    }, 3);
}

Route::post('/api/payments', function () {
    actor(['Guest', 'Admin']);
    $input = request()->validate(['booking_id' => 'required|uuid']);
    $booking = paymentBooking($input['booking_id']);
    $existing = DB::table('payments')->where('booking_id', $booking['id'])->first();
    if ($existing) {
        return response()->json($existing);
    }
    abort_unless($booking['status'] === 'pending' && strtotime($booking['expires_at']) > time(), 409, 'Booking has no active hold.');
    $created = DB::table('payments')->insertOrIgnore([
        'id' => (string) Str::uuid(), 'booking_id' => $booking['id'], 'amount' => $booking['amount'], 'status' => 'pending',
    ]);
    return response()->json(DB::table('payments')->where('booking_id', $booking['id'])->first(), $created ? 201 : 200);
});
Route::post('/api/payments/webhook', fn () => response()->json(processWebhook(
    request()->getContent(), request()->header('X-StayNest-Signature', '')
)));
Route::post('/api/payments/{id}/simulate', function ($id) {
    actor(['Guest', 'Admin']);
    $payment = DB::table('payments')->find($id);
    abort_unless($payment, 404);
    paymentBooking($payment->booking_id);
    $input = request()->validate(['status' => 'required|in:succeeded,failed']);
    $body = json_encode($input + ['id' => (string) Str::uuid(), 'payment_id' => $id], JSON_THROW_ON_ERROR);
    return response()->json(processWebhook($body, hash_hmac('sha256', $body, getenv('WEBHOOK_SECRET'))));
});

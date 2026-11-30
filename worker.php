<?php
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require_once __DIR__.'/common.php';

$service = getenv('SERVICE');
$config = new RdKafka\Conf();
$config->set('bootstrap.servers', 'kafka:9092');
$config->set('group.id', "staynest-$service");
$config->set('enable.auto.commit', 'false');
$config->set('auto.offset.reset', 'earliest');

$delivered = false;
$producerConfig = new RdKafka\Conf();
$producerConfig->set('bootstrap.servers', 'kafka:9092');
$producerConfig->set('acks', 'all');
$producerConfig->set('message.timeout.ms', '4000');
$producerConfig->setDrMsgCb(static function ($producer, $message) use (&$delivered): void {
    $delivered = $message->err === RD_KAFKA_RESP_ERR_NO_ERROR;
});
$producer = new RdKafka\Producer($producerConfig);
$topic = $producer->newTopic('staynest.events');
$consumer = null;
if (in_array($service, ['booking', 'notification', 'channel'], true)) {
    $consumer = new RdKafka\KafkaConsumer($config);
    $consumer->subscribe(['staynest.events']);
}

while (true) {
    try {
        if ($service === 'inventory') {
            expireHolds();
        }
        foreach (DB::table('outbox')->whereNull('published_at')->orderBy('created_at')->limit(25)->get() as $row) {
            $delivered = false;
            $data = json_decode($row->body, true, flags: JSON_THROW_ON_ERROR);
            $topic->produce(RD_KAFKA_PARTITION_UA, 0, $row->body, $data['correlation_id']);
            if ($producer->flush(5000) !== RD_KAFKA_RESP_ERR_NO_ERROR || !$delivered) {
                throw new RuntimeException('Kafka delivery was not acknowledged.');
            }
            DB::table('outbox')->where('id', $row->id)->update(['published_at' => gmdate('Y-m-d H:i:s')]);
        }
        if (!$consumer) {
            sleep(1);
            continue;
        }
        $message = $consumer->consume(1000);
        if ($message->err !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            if (!in_array($message->err, [RD_KAFKA_RESP_ERR__TIMED_OUT, RD_KAFKA_RESP_ERR__PARTITION_EOF], true)) {
                fwrite(STDERR, $message->errstr().PHP_EOL);
            }
            continue;
        }
        $data = json_decode($message->payload, true, flags: JSON_THROW_ON_ERROR);
        if ($data['version'] !== 1) {
            throw new RuntimeException('Unsupported event version.');
        }
        $log = DB::transaction(function () use ($service, $data): ?string {
            if (!DB::table('inbox')->insertOrIgnore(['id' => $data['id']])) {
                return null;
            }
            $id = $data['correlation_id'];
            $type = $data['type'];
            $log = match (true) {
                $service === 'notification' && $type === 'booking.confirmed' => "Simulated notification for booking $id",
                $service === 'channel' && $type === 'inventory.updated' => "Simulated OTA sync for room {$data['data']['room_id']} ({$data['data']['status']})",
                $service === 'booking' && $type === 'payment.succeeded' => confirmPayment($data),
                $service === 'booking' && $type === 'payment.failed' => "Simulated payment failed for booking $id",
                $service === 'booking' && $type === 'inventory.updated' && $data['data']['status'] === 'expired' => expireBooking($id),
                default => null,
            };
            if ($log !== null) {
                integrationLog($data, $log);
            }
            return $log;
        }, 3);
        $consumer->commit($message);
        if ($log !== null) {
            fwrite(STDOUT, $log.PHP_EOL);
        }
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage().PHP_EOL);
        // Restart from the last committed offset after a failed event.
        if ($consumer) {
            exit(1);
        }
        sleep(2);
    }
}

function confirmPayment(array $data): string
{
    $id = $data['correlation_id'];
    $booking = DB::table('bookings')->where('id', $id)->lockForUpdate()->first();
    if (!$booking || $booking->status !== 'pending' || bccomp($booking->amount, $data['data']['amount'], 2) !== 0) {
        return "Payment did not change booking $id";
    }
    $hold = serviceCall('inventory', "transition/$id", ['status' => 'confirmed']);
    if ($hold['status'] !== 'confirmed') {
        return "Payment requires manual review for booking $id (hold {$hold['status']})";
    }
    DB::table('bookings')->where('id', $id)->update(['status' => 'confirmed']);
    queueDomainEvent('booking.confirmed', $id, ['booking_id' => $id, 'payment_id' => $data['data']['payment_id']]);
    return "Confirmed booking $id";
}

function expireBooking(string $id): ?string
{
    $changed = DB::table('bookings')->where('id', $id)->where('status', 'pending')->update(['status' => 'expired']);
    return $changed ? "Expired booking $id" : null;
}

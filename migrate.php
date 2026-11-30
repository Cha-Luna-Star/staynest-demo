<?php
use Ramsey\Uuid\Uuid;



function legacyRows(string $file, array $expected): Generator
{
    $stream = fopen(__DIR__."/legacy/$file", 'r');
    try {
        if (fgetcsv($stream, escape: '') !== $expected) {
            throw new RuntimeException("Unexpected CSV header in $file");
        }
        for ($line = 2; ($values = fgetcsv($stream, escape: '')) !== false; $line++) {
            yield $line => count($values) === count($expected) ? array_map('trim', $values) : [];
        }
    } finally {
        fclose($stream);
    }
}

function legacyId(string $key): string
{
    return Uuid::uuid5('52bda9cb-a382-4bec-bb56-eb560e37effd', $key)->toString();
}

function validDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
}

function money(string $value): bool
{
    return preg_match('/^\d{1,10}(\.\d{1,2})?$/D', $value) && bccomp($value, '0', 2) > 0;
}

$validateOnly = in_array('--validate-only', $argv, true);
$connections = [];
if (!$validateOnly) {
    require __DIR__.'/vendor/autoload.php';
    foreach (['inventory', 'booking'] as $service) {
        $connections[$service] = new PDO("mysql:host=mysql;dbname=$service;charset=utf8mb4", $service, getenv('DB_PASSWORD'));
    }
}
$report = ['mode' => $validateOnly ? 'validation' : 'import', 'rows' => []];
$rooms = [];
$seen = [];
foreach (legacyRows('access-rooms.csv', ['RoomNo', 'PropertyName', 'RoomName', 'NightlyRate']) as $line => $row) {
    [$key, $property, $name, $rate] = $row ?: ['', '', '', ''];
    $state = 'invalid';
    if (isset($seen[$key])) {
        $state = 'duplicate';
    } elseif ($key !== '' && strlen($key) <= 64 && $property !== '' && preg_match('/^.{1,100}$/usD', $property)
        && $name !== '' && preg_match('/^.{1,100}$/usD', $name) && money($rate)) {
        $id = $validateOnly ? $key : legacyId("room:$key");
        $rooms[$key] = $id;
        $seen[$key] = true;
        $state = 'valid';
        if (!$validateOnly) {
            $statement = $connections['inventory']->prepare('INSERT INTO rooms (id,property,name,nightly,legacy_id) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
            $statement->execute([$id, $property, $name, $rate, $key]);
            $state = $statement->rowCount() ? 'imported' : 'already imported';
        }
    }
    $report['rows'][] = ['source' => 'access-rooms.csv', 'line' => $line, 'reference' => $key, 'result' => $state];
}
$seen = [];
foreach (legacyRows('excel-bookings.csv', ['Reference', 'Guest', 'RoomNo', 'CheckIn', 'CheckOut', 'Total']) as $line => $row) {
    [$key, $guest, $room, $arrival, $departure, $total] = $row ?: ['', '', '', '', '', ''];
    $state = 'invalid';
    if (isset($seen[$key])) {
        $state = 'duplicate';
    } elseif ($key !== '' && $guest !== '' && isset($rooms[$room]) && validDate($arrival)
        && validDate($departure) && $arrival < $departure && $departure < gmdate('Y-m-d') && money($total)) {
        $seen[$key] = true;
        $state = 'valid';
        if (!$validateOnly) {
            $id = legacyId("booking:$key");
            $statement = $connections['booking']->prepare("INSERT INTO bookings (id,owner,request_id,room_id,arrival,departure,status,expires_at,amount) VALUES (?,?,?,?,?,?,'confirmed',?,?) ON DUPLICATE KEY UPDATE id=id");
            $statement->execute([$id, legacyId("guest:$guest"), $id, $rooms[$room], $arrival, $departure, "$departure 00:00:00", $total]);
            $state = $statement->rowCount() ? 'imported' : 'already imported';
        }
    }
    $report['rows'][] = ['source' => 'excel-bookings.csv', 'line' => $line, 'reference' => $key, 'result' => $state];
}
$report['totals'] = array_count_values(array_column($report['rows'], 'result'));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;

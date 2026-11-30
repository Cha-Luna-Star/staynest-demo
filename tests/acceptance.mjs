import assert from 'node:assert/strict';
import { createHmac, randomUUID } from 'node:crypto';
import { execFileSync } from 'node:child_process';

const api = 'http://localhost:8000/api';
const issuer = 'http://localhost:8080/realms/staynest';
process.loadEnvFile();
const {WEBHOOK_SECRET: secret, DEMO_PASSWORD: password} = process.env;
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
const day = offset => new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10);
const offset = Number(process.env.TEST_DAY_OFFSET || 1 + Math.floor(Math.random() * 500));
const stay = { arrival: day(offset), departure: day(offset + 1) };
let guest, host, admin, room, booking, payment, failed, expiring, contenders;
let successfulWebhook;
let failures = 0;

async function token(username) {
    const response = await fetch(issuer + '/protocol/openid-connect/token', {
        method: 'POST', body: new URLSearchParams({
            grant_type: 'password', client_id: 'staynest-test', username, password,
        }),
    });
    assert.equal(response.status, 200, await response.clone().text());
    return (await response.json()).access_token;
}
async function request(path, bearer, data, headers = {}) {
    const response = await fetch(api + path, {
        method: data === undefined ? 'GET' : 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json',
            ...(bearer && { Authorization: 'Bearer ' + bearer }), ...headers },
        body: data === undefined ? undefined : typeof data === 'string' ? data : JSON.stringify(data),
    });
    const text = await response.text();
    let body;
    try { body = JSON.parse(text); } catch { body = text; }
    return { status: response.status, body };
}
function expect(result, status) {
    assert.equal(result.status, status, JSON.stringify(result.body));
    return result.body;
}
async function eventually(callback, timeout = 35000) {
    const end = Date.now() + timeout;
    do {
        if (await callback()) return;
        await pause(700);
    } while (Date.now() < end);
    assert.fail('Expected condition did not become true before timeout');
}
async function test(number, label, callback) {
    try { await callback(); console.log('PASS TC'+number+' '+label); }
    catch (error) { failures++; console.error('FAIL TC'+number+' '+label+' — '+error.message); }
}

[guest, host, admin] = await Promise.all(['guest','host','admin'].map(token));
const rooms = expect(await request('/rooms?' + new URLSearchParams(stay), guest), 200);
room = rooms.find(candidate => candidate.available);
assert.ok(room, 'No available rooms for the selected test dates');
const create = (dates = stay, requestId = randomUUID()) => request('/bookings', guest, {
    ...dates, room_id: room.id, request_id: requestId,
});
const inspect = async () => expect(await request('/admin', admin), 200);
const read = async id => expect(await request('/bookings/' + id, guest), 200);
const webhook = (paymentId, status, key) => {
    const body = JSON.stringify({ id: randomUUID(), payment_id: paymentId, status });
    return { body, headers: { 'X-StayNest-Signature': createHmac('sha256', key).update(body).digest('hex') } };
};

await test(1, 'Booking creation returns 201 and a repeated request returns the same booking', async () => {
    const key = randomUUID();
    booking = expect(await create(stay, key), 201);
    assert.equal(booking.status, 'pending');
    assert.equal(expect(await create(stay, key), 200).id, booking.id);
});
await test(2, 'Concurrent requests compete for one room', async () => {
    const dates = { arrival: day(offset + 1), departure: day(offset + 2) };
    contenders = await Promise.all([create(dates), create(dates)]);
    assert.deepEqual(contenders.map(result => result.status).sort(), [201,409]);
});
await test(4, 'Missing token returns 401', async () => {
    expect(await request('/bookings', null, {}), 401);
});
await test(5, 'Host cannot access the Admin API', async () => {
    expect(await request('/admin', host), 403);
});
await test(6, 'CSV import reports valid, duplicate and invalid rows', async () => {
    const output = execFileSync('docker',['compose','exec','-T','booking','php','migrate.php'], {encoding:'utf8'});
    const {totals} = JSON.parse(output);
    assert.equal((totals.imported || 0) + (totals['already imported'] || 0), 2);
    assert.equal(totals.invalid, 2);
    assert.equal(totals.duplicate, 2);
    assert.ok((await inspect()).booking.records.some(record => record.amount === '3900.00'));
    await eventually(async () => expect(await request('/rooms?' + new URLSearchParams(stay), guest), 200)
        .some(record => record.legacy_id === 'A-100'), 40000);
});
await test(7, 'Signed successful payment confirms booking', async () => {
    payment = expect(await request('/payments', guest, {booking_id: booking.id}), 201);
    successfulWebhook = webhook(payment.id, 'succeeded', secret);
    expect(await request('/payments/webhook', null, successfulWebhook.body, successfulWebhook.headers), 200);
    await eventually(async () => (await read(booking.id)).status === 'confirmed');
});
await test(3, 'Kafka consumers record notification and channel synchronization', async () => {
    await eventually(async () => {
        const data = await inspect();
        return data.notification.logs.some(row => row.correlation_id === booking.id)
            && data.channel.logs.some(row => row.correlation_id === booking.id);
    });
});
await test(8, 'Invalid signature and signed failure leave booking pending', async () => {
    failed = contenders.find(result => result.status === 201).body;
    const attempt = expect(await request('/payments', guest, {booking_id: failed.id}), 201);
    const invalid = webhook(attempt.id, 'succeeded', 'wrong-key');
    expect(await request('/payments/webhook', null, invalid.body, invalid.headers), 401);
    const valid = webhook(attempt.id, 'failed', secret);
    assert.equal(expect(await request('/payments/webhook', null, valid.body, valid.headers), 200).status, 'failed');
    await eventually(async () => (await inspect()).booking.logs.some(row =>
        row.correlation_id === failed.id && row.message.includes('failed')));
    assert.equal((await read(failed.id)).status, 'pending');
});
await test(9, 'Replayed webhook leaves a single payment and confirmation', async () => {
    const replay = successfulWebhook;
    for (let copy = 0; copy < 2; copy++) {
        assert.equal(expect(await request('/payments/webhook', null, replay.body, replay.headers), 200).id, payment.id);
    }
    const data = await inspect();
    assert.equal(data.payment.records.filter(row => row.booking_id === booking.id).length, 1);
    assert.equal(data.notification.logs.filter(row => row.correlation_id === booking.id).length, 1);
});
await test(10, 'Expired hold releases the room', async () => {
    const dates = { arrival: day(offset + 2), departure: day(offset + 3) };
    expiring = expect(await create(dates), 201);
    const maximum = Math.max(35000, Date.parse(expiring.expires_at.replace(' ', 'T') + 'Z') - Date.now() + 35000);
    await eventually(async () => (await read(expiring.id)).status === 'expired', maximum);
    expect(await create(dates), 201);
});

process.exitCode = failures ? 1 : 0;

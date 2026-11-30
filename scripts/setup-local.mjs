import { randomBytes } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';

const root = new URL('../', import.meta.url);
const file = path => new URL(path, root);
const env = file('.env');
const output = file('.local/');
const keys = ['MYSQL_ROOT_PASSWORD', 'INTERNAL_KEY', 'WEBHOOK_SECRET', 'DB_PASSWORD', 'DEMO_PASSWORD'];
if (existsSync(env)) process.loadEnvFile(env);
const settings = Object.fromEntries(keys.map(key => [key, process.env[key] || randomBytes(24).toString('hex')]));
for (const value of Object.values(settings)) {
    if (!/^[a-f0-9]{48}$/.test(value)) throw new Error('Local credentials must be 48 lowercase hexadecimal characters.');
}
if (existsSync(env)) {
    for (const key of keys) {
        if (!new RegExp('^' + key + '=' + settings[key] + '$', 'm').test(readFileSync(env, 'utf8'))) {
            throw new Error('Existing .env does not match the generated settings. Use a fresh checkout.');
        }
    }
} else {
    writeFileSync(env, Object.entries(settings).map(([key, value]) => key + '=' + value).join('\n') + '\nHOLD_SECONDS=900\n', {flag:'wx', mode:0o600});
}
mkdirSync(output, {recursive:true});
const schema = readFileSync(file('infra/schema.sql'), 'utf8').replaceAll('__LOCAL_DB_PASSWORD__', settings.DB_PASSWORD);
const realm = JSON.parse(readFileSync(file('infra/realm.json'), 'utf8'));
for (const user of realm.users) {
    user.credentials = [{type:'password', value:settings.DEMO_PASSWORD, temporary:false}];
}
writeFileSync(file('.local/schema.sql'), schema, {mode:0o600});
writeFileSync(file('.local/realm.json'), JSON.stringify(realm, null, 2), {mode:0o600});
console.log('Local configuration is ready. See DEMO_PASSWORD in your local .env.');

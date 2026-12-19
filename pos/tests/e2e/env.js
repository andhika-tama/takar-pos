// Where the e2e suite runs. Locally: `php artisan serve` on port 8001 against takar_e2e on the takar-test-db container,
// never takar_test (PHPUnit's) or a dev database; pos/.env is not edited, these override it (Ruling M4-16).
// In CI: E2E_BASE_URL names the compose stack and E2E_ARTISAN runs artisan in its app container.
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';

export const LOCAL = !process.env.E2E_BASE_URL;
export const BASE_URL = process.env.E2E_BASE_URL ?? 'http://localhost:8001';
export const POS_DIR = resolve(import.meta.dirname, '../..');

export const LOCAL_ENV = {
    APP_URL: 'http://localhost:8001',
    DB_CONNECTION: 'pgsql',
    DB_HOST: '127.0.0.1',
    DB_PORT: '5433',
    DB_DATABASE: 'takar_e2e',
    DB_USERNAME: 'takar',
    DB_PASSWORD: 'takar',
};

const [bin, ...prefix] = (process.env.E2E_ARTISAN ?? 'php artisan').split(' ');

/** Runs an artisan command against the e2e database; returns its output. Throws when it exits non-zero. */
export const artisan = (...args) => execFileSync(bin, [...prefix, ...args], {
    cwd: POS_DIR, encoding: 'utf8', env: LOCAL ? { ...process.env, ...LOCAL_ENV } : process.env,
});

/** The value PHP code echoes as JSON, run through tinker against the e2e database. */
export const php = (code) => JSON.parse(artisan('tinker', '--execute', `echo json_encode(${code});`).trim().split('\n').pop());

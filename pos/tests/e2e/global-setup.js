import { execFileSync, execSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { resolve } from 'node:path';
import { artisan, LOCAL, LOCAL_ENV, php, POS_DIR } from './env.js';

/** A fresh e2e database with the E2eSeeder fixtures; locally also the database itself and a current build. */
export default function globalSetup() {
    // migrate:fresh wipes the target: only a stack someone marked as throwaway, or locally the database the app really
    // uses (asked of the app, so a cached config or a missed override cannot point it elsewhere) when it is takar_e2e.
    if (!LOCAL && process.env.E2E_ALLOW_WIPE !== '1') {
        throw new Error(`Refusing to wipe the database behind ${process.env.E2E_BASE_URL}: set E2E_ALLOW_WIPE=1 only for a throwaway stack.`);
    }
    if (LOCAL) {
        if (existsSync(resolve(POS_DIR, 'public/hot'))) {
            throw new Error('public/hot exists (a Vite dev server, or one that did not clean up): stop it or delete the file, so pages load the build the service worker keeps.');
        }
        const { DB_HOST: host, DB_PORT: port, DB_USERNAME: user, DB_PASSWORD: password, DB_DATABASE: name } = LOCAL_ENV;
        // 42P04: the database already exists.
        execFileSync('php', ['-r', `try { (new PDO('pgsql:host=${host};port=${port};dbname=postgres', '${user}', '${password}'))->exec('CREATE DATABASE ${name}'); } catch (PDOException $e) { if ($e->getCode() !== '42P04') throw $e; }`]);
        const used = php("config('database.connections.'.config('database.default').'.database')");
        if (used !== 'takar_e2e') throw new Error(`Refusing to wipe ${used}: the app does not use takar_e2e (is bootstrap/cache/config.php cached?).`);
        execSync('npm run build', { cwd: POS_DIR, stdio: 'inherit' }); // the service worker precaches public/build
    }
    artisan('migrate:fresh', '--seed', '--seeder=Database\\Seeders\\E2eSeeder', '--force');
}

import { execFileSync, execSync } from 'node:child_process';
import { artisan, LOCAL, LOCAL_ENV, POS_DIR } from './env.js';

/** A fresh e2e database with the E2eSeeder fixtures; locally also the database itself and a current build. */
export default function globalSetup() {
    // migrate:fresh wipes the target: only the local takar_e2e, or a stack someone marked as throwaway.
    if (LOCAL ? LOCAL_ENV.DB_DATABASE !== 'takar_e2e' : process.env.E2E_ALLOW_WIPE !== '1') {
        throw new Error(LOCAL
            ? `Refusing to wipe ${LOCAL_ENV.DB_DATABASE}: the local e2e database must be takar_e2e.`
            : `Refusing to wipe the database behind ${process.env.E2E_BASE_URL}: set E2E_ALLOW_WIPE=1 only for a throwaway stack.`);
    }
    if (LOCAL) {
        const { DB_HOST: host, DB_PORT: port, DB_USERNAME: user, DB_PASSWORD: password, DB_DATABASE: name } = LOCAL_ENV;
        // 42P04: the database already exists.
        execFileSync('php', ['-r', `try { (new PDO('pgsql:host=${host};port=${port};dbname=postgres', '${user}', '${password}'))->exec('CREATE DATABASE ${name}'); } catch (PDOException $e) { if ($e->getCode() !== '42P04') throw $e; }`]);
        execSync('npm run build', { cwd: POS_DIR, stdio: 'inherit' }); // the service worker precaches public/build
    }
    artisan('migrate:fresh', '--seed', '--seeder=Database\\Seeders\\E2eSeeder', '--force');
}

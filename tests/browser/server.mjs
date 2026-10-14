// Dedicated server for the browser suite.
//
// It boots the application against its own SQLite file and seeds deterministic
// fixtures, so a browser run never touches the development database. Playwright
// starts this process (see playwright.config.ts) and waits for the port.
import { spawn } from 'node:child_process';
import { existsSync, rmSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const database = resolve(root, 'database', 'browser.sqlite');
const port = process.env.BROWSER_PORT ?? '8001';

// Git Bash rewrites POSIX-looking values on the way into a spawned process, so
// `SESSION_PATH=/` arrives as `C:/Program Files/Git/` and every page that sets a
// cookie returns 500. The dev server needs the same escape (see composer dev).
//
// `APP_URL` fixes the origin the built assets are loaded from; left at the
// development server, the Inertia page requests its own JS from a port this
// server does not own, never boots, and every page-level test times out.
const harnessEnv = {
    ...process.env,
    DB_DATABASE: database,
    APP_ENV: 'local',
    APP_URL: `http://127.0.0.1:${port}`,
    MSYS2_ENV_CONV_EXCL: 'SESSION_PATH',
};

// A fresh database every run keeps the fixtures deterministic.
if (existsSync(database)) {
    rmSync(database);
}
if (existsSync(`${database}-journal`)) {
    rmSync(`${database}-journal`);
}

function run(args) {
    return new Promise((resolvePromise, reject) => {
        const child = spawn('php', args, {
            cwd: root,
            stdio: 'inherit',
            env: harnessEnv,
        });
        child.on('exit', (code) =>
            code === 0
                ? resolvePromise()
                : reject(new Error(`php ${args.join(' ')} exited ${code}`)),
        );
    });
}

await run(['artisan', 'migrate', '--force', '--no-interaction']);
await run([
    'artisan',
    'db:seed',
    '--class=Database\\Seeders\\BrowserFixturesSeeder',
    '--force',
    '--no-interaction',
]);

// Wayfinder bakes the URL origin into the assets at build time, so the assets
// must be built against the origin this server will answer on. Reusing the
// development build leaves every form posting to :8000.
await new Promise((resolvePromise, reject) => {
    // On Windows the shim under .bin is a .cmd that Node cannot spawn directly.
    const child = spawn(
        process.platform === 'win32' ? 'vp.cmd' : 'vp',
        ['build'],
        {
            cwd: root,
            stdio: 'inherit',
            env: harnessEnv,
            shell: process.platform === 'win32',
        },
    );
    child.on('exit', (code) =>
        code === 0
            ? resolvePromise()
            : reject(new Error(`vp build exited ${code}`)),
    );
});

// Inherit stdio so the server's own log stays visible if a test fails.
spawn('php', ['artisan', 'serve', `--host=127.0.0.1`, `--port=${port}`], {
    cwd: root,
    stdio: 'inherit',
    env: harnessEnv,
});

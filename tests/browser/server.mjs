// Dedicated server for the browser suite.
//
// It boots the application against its own SQLite file and seeds deterministic
// fixtures, so a browser run never touches the development database. Playwright
// starts this process (see playwright.config.ts) and waits for the port.
import { spawn } from 'node:child_process';
import {
    existsSync,
    mkdirSync,
    readFileSync,
    realpathSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const database = resolve(root, 'database', 'browser.sqlite');
const port = process.env.BROWSER_PORT ?? '8001';
const hotFile = resolve(root, 'public', 'hot');
const storage = resolve(root, 'storage', 'framework', 'testing', 'browser');

// Reset only the dedicated test workspace, never the developer's site files.
mkdirSync(storage, { recursive: true });
if (
    realpathSync(storage) !==
    resolve(realpathSync(root), 'storage/framework/testing/browser')
) {
    throw new Error('Unexpected browser test storage path.');
}
rmSync(resolve(storage, 'app'), { recursive: true, force: true });
for (const path of [
    'app/private',
    'framework/views',
    'framework/sessions',
    'framework/cache/data',
    'logs',
]) {
    mkdirSync(resolve(storage, path), { recursive: true });
}

// A developer's Vite server may leave `public/hot` behind. Laravel prefers it
// over the production manifest, so the browser server would accidentally load
// assets from :5173 instead of the build it just produced. Isolate that marker
// for this run and restore it when Playwright tears the server down.
const previousHotFile = existsSync(hotFile) ? readFileSync(hotFile) : null;
if (previousHotFile !== null) {
    rmSync(hotFile);
}

process.on('exit', () => {
    if (previousHotFile !== null) {
        writeFileSync(hotFile, previousHotFile);
    }
});

// Git Bash rewrites POSIX-looking values on the way into a spawned process, so
// `SESSION_PATH=/` arrives as `C:/Program Files/Git/` and every page that sets a
// cookie returns 500. The dev server needs the same escape (see composer dev).
//
// `APP_URL` fixes the origin the built assets are loaded from; left at the
// development server, the Inertia page requests its own JS from a port this
// server does not own, never boots, and every page-level test times out.
const harnessEnv = {
    ...process.env,
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: database,
    DB_URL: '',
    LARAVEL_STORAGE_PATH: storage,
    // A cached development config would ignore the database and disk overrides.
    APP_CONFIG_CACHE: resolve(storage, 'app', 'config.php'),
    FILESYSTEM_DISK: 'local',
    LUNCUR_CONTENT_DISK: 'local',
    LUNCUR_CONTENT_URL: '',
    LUNCUR_QUEUE_DEPLOYMENTS: 'false',
    LUNCUR_REQUIRE_EMAIL_VERIFICATION: 'false',
    MAIL_MAILER: 'array',
    QUEUE_CONNECTION: 'sync',
    CACHE_STORE: 'array',
    SESSION_DRIVER: 'database',
    SESSION_SECURE_COOKIE: 'false',
    BCRYPT_ROUNDS: '4',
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
    // Invoke the package's Node entry point directly. Spawning the Windows
    // `.cmd` shim through a shell depends on npm's PATH injection, which is not
    // present when Playwright starts this file as a web server.
    const vitePlus = resolve(root, 'node_modules', 'vite-plus', 'bin', 'vp');
    const child = spawn(process.execPath, [vitePlus, 'build'], {
        cwd: root,
        stdio: 'inherit',
        env: harnessEnv,
        shell: false,
    });
    child.on('exit', (code) =>
        code === 0
            ? resolvePromise()
            : reject(new Error(`vp build exited ${code}`)),
    );
});

// Laravel reads LARAVEL_STORAGE_PATH from $_ENV or $_SERVER. PHP's built-in
// HTTP server needs the E flag even when the CLI seeder already sees the path.
const router = resolve(
    root,
    'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php',
);
spawn(
    'php',
    ['-d', 'variables_order=EGPCS', '-S', `127.0.0.1:${port}`, router],
    {
        cwd: resolve(root, 'public'),
        stdio: 'inherit',
        env: harnessEnv,
    },
);

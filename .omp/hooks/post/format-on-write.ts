import type { ExtensionAPI } from '@oh-my-pi/pi-coding-agent';

/**
 * Formats files right after the agent writes or edits them, so the working
 * tree stays clean without a separate manual step.
 *
 *   .php  -> vendor/bin/pint
 *   JS/TS/CSS/JSON/MD -> prettier, only if it is already installed locally
 *
 * Failures are silent: formatting must never break a tool call or the session.
 */

const PRETTIER_EXT = /\.(tsx?|jsx?|mjs|cjs|css|scss|json|md)$/i;

export default function (pi: ExtensionAPI): void {
    pi.on('tool_result', async (event, ctx) => {
        if (event.isError) return;
        if (event.toolName !== 'write' && event.toolName !== 'edit') return;

        const raw = event.input?.path;
        if (typeof raw !== 'string' || !raw) return;

        const cwd = ctx.cwd;
        try {
            // Blade views are not plain PHP: Pint would mangle the template. Skip.
            if (raw.endsWith('.blade.php')) return;

            if (raw.endsWith('.php')) {
                await pi.exec('php', ['vendor/bin/pint', raw], {
                    cwd,
                    timeout: 60_000,
                });
                return;
            }
            if (PRETTIER_EXT.test(raw)) {
                // Global prettier on PATH; if absent the call throws and is ignored.
                await pi.exec('prettier', ['--write', raw], {
                    cwd,
                    timeout: 60_000,
                });
            }
        } catch {
            // Intentionally ignored: a formatting failure is not a task failure.
        }
    });
}

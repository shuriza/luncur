import type { ExtensionAPI } from '@oh-my-pi/pi-coding-agent';

/**
 * Safety guard: blocks destructive commands that would wipe local data or
 * rewrite published git history. In an interactive session the user may
 * confirm to proceed; headless/subagent sessions fail closed.
 */

const BLOCKED_PATTERNS: Array<{ re: RegExp; label: string }> = [
    { re: /\bartisan\s+db:wipe\b/, label: 'artisan db:wipe drops every table' },
    {
        re: /\bartisan\s+migrate:fresh\b/,
        label: 'migrate:fresh drops every table',
    },
    {
        re: /\bartisan\s+migrate:refresh\b/,
        label: 'migrate:refresh rolls back all migrations',
    },
    {
        re: /\bartisan\s+migrate\b[^\n]*\s--force\b/,
        label: 'migrate --force runs migrations without confirmation',
    },
    {
        re: /\brm\s+-[a-z]*r[a-z]*f?\s+(\/|~)(\s|$)/,
        label: 'recursive delete of / or ~',
    },
    {
        re: /\bgit\s+push\b[^\n]*\s(--force|-f)(\s|$)/,
        label: 'force push rewrites remote history',
    },
    {
        re: /\bgit\s+reset\s+--hard\b/,
        label: 'git reset --hard discards local work',
    },
    {
        re: /\bgit\s+clean\s+-[a-z]*[fd]/,
        label: 'git clean deletes untracked files',
    },
];

export default function (pi: ExtensionAPI): void {
    pi.on('tool_call', async (event, ctx) => {
        if (event.toolName !== 'bash') return;

        const command = String(event.input.command ?? '');
        if (!command) return;

        const hit = BLOCKED_PATTERNS.find((p) => p.re.test(command));
        if (!hit) return;

        if (ctx.hasUI) {
            const allow = await ctx.ui.confirm(
                'Destructive command',
                `${hit.label}:\n\n${command}\n\nRun it anyway?`,
            );
            if (allow) return;
        }

        return {
            block: true,
            reason: `Blocked by project guard (${hit.label}). If this is intentional, run it manually in your own terminal.`,
        };
    });
}

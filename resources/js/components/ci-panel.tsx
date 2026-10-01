import { Link } from '@inertiajs/react';
import { Check, Copy, Terminal } from 'lucide-react';
import { useState } from 'react';
import { index as indexTokens } from '@/routes/tokens';

type Props = {
    /** Base URL of the JSON API, e.g. `http://127.0.0.1:8000/api`. */
    apiBaseUrl: string;
    projects: { id: string; name: string }[];
};

/**
 * CI connection panel.
 *
 * The snippets are built from the real API routes, and the token has to be
 * minted on the token page — there is no way to produce one here, and no
 * pretend "connected" state.
 */
export default function CiPanel({ apiBaseUrl, projects }: Props) {
    const [projectId, setProjectId] = useState(projects[0]?.id ?? '');
    const [copied, setCopied] = useState<string | null>(null);
    const project = projectId === '' ? '{project_id}' : projectId;

    const deploySnippet = `curl --fail-with-body \\
  -X POST "${apiBaseUrl}/projects/${project}/deployments" \\
  -H "Authorization: Bearer $LUNCUR_TOKEN" \\
  -F "upload=@site.zip" \\
  -F "idempotency_key=$GITHUB_RUN_ID"`;

    const statusSnippet = `curl --fail-with-body \\
  -H "Authorization: Bearer $LUNCUR_TOKEN" \\
  "${apiBaseUrl}/projects/${project}/deployments/<deployment_id>"`;

    const publishSnippet = `curl --fail-with-body \\
  -X POST "${apiBaseUrl}/projects/${project}/publish" \\
  -H "Authorization: Bearer $LUNCUR_TOKEN" \\
  -H "Content-Type: application/json" \\
  -d '{"deployment_id":"<id>"}'`;

    async function copy(key: string, value: string) {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(key);
            window.setTimeout(() => setCopied(null), 2000);
        } catch {
            setCopied(null);
        }
    }

    function block(key: string, value: string) {
        return (
            <div className="space-y-1.5">
                <div className="flex flex-wrap items-start gap-2">
                    <pre className="bg-muted min-w-0 flex-1 overflow-x-auto rounded-lg px-2 py-1.5 font-mono text-[10px]">
                        {value}
                    </pre>
                    <button
                        type="button"
                        onClick={() => void copy(key, value)}
                        className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-2 py-1 text-[10px] font-semibold"
                    >
                        {copied === key ? (
                            <Check className="size-3" />
                        ) : (
                            <Copy className="size-3" />
                        )}
                        Salin
                    </button>
                </div>
            </div>
        );
    }

    return (
        <section
            className="luncur-card space-y-3 rounded-2xl p-5"
            data-testid="ci-panel"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="flex items-center gap-2 text-sm font-bold">
                    <Terminal className="size-4" /> Deploy dari pipeline
                </p>
                <Link
                    href={indexTokens().url}
                    className="text-xs font-semibold text-blue-600 hover:underline dark:text-blue-400"
                >
                    Kelola token API
                </Link>
            </div>

            {projects.length === 0 ? (
                <p className="text-muted-foreground text-xs">
                    Buat proyek lebih dulu. Pipeline hanya bisa mengirim revisi
                    ke proyek yang sudah ada.
                </p>
            ) : (
                <>
                    <label className="block space-y-1 text-xs">
                        <span className="font-semibold">Proyek tujuan</span>
                        <select
                            value={projectId}
                            onChange={(event) =>
                                setProjectId(event.target.value)
                            }
                            className="w-full rounded-lg border px-2 py-1.5 text-xs sm:w-72"
                        >
                            {projects.map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.name}
                                </option>
                            ))}
                        </select>
                    </label>

                    <div className="space-y-2">
                        <p className="text-xs font-semibold">
                            Unggah revisi (scope{' '}
                            <span className="font-mono">deploy</span>)
                        </p>
                        {block('deploy', deploySnippet)}
                    </div>

                    <div className="space-y-2">
                        <p className="text-xs font-semibold">
                            Periksa status revisi (scope{' '}
                            <span className="font-mono">deploy</span>)
                        </p>
                        {block('status', statusSnippet)}
                    </div>

                    <div className="space-y-2">
                        <p className="text-xs font-semibold">
                            Publikasikan (scope{' '}
                            <span className="font-mono">publish</span>)
                        </p>
                        {block('publish', publishSnippet)}
                    </div>

                    <p className="text-muted-foreground text-[11px]">
                        Luncur tidak menjalankan skrip build. Pipeline membangun
                        situs di runner-nya sendiri, lalu mengirim hasilnya.
                        Contoh workflow lengkap ada di{' '}
                        <span className="font-mono">
                            .github/workflows/deploy-example.yml
                        </span>
                        .
                    </p>
                </>
            )}
        </section>
    );
}

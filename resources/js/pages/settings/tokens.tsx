import { Head, router } from '@inertiajs/react';
import { Check, Copy, KeyRound, ShieldAlert, Trash2 } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { destroy, index, store } from '@/routes/tokens';

type Token = {
    id: string;
    name: string;
    scopes: string[];
    project: { id: string; name: string } | null;
    status: string;
    expiresAt: string | null;
    lastUsedAt: string | null;
    createdAt: string | null;
};

type Props = {
    tokens: Token[];
    projects: { id: string; name: string }[];
    scopes: string[];
    plaintext: string | null;
    errors: Record<string, string>;
};

const scopeLabels: Record<string, string> = {
    read: 'Baca revisi dan status',
    deploy: 'Unggah revisi baru',
    publish: 'Publikasikan dan batalkan publikasi',
};

const statusStyles: Record<string, string> = {
    active: 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300',
    revoked: 'bg-muted text-muted-foreground',
    expired: 'bg-red-50 text-red-700 dark:bg-red-950 dark:text-red-300',
};

const statusLabels: Record<string, string> = {
    active: 'Aktif',
    revoked: 'Dicabut',
    expired: 'Kedaluwarsa',
};

export default function Tokens({
    tokens,
    projects,
    scopes,
    plaintext,
    errors,
}: Props) {
    const [name, setName] = useState('');
    const [selectedScopes, setSelectedScopes] = useState<string[]>(['read']);
    const [projectId, setProjectId] = useState('');
    const [ttlDays, setTtlDays] = useState('');
    const [copied, setCopied] = useState(false);

    function toggleScope(scope: string) {
        setSelectedScopes((current) =>
            current.includes(scope)
                ? current.filter((value) => value !== scope)
                : [...current, scope],
        );
    }

    function submit() {
        router.post(
            store().url,
            {
                name,
                scopes: selectedScopes,
                project_id: projectId === '' ? null : projectId,
                ttl_days: ttlDays === '' ? null : Number(ttlDays),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setName('');
                    setSelectedScopes(['read']);
                    setProjectId('');
                    setTtlDays('');
                },
            },
        );
    }

    async function copyToken() {
        if (plaintext === null) return;

        try {
            await navigator.clipboard.writeText(plaintext);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            setCopied(false);
        }
    }

    return (
        <>
            <Head title="Token API" />

            <h1 className="sr-only">Token API</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Token API"
                    description="Kredensial untuk pipeline CI. Token hanya ditampilkan sekali saat dibuat."
                />

                {plaintext !== null && (
                    <div
                        className="space-y-2 rounded-xl border border-emerald-300 bg-emerald-50 p-3 dark:border-emerald-800 dark:bg-emerald-950/40"
                        data-testid="new-token"
                    >
                        <p className="flex items-center gap-2 text-xs font-bold text-emerald-800 dark:text-emerald-300">
                            <ShieldAlert className="size-3.5" />
                            Salin sekarang. Nilai ini tidak dapat ditampilkan
                            lagi.
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            <code className="bg-background min-w-0 flex-1 truncate rounded-lg border px-2 py-1.5 font-mono text-[11px]">
                                {plaintext}
                            </code>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => void copyToken()}
                                className="gap-1.5"
                            >
                                {copied ? (
                                    <Check className="size-3.5" />
                                ) : (
                                    <Copy className="size-3.5" />
                                )}
                                Salin
                            </Button>
                        </div>
                    </div>
                )}

                <section className="space-y-3 rounded-xl border p-3">
                    <p className="flex items-center gap-2 text-sm font-bold">
                        <KeyRound className="size-4" /> Buat token baru
                    </p>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="space-y-1 text-xs">
                            <span className="font-semibold">Nama</span>
                            <input
                                value={name}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                                placeholder="GitHub Actions produksi"
                                className="w-full rounded-lg border px-2 py-1.5 text-xs"
                            />
                            {errors.name && (
                                <InputError message={errors.name} />
                            )}
                        </label>

                        <label className="space-y-1 text-xs">
                            <span className="font-semibold">
                                Berlaku sampai (opsional)
                            </span>
                            <input
                                value={ttlDays}
                                onChange={(event) =>
                                    setTtlDays(event.target.value)
                                }
                                inputMode="numeric"
                                placeholder="90"
                                className="w-full rounded-lg border px-2 py-1.5 text-xs"
                            />
                            <span className="text-muted-foreground">
                                Jumlah hari. Kosong berarti tanpa kedaluwarsa.
                            </span>
                            {errors.ttl_days && (
                                <InputError message={errors.ttl_days} />
                            )}
                        </label>
                    </div>

                    <label className="block space-y-1 text-xs">
                        <span className="font-semibold">
                            Batasi ke satu proyek (opsional)
                        </span>
                        <select
                            value={projectId}
                            onChange={(event) =>
                                setProjectId(event.target.value)
                            }
                            className="w-full rounded-lg border px-2 py-1.5 text-xs"
                        >
                            <option value="">
                                Semua proyek milik akun ini
                            </option>
                            {projects.map((project) => (
                                <option key={project.id} value={project.id}>
                                    {project.name}
                                </option>
                            ))}
                        </select>
                    </label>

                    <fieldset className="space-y-2">
                        <legend className="text-xs font-semibold">Scope</legend>
                        {scopes.map((scope) => (
                            <label
                                key={scope}
                                className="flex items-start gap-2 text-xs"
                            >
                                <input
                                    type="checkbox"
                                    checked={selectedScopes.includes(scope)}
                                    onChange={() => toggleScope(scope)}
                                    className="mt-0.5"
                                />
                                <span>
                                    <span className="font-mono font-semibold">
                                        {scope}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {' '}
                                        — {scopeLabels[scope]}
                                    </span>
                                </span>
                            </label>
                        ))}
                        {errors.scopes && (
                            <InputError message={errors.scopes} />
                        )}
                    </fieldset>

                    <Button
                        type="button"
                        size="sm"
                        onClick={submit}
                        disabled={
                            name.trim() === '' || selectedScopes.length === 0
                        }
                    >
                        Buat token
                    </Button>
                </section>

                <section className="space-y-2">
                    <p className="text-sm font-bold">Token akun ini</p>

                    {tokens.length === 0 ? (
                        <p className="text-muted-foreground text-xs">
                            Belum ada token. Pipeline tidak dapat mengunggah
                            tanpa token.
                        </p>
                    ) : (
                        <ul className="space-y-2" data-testid="token-list">
                            {tokens.map((token) => (
                                <li
                                    key={token.id}
                                    className="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-3"
                                >
                                    <div className="min-w-0">
                                        <p className="flex flex-wrap items-center gap-2 text-sm font-semibold">
                                            {token.name}
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${statusStyles[token.status]}`}
                                            >
                                                {statusLabels[token.status]}
                                            </span>
                                        </p>
                                        <p className="text-muted-foreground mt-1 text-xs">
                                            {token.project === null
                                                ? 'Semua proyek'
                                                : `Proyek ${token.project.name}`}{' '}
                                            · {token.scopes.join(', ')}
                                        </p>
                                        <p className="text-muted-foreground mt-0.5 text-[11px]">
                                            Terakhir dipakai{' '}
                                            {token.lastUsedAt
                                                ? new Date(
                                                      token.lastUsedAt,
                                                  ).toLocaleString('id-ID')
                                                : 'belum pernah'}
                                            {token.expiresAt
                                                ? ` · kedaluwarsa ${new Date(token.expiresAt).toLocaleDateString('id-ID')}`
                                                : ' · tanpa kedaluwarsa'}
                                        </p>
                                    </div>

                                    {token.status === 'active' && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="gap-1.5"
                                            onClick={() =>
                                                router.delete(
                                                    destroy(token.id).url,
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <Trash2 className="size-3.5" />
                                            Cabut
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

Tokens.layout = {
    breadcrumbs: [
        {
            title: 'Token API',
            href: index(),
        },
    ],
};

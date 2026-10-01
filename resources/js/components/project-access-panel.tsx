import { Check, Copy, Globe, Link2, ShieldCheck, Trash2 } from 'lucide-react';
import { useState } from 'react';

export type Share = {
    id: string;
    label: string | null;
    deploymentId: string;
    status: string;
    expiresAt: string | null;
    accessCount: number;
    lastAccessedAt: string | null;
};

export type Domain = {
    id: string;
    host: string;
    status: string;
    serving: boolean;
    verificationRecord: { type: string; name: string; value: string };
    verifiedAt: string | null;
    lastError: string | null;
    originUrl?: string;
    cnameTarget?: string | null;
};

export type RevisionOption = { id: string; label: string };

type Props = {
    shares: Share[];
    domains: Domain[];
    revisions: RevisionOption[];
    onCreateShare: (payload: {
        deployment_id: string;
        label: string;
        ttl_days: number | null;
    }) => void;
    onRevokeShare: (share: Share) => void;
    onAddDomain: (host: string) => void;
    onVerifyDomain: (domain: Domain) => void;
    onRemoveDomain: (domain: Domain) => void;
    shareUrl: string | null;
    processing: boolean;
    errors: Record<string, string>;
};

const statusLabel: Record<string, string> = {
    active: 'Aktif',
    expired: 'Kedaluwarsa',
    revoked: 'Dicabut',
    pending: 'Menunggu verifikasi',
    verified: 'Terverifikasi',
};

export default function ProjectAccessPanel({
    shares,
    domains,
    revisions,
    onCreateShare,
    onRevokeShare,
    onAddDomain,
    onVerifyDomain,
    onRemoveDomain,
    shareUrl,
    processing,
    errors,
}: Props) {
    const [deploymentId, setDeploymentId] = useState(revisions[0]?.id ?? '');
    const [label, setLabel] = useState('');
    const [ttl, setTtl] = useState('7');
    const [host, setHost] = useState('');
    const [copied, setCopied] = useState(false);

    async function copyShare() {
        if (shareUrl === null) return;
        try {
            await navigator.clipboard.writeText(shareUrl);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            // Clipboard access can be denied; the link stays visible to copy by hand.
            setCopied(false);
        }
    }

    return (
        <div className="space-y-6">
            <section className="space-y-3">
                <div>
                    <h3 className="flex items-center gap-2 text-sm font-bold">
                        <Link2 className="size-4 text-blue-600" /> Link
                        pratinjau
                    </h3>
                    <p className="text-muted-foreground mt-1 text-xs">
                        Link hanya bisa dibaca dan selalu menunjuk satu revisi.
                        Mencabut link berlaku untuk permintaan berikutnya.
                    </p>
                </div>

                {shareUrl !== null && (
                    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-emerald-300 bg-emerald-50 p-3 text-xs dark:border-emerald-800 dark:bg-emerald-950/40">
                        <span className="min-w-0 flex-1 truncate font-mono">
                            {shareUrl}
                        </span>
                        <button
                            type="button"
                            onClick={() => void copyShare()}
                            className="inline-flex items-center gap-1 rounded-lg border px-2 py-1 font-semibold"
                        >
                            {copied ? (
                                <Check className="size-3" />
                            ) : (
                                <Copy className="size-3" />
                            )}
                            {copied ? 'Tersalin' : 'Salin'}
                        </button>
                    </div>
                )}

                <div className="grid gap-2 sm:grid-cols-[1fr_auto_auto_auto]">
                    <select
                        value={deploymentId}
                        onChange={(event) =>
                            setDeploymentId(event.target.value)
                        }
                        aria-label="Revisi untuk link"
                        className="rounded-lg border px-2 py-1.5 text-xs"
                    >
                        {revisions.map((revision) => (
                            <option key={revision.id} value={revision.id}>
                                {revision.label}
                            </option>
                        ))}
                    </select>
                    <input
                        value={label}
                        onChange={(event) => setLabel(event.target.value)}
                        placeholder="Label (opsional)"
                        aria-label="Label link"
                        className="rounded-lg border px-2 py-1.5 text-xs"
                    />
                    <select
                        value={ttl}
                        onChange={(event) => setTtl(event.target.value)}
                        aria-label="Masa berlaku"
                        className="rounded-lg border px-2 py-1.5 text-xs"
                    >
                        <option value="1">1 hari</option>
                        <option value="7">7 hari</option>
                        <option value="30">30 hari</option>
                        <option value="">Tanpa batas</option>
                    </select>
                    <button
                        type="button"
                        disabled={processing || deploymentId === ''}
                        onClick={() =>
                            onCreateShare({
                                deployment_id: deploymentId,
                                label,
                                ttl_days: ttl === '' ? null : Number(ttl),
                            })
                        }
                        className="rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-bold text-white disabled:opacity-50"
                    >
                        Buat link
                    </button>
                </div>

                {errors.deployment_id && (
                    <p className="text-[11px] text-red-600">
                        {errors.deployment_id}
                    </p>
                )}

                {shares.length > 0 && (
                    <ul className="space-y-2">
                        {shares.map((share) => (
                            <li
                                key={share.id}
                                className="flex flex-wrap items-center gap-2 rounded-xl border p-3 text-xs"
                            >
                                <span className="font-semibold">
                                    {share.label || 'Tanpa label'}
                                </span>
                                <span className="text-muted-foreground">
                                    {statusLabel[share.status] ?? share.status}
                                </span>
                                <span className="text-muted-foreground">
                                    {share.accessCount} akses
                                </span>
                                {share.expiresAt && (
                                    <span className="text-muted-foreground">
                                        s/d{' '}
                                        {new Date(
                                            share.expiresAt,
                                        ).toLocaleDateString('id-ID')}
                                    </span>
                                )}
                                <span className="text-muted-foreground truncate font-mono text-[10px]">
                                    {share.deploymentId.slice(0, 8)}
                                </span>
                                {share.status === 'active' && (
                                    <button
                                        type="button"
                                        disabled={processing}
                                        onClick={() => onRevokeShare(share)}
                                        className="ml-auto inline-flex items-center gap-1 rounded-lg border border-red-300 px-2 py-1 font-semibold text-red-700 disabled:opacity-50"
                                    >
                                        <Trash2 className="size-3" /> Cabut
                                    </button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="space-y-3 border-t pt-5">
                <div>
                    <h3 className="flex items-center gap-2 text-sm font-bold">
                        <Globe className="size-4 text-blue-600" /> Domain
                        sendiri
                    </h3>
                    <p className="text-muted-foreground mt-1 text-xs">
                        Tambahkan domain, lalu publikasikan catatan TXT
                        verifikasi. Sertifikat HTTPS diterbitkan oleh
                        infrastruktur produksi, bukan di sini.
                    </p>
                </div>

                <div className="flex flex-wrap gap-2">
                    <input
                        value={host}
                        onChange={(event) => setHost(event.target.value)}
                        placeholder="contoh: www.domainku.com"
                        aria-label="Domain"
                        className="min-w-0 flex-1 rounded-lg border px-2 py-1.5 text-xs"
                    />
                    <button
                        type="button"
                        disabled={processing || host.trim() === ''}
                        onClick={() => {
                            onAddDomain(host.trim());
                            setHost('');
                        }}
                        className="rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-bold text-white disabled:opacity-50"
                    >
                        Tambah domain
                    </button>
                </div>

                {errors.host && (
                    <p className="text-[11px] text-red-600">{errors.host}</p>
                )}
                {errors.domain && (
                    <p className="text-[11px] text-red-600">{errors.domain}</p>
                )}

                {domains.length === 0 ? (
                    <p className="text-muted-foreground text-xs">
                        Belum ada domain terhubung.
                    </p>
                ) : (
                    <ul className="space-y-3">
                        {domains.map((domain) => (
                            <li
                                key={domain.id}
                                className="rounded-xl border p-3"
                            >
                                <div className="flex flex-wrap items-center gap-2 text-xs">
                                    <span className="font-semibold">
                                        {domain.host}
                                    </span>
                                    <span
                                        className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${domain.status === 'verified' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200'}`}
                                    >
                                        {statusLabel[domain.status] ??
                                            domain.status}
                                    </span>
                                    {domain.status === 'verified' && (
                                        <span
                                            className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${domain.serving ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-amber-50 text-amber-700 dark:bg-amber-950 dark:text-amber-300'}`}
                                        >
                                            {domain.serving
                                                ? 'Melayani'
                                                : 'Tidak melayani'}
                                        </span>
                                    )}
                                    <button
                                        type="button"
                                        disabled={processing}
                                        onClick={() => onRemoveDomain(domain)}
                                        className="ml-auto rounded-lg border border-red-300 px-2 py-1 font-semibold text-red-700 disabled:opacity-50"
                                    >
                                        Lepas
                                    </button>
                                </div>

                                <div className="text-muted-foreground mt-2 space-y-1 font-mono text-[10px]">
                                    <p>
                                        {domain.verificationRecord.type}{' '}
                                        {domain.verificationRecord.name}
                                    </p>
                                    <p>{domain.verificationRecord.value}</p>
                                </div>

                                {domain.lastError && (
                                    <p className="mt-1 text-[11px] text-red-600">
                                        {domain.lastError}
                                    </p>
                                )}

                                {domain.status === 'verified' && (
                                    <div className="mt-2 rounded-lg bg-blue-50 p-2 text-[11px] text-blue-900 dark:bg-blue-950/40 dark:text-blue-100">
                                        {domain.serving ? (
                                            <>
                                                TXT hanya membuktikan
                                                kepemilikan. Untuk melayani
                                                melalui domain ini, arahkan DNS
                                                ke target CNAME yang
                                                dikonfigurasi operator dan
                                                pasang sertifikat HTTPS pada
                                                reverse proxy.
                                            </>
                                        ) : (
                                            <>
                                                Domain terverifikasi, tetapi
                                                proyek ini sedang ditangguhkan
                                                atau berada di sampah, jadi
                                                domain tidak melayani konten
                                                sampai proyek diaktifkan lagi.
                                            </>
                                        )}
                                        {domain.cnameTarget
                                            ? ` CNAME target: ${domain.cnameTarget}.`
                                            : ' Target CNAME belum dikonfigurasi operator.'}
                                    </div>
                                )}

                                {domain.status === 'pending' && (
                                    <div className="mt-2 space-y-2">
                                        <p className="text-muted-foreground text-[11px]">
                                            Server akan membaca catatan TXT ini
                                            langsung dari DNS. Pastikan catatan
                                            sudah tersebar sebelum memeriksa.
                                        </p>
                                        <button
                                            type="button"
                                            disabled={processing}
                                            onClick={() =>
                                                onVerifyDomain(domain)
                                            }
                                            className="inline-flex items-center gap-1 rounded-lg border px-2 py-1 text-[11px] font-semibold disabled:opacity-50"
                                        >
                                            <ShieldCheck className="size-3" />{' '}
                                            Periksa catatan TXT
                                        </button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </div>
    );
}

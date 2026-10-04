import { Head, Link } from '@inertiajs/react';
import { dashboard as dashboardRoute } from '@/routes';
import { compare as compareDeployment } from '@/routes/deployments';
import { ArrowLeft, FileDiff } from 'lucide-react';

type DiffLine = {
    type: 'same' | 'added' | 'removed';
    before: number | null;
    after: number | null;
    text: string;
};

type Diff = {
    path: string;
    status: string;
    mode: 'text' | 'summary';
    reason: string | null;
    lines: DiffLine[];
};

const statusLabel: Record<string, string> = {
    added: 'Ditambahkan',
    removed: 'Dihapus',
    modified: 'Diubah',
    unchanged: 'Sama',
};

const lineStyle: Record<DiffLine['type'], string> = {
    same: '',
    added: 'bg-emerald-50 dark:bg-emerald-950/40',
    removed: 'bg-red-50 dark:bg-red-950/40',
};

const lineMarker: Record<DiffLine['type'], string> = {
    same: ' ',
    added: '+',
    removed: '−',
};

export default function ProjectDiff({
    project,
    baseId,
    targetId,
    diff,
}: {
    project: { id: string; name: string; slug: string };
    baseId: string;
    targetId: string;
    diff: Diff;
}) {
    return (
        <>
            <Head title={`Diff ${diff.path}`} />
            <div className="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-4 px-4 py-5 sm:px-6 lg:py-8">
                <div>
                    <Link
                        href={compareDeployment.url([project.id, targetId], {
                            query: { base: baseId },
                        })}
                        className="text-muted-foreground inline-flex items-center gap-1.5 text-xs font-semibold"
                    >
                        <ArrowLeft className="size-3.5" /> Kembali ke
                        perbandingan
                    </Link>
                    <h1 className="font-display mt-2 flex items-center gap-2 text-xl font-bold">
                        <FileDiff className="size-5 text-blue-600" />
                        <span className="truncate font-mono">{diff.path}</span>
                    </h1>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {statusLabel[diff.status] ?? diff.status} ·{' '}
                        {baseId.slice(0, 8)} → {targetId.slice(0, 8)}
                    </p>
                </div>

                {diff.mode === 'summary' ? (
                    <p className="luncur-card rounded-2xl p-6 text-sm">
                        {diff.reason ??
                            'File ini tidak dapat dibandingkan per baris.'}
                    </p>
                ) : (
                    <div className="luncur-card overflow-hidden rounded-2xl">
                        <table className="w-full border-collapse font-mono text-[11px]">
                            <caption className="sr-only">
                                Perbandingan baris demi baris
                            </caption>
                            <tbody>
                                {diff.lines.map((line, index) => (
                                    <tr
                                        key={`${line.type}-${index}`}
                                        className={lineStyle[line.type]}
                                    >
                                        <td
                                            className="text-muted-foreground w-10 border-r px-1 py-0.5 text-right select-none"
                                            aria-hidden="true"
                                        >
                                            {line.before ?? ''}
                                        </td>
                                        <td
                                            className="text-muted-foreground w-10 border-r px-1 py-0.5 text-right select-none"
                                            aria-hidden="true"
                                        >
                                            {line.after ?? ''}
                                        </td>
                                        <td
                                            className="w-4 px-1 py-0.5 text-center select-none"
                                            aria-hidden="true"
                                        >
                                            {lineMarker[line.type]}
                                        </td>
                                        <td className="px-2 py-0.5 whitespace-pre-wrap">
                                            <span className="sr-only">
                                                {line.type === 'added'
                                                    ? 'Baris ditambahkan: '
                                                    : line.type === 'removed'
                                                      ? 'Baris dihapus: '
                                                      : 'Baris sama: '}
                                            </span>
                                            {line.text}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <p className="text-muted-foreground text-[10px]">
                    Isi file ditampilkan sebagai teks, bukan HTML, sehingga
                    tidak dieksekusi di halaman ini. Rename ditampilkan sebagai
                    penambahan dan penghapusan.
                </p>
            </div>
        </>
    );
}

ProjectDiff.layout = {
    breadcrumbs: [{ title: 'Proyek', href: dashboardRoute() }],
};

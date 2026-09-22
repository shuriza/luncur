import {
    AlertTriangle,
    CheckCircle2,
    Info,
    Rocket,
    ShieldAlert,
} from 'lucide-react';

export type Readiness = {
    ready: boolean;
    entry: string | null;
    blockers: string[];
    warnings: string[];
    notices: string[];
    stats: { files: number; size: number; documents: number; assets: number };
};

export default function SiteReadiness({
    readiness,
}: {
    readiness: Readiness | null;
}) {
    if (readiness === null) {
        return (
            <p className="text-muted-foreground text-xs">
                Belum ada snapshot untuk diperiksa.
            </p>
        );
    }

    return (
        <div className="space-y-3">
            <div
                className={`flex items-start gap-2 rounded-xl border p-3 text-xs ${readiness.ready ? 'border-emerald-200 bg-emerald-50 dark:border-emerald-900 dark:bg-emerald-950/40' : 'border-red-200 bg-red-50 dark:border-red-900 dark:bg-red-950/40'}`}
            >
                {readiness.ready ? (
                    <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-emerald-600" />
                ) : (
                    <ShieldAlert className="mt-0.5 size-4 shrink-0 text-red-600" />
                )}
                <div>
                    <p className="font-bold">
                        {readiness.ready
                            ? 'Siap dipublikasikan'
                            : 'Belum bisa dipublikasikan'}
                    </p>
                    <p className="text-muted-foreground mt-0.5">
                        {readiness.stats.documents} dokumen ·{' '}
                        {readiness.stats.assets} aset ·{' '}
                        {readiness.entry ?? 'tanpa index'}
                    </p>
                </div>
            </div>

            {readiness.blockers.length > 0 && (
                <ul className="space-y-1.5 text-xs text-red-700 dark:text-red-300">
                    {readiness.blockers.map((item) => (
                        <li key={item} className="flex gap-2">
                            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                            <span>{item}</span>
                        </li>
                    ))}
                </ul>
            )}

            {readiness.warnings.length > 0 && (
                <ul className="space-y-1.5 text-xs text-amber-700 dark:text-amber-300">
                    {readiness.warnings.map((item) => (
                        <li key={item} className="flex gap-2">
                            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                            <span>{item}</span>
                        </li>
                    ))}
                </ul>
            )}

            {readiness.notices.length > 0 && (
                <ul className="text-muted-foreground space-y-1.5 text-xs">
                    {readiness.notices.map((item) => (
                        <li key={item} className="flex gap-2">
                            <Info className="mt-0.5 size-3.5 shrink-0" />
                            <span>{item}</span>
                        </li>
                    ))}
                </ul>
            )}

            <p className="text-muted-foreground flex gap-2 text-[10px] leading-4">
                <Rocket className="mt-0.5 size-3 shrink-0" />
                Pemeriksaan ini statis. URL yang dibentuk JavaScript saat
                berjalan tidak dapat diverifikasi dari sini.
            </p>
        </div>
    );
}

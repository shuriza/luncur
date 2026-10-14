import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Check, Copy, LoaderCircle } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { index as plansIndex } from '@/routes/plans';

type Session = {
    id: string;
    plan: string;
    amount: number;
    status: string;
    paymentMethod: string | null;
    qrString: string | null;
    qrImage: string | null;
    virtualAccount: string | null;
    reference: string | null;
    expiresAt: string | null;
    tutorial: string | null;
};

type Props = {
    session: Session;
    statusUrl: string;
};

/**
 * Payment detail for a provider that returns it instead of hosting a page.
 *
 * The plan is not active here: only the provider's callback activates it. The
 * page polls a status endpoint so the customer sees the change without having
 * to guess whether their payment landed.
 */
export default function PlanPending({ session, statusUrl }: Props) {
    const [paid, setPaid] = useState(session.status === 'paid');

    useEffect(() => {
        if (paid) {
            return;
        }

        const id = setInterval(async () => {
            try {
                const response = await fetch(statusUrl, {
                    headers: { Accept: 'application/json' },
                });

                if (!response.ok) {
                    return;
                }

                const body = (await response.json()) as { status?: string };

                if (body.status === 'paid') {
                    setPaid(true);
                    // Reload so entitlement (plan, quota) is re-read server-side.
                    router.reload();
                }
            } catch {
                // A failed poll is not worth surfacing; the next tick retries.
            }
        }, 5000);

        // Re-running with `paid` true clears the interval on its way out.
        return () => clearInterval(id);
    }, [paid, statusUrl]);

    async function copy(value: string, label: string): Promise<void> {
        try {
            await navigator.clipboard.writeText(value);
            toast.success(`${label} disalin.`);
        } catch {
            toast.error('Peramban menolak akses papan klip.');
        }
    }

    return (
        <>
            <Head title={`Pembayaran paket ${session.plan}`} />

            <div className="mx-auto max-w-xl space-y-4 p-4">
                <Link
                    href={plansIndex()}
                    className="text-muted-foreground inline-flex items-center gap-1.5 text-xs font-semibold"
                >
                    <ArrowLeft aria-hidden="true" size={14} />
                    Kembali ke paket
                </Link>

                <section className="luncur-card space-y-4 rounded-2xl p-5">
                    <header className="space-y-1">
                        <h1 className="text-lg font-extrabold">
                            {paid
                                ? 'Pembayaran diterima'
                                : `Selesaikan pembayaran paket ${session.plan}`}
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            Total{' '}
                            <span className="font-semibold">
                                {'Rp' + session.amount.toLocaleString('id-ID')}
                            </span>
                            {session.paymentMethod
                                ? ` · ${session.paymentMethod}`
                                : ''}
                        </p>
                    </header>

                    {paid ? (
                        <div className="flex items-start gap-2 rounded-xl border border-emerald-300 bg-emerald-50 p-3 text-sm dark:border-emerald-800 dark:bg-emerald-950/40">
                            <Check
                                aria-hidden="true"
                                size={16}
                                className="mt-0.5 shrink-0"
                            />
                            <span>
                                Paket Anda sudah aktif. Muat ulang halaman ini
                                bila kuota belum berubah.
                            </span>
                        </div>
                    ) : (
                        <div className="flex items-center gap-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs dark:border-amber-800 dark:bg-amber-950/40">
                            <LoaderCircle
                                aria-hidden="true"
                                size={14}
                                className="animate-spin"
                            />
                            Menunggu pembayaran. Paket aktif otomatis setelah
                            pembayaran terkonfirmasi.
                        </div>
                    )}

                    {session.qrImage && (
                        <div className="flex flex-col items-center gap-2">
                            <img
                                src={session.qrImage}
                                alt="Kode QR pembayaran"
                                className="size-56 rounded-xl border bg-white p-2"
                            />
                        </div>
                    )}

                    {session.qrString && (
                        <div>
                            <p className="mb-1 text-xs font-semibold">
                                QR string
                            </p>
                            <div className="flex items-center gap-2">
                                <code className="min-w-0 flex-1 truncate rounded-lg border px-2 py-1.5 font-mono text-[10px]">
                                    {session.qrString}
                                </code>
                                <button
                                    type="button"
                                    onClick={() =>
                                        copy(
                                            session.qrString ?? '',
                                            'QR string',
                                        )
                                    }
                                    className="inline-flex items-center gap-1 rounded-lg border px-2 py-1.5 text-xs font-semibold"
                                >
                                    <Copy aria-hidden="true" size={13} />
                                    Salin
                                </button>
                            </div>
                        </div>
                    )}

                    {session.virtualAccount && (
                        <div>
                            <p className="mb-1 text-xs font-semibold">
                                Nomor Virtual Account
                            </p>
                            <div className="flex items-center gap-2">
                                <code className="flex-1 rounded-lg border px-2 py-1.5 font-mono text-sm">
                                    {session.virtualAccount}
                                </code>
                                <button
                                    type="button"
                                    onClick={() =>
                                        copy(
                                            session.virtualAccount ?? '',
                                            'Nomor VA',
                                        )
                                    }
                                    className="inline-flex items-center gap-1 rounded-lg border px-2 py-1.5 text-xs font-semibold"
                                >
                                    <Copy aria-hidden="true" size={13} />
                                    Salin
                                </button>
                            </div>
                        </div>
                    )}

                    <dl className="text-muted-foreground grid gap-1 text-xs">
                        {session.reference && (
                            <div className="flex justify-between gap-2">
                                <dt>Referensi</dt>
                                <dd className="font-mono">
                                    {session.reference}
                                </dd>
                            </div>
                        )}
                        {session.expiresAt && (
                            <div className="flex justify-between gap-2">
                                <dt>Berlaku sampai</dt>
                                <dd>
                                    {new Date(session.expiresAt).toLocaleString(
                                        'id-ID',
                                    )}
                                </dd>
                            </div>
                        )}
                    </dl>

                    {session.tutorial && (
                        <p className="text-muted-foreground border-t pt-3 text-xs whitespace-pre-line">
                            {session.tutorial}
                        </p>
                    )}
                </section>
            </div>
        </>
    );
}

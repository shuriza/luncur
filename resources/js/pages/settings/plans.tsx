import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Check, CreditCard } from 'lucide-react';
import { dashboard } from '@/routes';

type Plan = {
    id: string;
    label: string;
    projects: number;
    storage_bytes: number;
    collaboration: boolean;
    managedBilling: false;
};
type Props = {
    currentPlan: string;
    assignedPlan: string;
    paymentStatus: string | null;
    plans: Plan[];
    paymentProvider: null;
    billingNotice: string;
};

function bytes(size: number): string {
    return size >= 1024 ** 3
        ? `${(size / 1024 ** 3).toLocaleString('id-ID')} GB`
        : `${Math.round(size / 1024 ** 2)} MB`;
}

const paymentLabel: Record<string, string> = {
    active: 'Pembayaran aktif',
    past_due: 'Pembayaran tertunda',
    canceled: 'Langganan dibatalkan',
};

export default function Plans({
    currentPlan,
    assignedPlan,
    paymentStatus,
    plans,
    billingNotice,
}: Props) {
    return (
        <>
            <Head title="Paket akun" />
            <main className="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-5 px-4 py-6 sm:px-6 lg:py-8">
                <Link
                    href={dashboard()}
                    className="text-muted-foreground inline-flex items-center gap-2 text-xs font-semibold"
                >
                    <ArrowLeft className="size-4" /> Dashboard
                </Link>
                <header>
                    <h1 className="font-display text-2xl font-bold">
                        Paket akun
                    </h1>
                    <p className="text-muted-foreground mt-1 text-xs">
                        Paket menentukan batas yang ditegakkan server.
                        Pembayaran otomatis tidak dikonfigurasi pada instalasi
                        ini.
                    </p>
                </header>
                {paymentStatus !== null && (
                    <p className="text-muted-foreground text-xs">
                        Status pembayaran:{' '}
                        <span className="font-semibold">
                            {paymentLabel[paymentStatus] ?? paymentStatus}
                        </span>
                    </p>
                )}
                <div
                    role="status"
                    className="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900 dark:bg-amber-950/30 dark:text-amber-100"
                >
                    <CreditCard className="mb-2 size-4" />
                    {billingNotice}
                </div>
                <section className="grid gap-4 md:grid-cols-2">
                    {plans
                        .filter((plan) => plan.id !== 'legacy')
                        .map((plan) => (
                            <article
                                key={plan.id}
                                className={`luncur-card space-y-4 rounded-2xl p-5 ${currentPlan === plan.id ? 'border-blue-500 ring-1 ring-blue-500' : ''}`}
                            >
                                <div>
                                    <h2 className="font-display text-lg font-bold">
                                        {plan.label}
                                    </h2>
                                    <p className="text-muted-foreground mt-1 text-xs">
                                        {currentPlan === plan.id
                                            ? 'Paket aktif'
                                            : 'Tersedia untuk penetapan operator'}
                                    </p>
                                    {currentPlan === plan.id &&
                                        assignedPlan !== currentPlan && (
                                            <p className="text-muted-foreground mt-1 text-[11px]">
                                                Berasal dari override operator
                                                atau langganan, bukan penetapan
                                                langsung.
                                            </p>
                                        )}
                                </div>
                                <ul className="space-y-2 text-sm">
                                    <li className="flex items-center gap-2">
                                        <Check className="size-4 text-blue-600" />{' '}
                                        {plan.projects} proyek
                                    </li>
                                    <li className="flex items-center gap-2">
                                        <Check className="size-4 text-blue-600" />{' '}
                                        {bytes(plan.storage_bytes)} penyimpanan
                                    </li>
                                    <li className="flex items-center gap-2">
                                        <Check className="size-4 text-blue-600" />{' '}
                                        Kolaborasi{' '}
                                        {plan.collaboration
                                            ? 'aktif'
                                            : 'tidak tersedia'}
                                    </li>
                                </ul>
                            </article>
                        ))}
                </section>
            </main>
        </>
    );
}

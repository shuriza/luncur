import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Check, CreditCard, LoaderCircle } from 'lucide-react';
import { useState } from 'react';
import { dashboard } from '@/routes';
import { checkout as checkoutPlan, index as plansIndex } from '@/routes/plans';

type Plan = {
    id: string;
    label: string;
    projects: number;
    storage_bytes: number;
    collaboration: boolean;
    /** Whether this account may move to the plan. */
    purchasable: boolean;
};

type Billing = {
    provider: string | null;
    configured: boolean;
    takesPayment: boolean;
    notice: string;
};

type Props = {
    currentPlan: string;
    assignedPlan: string;
    paymentStatus: string | null;
    plans: Plan[];
    billing: Billing;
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
    billing,
}: Props) {
    const [pending, setPending] = useState<string | null>(null);

    /**
     * Start a plan change.
     *
     * With a real provider this leaves the application for a checkout page; the
     * manual provider records a request and returns here. Either way the request
     * is a normal Inertia visit, so a validation or configuration failure is
     * reported through the shared flash message rather than a silent no-op.
     */
    function choose(plan: Plan) {
        if (!plan.purchasable) return;

        router.post(
            checkoutPlan.url(),
            { plan: plan.id },
            {
                preserveScroll: true,
                onStart: () => setPending(plan.id),
                onFinish: () => setPending(null),
            },
        );
    }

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
                    {billing.notice}
                </div>
                <section className="grid gap-4 md:grid-cols-2">
                    {plans
                        .filter((plan) => plan.id !== 'legacy')
                        .map((plan) => {
                            const isCurrent = currentPlan === plan.id;

                            return (
                                <article
                                    key={plan.id}
                                    className={`luncur-card space-y-4 rounded-2xl p-5 ${isCurrent ? 'border-blue-500 ring-1 ring-blue-500' : ''}`}
                                >
                                    <div>
                                        <h2 className="font-display text-lg font-bold">
                                            {plan.label}
                                        </h2>
                                        <p className="text-muted-foreground mt-1 text-xs">
                                            {isCurrent
                                                ? 'Paket aktif'
                                                : 'Tersedia untuk paket ini'}
                                        </p>
                                        {isCurrent &&
                                            assignedPlan !== currentPlan && (
                                                <p className="text-muted-foreground mt-1 text-[11px]">
                                                    Berasal dari override
                                                    operator atau langganan,
                                                    bukan penetapan langsung.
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
                                            {bytes(plan.storage_bytes)}{' '}
                                            penyimpanan
                                        </li>
                                        <li className="flex items-center gap-2">
                                            <Check className="size-4 text-blue-600" />{' '}
                                            Kolaborasi{' '}
                                            {plan.collaboration
                                                ? 'aktif'
                                                : 'tidak tersedia'}
                                        </li>
                                    </ul>
                                    {plan.purchasable && (
                                        <button
                                            type="button"
                                            disabled={pending !== null}
                                            onClick={() => choose(plan)}
                                            className="luncur-focus inline-flex w-full items-center justify-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-60"
                                        >
                                            {pending === plan.id ? (
                                                <LoaderCircle className="size-4 animate-spin" />
                                            ) : null}
                                            {billing.takesPayment
                                                ? `Pilih ${plan.label}`
                                                : `Minta paket ${plan.label}`}
                                        </button>
                                    )}
                                </article>
                            );
                        })}
                </section>
            </main>
        </>
    );
}

Plans.layout = {
    breadcrumbs: [{ title: 'Paket', href: plansIndex() }],
};

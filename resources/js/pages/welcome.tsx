import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    Check,
    Code2,
    Eye,
    FileArchive,
    History,
    MessageCircle,
    Rocket,
    Sparkles,
    UploadCloud,
} from 'lucide-react';
import { motion, useReducedMotion } from 'motion/react';
import AppLogoIcon from '@/components/app-logo-icon';

export default function Welcome() {
    const reduceMotion = useReducedMotion();
    const { auth } = usePage().props;

    return (
        <>
            <Head title="Dari file jadi website" />
            <div className="min-h-screen overflow-hidden">
                <header className="relative z-20 mx-auto flex max-w-7xl items-center justify-between px-5 py-5 sm:px-8">
                    <Link href="/" className="flex items-center gap-3">
                        <span className="luncur-gradient flex size-10 items-center justify-center rounded-xl text-white shadow-[0_8px_22px_rgba(21,94,239,.28)]">
                            <AppLogoIcon className="size-7" />
                        </span>
                        <span>
                            <strong className="font-display block text-lg leading-5">
                                Luncur
                            </strong>
                            <small className="text-muted-foreground text-[11px]">
                                Dari file jadi website.
                            </small>
                        </span>
                    </Link>
                    <nav className="flex items-center gap-2 text-sm">
                        {auth.user ? (
                            <Link
                                href="/dashboard"
                                className="rounded-xl bg-blue-600 px-4 py-2.5 font-bold text-white shadow-sm hover:bg-blue-700"
                            >
                                Buka dashboard
                            </Link>
                        ) : (
                            <>
                                <Link
                                    href="/login"
                                    className="rounded-xl px-4 py-2.5 font-semibold hover:bg-white/70"
                                >
                                    Masuk
                                </Link>
                                <Link
                                    href="/register"
                                    className="rounded-xl bg-blue-600 px-4 py-2.5 font-bold text-white shadow-sm hover:bg-blue-700"
                                >
                                    Mulai gratis
                                </Link>
                            </>
                        )}
                    </nav>
                </header>

                <main>
                    <section className="relative mx-auto grid min-h-[76vh] max-w-7xl items-center gap-12 px-5 pt-12 pb-20 sm:px-8 lg:grid-cols-[1.02fr_.98fr] lg:pt-16">
                        <div className="pointer-events-none absolute top-0 -left-60 size-[520px] rounded-full bg-blue-300/20 blur-3xl" />
                        <motion.div
                            initial={
                                reduceMotion ? false : { opacity: 0, y: 18 }
                            }
                            animate={{ opacity: 1, y: 0 }}
                            transition={{ duration: 0.55 }}
                            className="relative z-10"
                        >
                            <span className="luncur-kicker">
                                <Sparkles className="size-3.5" /> publishing
                                yang sederhana
                            </span>
                            <h1 className="font-display mt-6 max-w-3xl text-5xl leading-[1.02] font-extrabold sm:text-6xl lg:text-[76px]">
                                Website siap tayang,{' '}
                                <span className="text-blue-600">
                                    tanpa ribet.
                                </span>
                            </h1>
                            <p className="text-muted-foreground mt-6 max-w-xl text-base leading-7 sm:text-lg">
                                Unggah HTML atau ZIP, dapatkan URL publik, lalu
                                kelola revisi dan konten dari satu ruang kerja
                                yang jelas.
                            </p>
                            <div className="mt-8 flex flex-wrap items-center gap-3">
                                <Link
                                    href={
                                        auth.user ? '/dashboard' : '/register'
                                    }
                                    className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-5 py-3 text-sm font-bold text-white shadow-[0_14px_35px_rgba(21,94,239,.23)] transition hover:-translate-y-0.5 hover:bg-blue-700"
                                >
                                    {auth.user
                                        ? 'Luncurkan proyek'
                                        : 'Buat akun gratis'}
                                    <ArrowRight className="size-4" />
                                </Link>
                                <a
                                    href="#cara-kerja"
                                    className="dark:bg-card/70 rounded-xl border bg-white/70 px-5 py-3 text-sm font-semibold shadow-sm backdrop-blur hover:bg-white"
                                >
                                    Lihat cara kerja
                                </a>
                            </div>
                            <div className="text-muted-foreground mt-8 flex flex-wrap gap-x-6 gap-y-2 text-xs">
                                {[
                                    'Tanpa kartu kredit',
                                    'HTML & ZIP',
                                    'Riwayat revisi',
                                ].map((item) => (
                                    <span
                                        key={item}
                                        className="inline-flex items-center gap-1.5"
                                    >
                                        <Check className="size-3.5 text-emerald-500" />
                                        {item}
                                    </span>
                                ))}
                            </div>
                        </motion.div>

                        <motion.div
                            initial={
                                reduceMotion ? false : { opacity: 0, x: 24 }
                            }
                            animate={{ opacity: 1, x: 0 }}
                            transition={{ duration: 0.65, delay: 0.08 }}
                            className="relative"
                        >
                            <div className="luncur-gradient luncur-grid absolute -inset-6 rotate-2 rounded-[36px] opacity-95 shadow-[0_35px_90px_rgba(21,94,239,.28)]" />
                            <div className="luncur-card relative overflow-hidden rounded-[28px] bg-white dark:bg-[#0c1730]">
                                <div className="flex items-center justify-between border-b px-5 py-4">
                                    <div className="flex items-center gap-2">
                                        <i className="size-2.5 rounded-full bg-blue-400" />
                                        <i className="size-2.5 rounded-full bg-amber-300" />
                                        <i className="size-2.5 rounded-full bg-emerald-400" />
                                    </div>
                                    <span className="rounded-full bg-emerald-50 px-2.5 py-1 text-[10px] font-bold text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">
                                        ● AKTIF
                                    </span>
                                </div>
                                <div className="grid min-h-[390px] grid-cols-[105px_1fr] sm:grid-cols-[145px_1fr]">
                                    <aside className="border-r bg-slate-50/80 p-3 dark:bg-slate-950/50">
                                        <div className="mb-4 flex items-center gap-2 text-[11px] font-bold text-blue-600">
                                            <FileArchive className="size-3.5" />{' '}
                                            FILE
                                        </div>
                                        {[
                                            'index.html',
                                            'style.css',
                                            'app.js',
                                            'assets/',
                                        ].map((file, index) => (
                                            <div
                                                key={file}
                                                className={`mb-1 rounded-lg px-2 py-2 text-[10px] ${index === 0 ? 'bg-blue-100 font-semibold text-blue-700 dark:bg-blue-950 dark:text-blue-300' : 'text-muted-foreground'}`}
                                            >
                                                {file}
                                            </div>
                                        ))}
                                    </aside>
                                    <div className="relative overflow-hidden bg-[#0b1428] p-5 font-mono text-[11px] leading-6 text-blue-100/75 sm:p-7 sm:text-xs">
                                        <span className="luncur-scan absolute inset-x-0 top-0 h-16 bg-gradient-to-b from-transparent via-blue-400/10 to-transparent" />
                                        <p>
                                            <span className="text-pink-300">
                                                &lt;section
                                            </span>{' '}
                                            class=
                                            <span className="text-amber-200">
                                                &quot;hero&quot;
                                            </span>
                                            <span className="text-pink-300">
                                                &gt;
                                            </span>
                                        </p>
                                        <p className="pl-4">
                                            <span className="text-pink-300">
                                                &lt;h1&gt;
                                            </span>
                                            Produk terbaikmu
                                            <span className="text-pink-300">
                                                &lt;/h1&gt;
                                            </span>
                                        </p>
                                        <p className="pl-4">
                                            <span className="text-pink-300">
                                                &lt;p&gt;
                                            </span>
                                            Siap diluncurkan.
                                            <span className="text-pink-300">
                                                &lt;/p&gt;
                                            </span>
                                        </p>
                                        <p className="pl-4">
                                            <span className="text-pink-300">
                                                &lt;a
                                            </span>{' '}
                                            href=
                                            <span className="text-amber-200">
                                                &quot;https://wa.me/...&quot;
                                            </span>
                                            <span className="text-pink-300">
                                                &gt;
                                            </span>
                                        </p>
                                        <p className="pl-8 text-emerald-300">
                                            Hubungi kami
                                        </p>
                                        <p className="pl-4">
                                            <span className="text-pink-300">
                                                &lt;/a&gt;
                                            </span>
                                        </p>
                                        <p>
                                            <span className="text-pink-300">
                                                &lt;/section&gt;
                                            </span>
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <div className="luncur-float dark:bg-card absolute -bottom-7 -left-5 flex items-center gap-3 rounded-2xl border bg-white p-4 shadow-xl">
                                <span className="flex size-10 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600 dark:bg-emerald-950">
                                    <Rocket className="size-5" />
                                </span>
                                <span>
                                    <small className="text-muted-foreground block text-[10px]">
                                        Deployment
                                    </small>
                                    <strong className="text-sm">
                                        Berhasil diluncurkan
                                    </strong>
                                </span>
                            </div>
                        </motion.div>
                    </section>

                    <section
                        id="cara-kerja"
                        className="dark:bg-card/35 border-y bg-white/65 py-20 backdrop-blur"
                    >
                        <div className="mx-auto max-w-7xl px-5 sm:px-8">
                            <div className="max-w-2xl">
                                <span className="luncur-kicker">
                                    Tiga langkah
                                </span>
                                <h2 className="font-display mt-4 text-3xl font-bold sm:text-4xl">
                                    Dari folder kerja ke URL publik.
                                </h2>
                                <p className="text-muted-foreground mt-3 text-sm leading-6">
                                    Alur yang sama untuk landing page, undangan,
                                    katalog, portofolio, dan dokumentasi.
                                </p>
                            </div>
                            <div className="mt-10 grid gap-4 md:grid-cols-3">
                                {[
                                    [
                                        UploadCloud,
                                        '01',
                                        'Unggah',
                                        'Pilih file HTML atau arsip ZIP dengan index.html. Struktur folder dan aset tetap dipertahankan.',
                                    ],
                                    [
                                        Eye,
                                        '02',
                                        'Preview',
                                        'Periksa tampilan website dalam preview yang aman sebelum membagikan URL.',
                                    ],
                                    [
                                        History,
                                        '03',
                                        'Perbarui',
                                        'Unggah revisi atau edit file teks. Setiap perubahan tersimpan sebagai deployment baru.',
                                    ],
                                ].map(([Icon, number, title, copy]) => (
                                    <div
                                        key={title as string}
                                        className="luncur-card group rounded-3xl p-6 transition hover:-translate-y-1 hover:border-blue-300"
                                    >
                                        <div className="flex items-center justify-between">
                                            <span className="flex size-12 items-center justify-center rounded-2xl bg-blue-50 text-blue-600 dark:bg-blue-950">
                                                <Icon className="size-6" />
                                            </span>
                                            <span className="font-display text-3xl font-extrabold text-blue-100 dark:text-blue-950">
                                                {number as string}
                                            </span>
                                        </div>
                                        <h3 className="font-display mt-6 text-xl font-bold">
                                            {title as string}
                                        </h3>
                                        <p className="text-muted-foreground mt-3 text-sm leading-6">
                                            {copy as string}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </section>

                    <section className="mx-auto max-w-7xl px-5 py-20 sm:px-8">
                        <div className="luncur-card luncur-grid overflow-hidden rounded-[32px] p-7 sm:p-10 lg:p-12">
                            <div className="grid gap-8 lg:grid-cols-[1fr_.9fr] lg:items-center">
                                <div>
                                    <span className="luncur-kicker">
                                        <MessageCircle className="size-3.5" />{' '}
                                        bekerja dengan alatmu
                                    </span>
                                    <h2 className="font-display mt-4 text-3xl font-bold sm:text-4xl">
                                        Website statis yang tetap berguna.
                                    </h2>
                                    <p className="text-muted-foreground mt-4 max-w-xl text-sm leading-7">
                                        Arahkan tombol ke WhatsApp, tanam Google
                                        Forms, atau gunakan Sheets dan Drive
                                        sebagai sumber kerja. Tanpa integrasi
                                        palsu dan tanpa mengunci data.
                                    </p>
                                </div>
                                <ul className="grid grid-cols-2 gap-3">
                                    {[
                                        {
                                            name: 'WhatsApp',
                                            href: 'https://wa.me/',
                                            note: 'Tautan kontak',
                                        },
                                        {
                                            name: 'Google Forms',
                                            href: 'https://forms.google.com/',
                                            note: 'Tanam formulir',
                                        },
                                        {
                                            name: 'Google Sheets',
                                            href: 'https://sheets.google.com/',
                                            note: 'Sumber data',
                                        },
                                        {
                                            name: 'Google Drive',
                                            href: 'https://drive.google.com/',
                                            note: 'Simpan berkas',
                                        },
                                    ].map((tool) => (
                                        <li key={tool.name}>
                                            <a
                                                href={tool.href}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="dark:bg-card/85 luncur-focus block rounded-2xl border bg-white/85 p-4 text-sm font-bold shadow-sm"
                                            >
                                                <Code2 className="mb-3 size-5 text-blue-600" />
                                                {tool.name}
                                                <span className="text-muted-foreground mt-0.5 block text-[10px] font-normal">
                                                    {tool.note}
                                                </span>
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </div>
                    </section>

                    <section className="px-5 pb-20 sm:px-8">
                        <div className="luncur-gradient luncur-grid mx-auto max-w-7xl rounded-[32px] px-6 py-14 text-center text-white shadow-[0_30px_80px_rgba(21,94,239,.22)]">
                            <h2 className="font-display text-3xl font-extrabold sm:text-4xl">
                                File kamu sudah siap?
                            </h2>
                            <p className="mx-auto mt-3 max-w-lg text-sm leading-6 text-blue-100">
                                Buat akun, unggah proyek, dan bagikan URL
                                pertamamu.
                            </p>
                            <Link
                                href={auth.user ? '/dashboard' : '/register'}
                                className="mt-7 inline-flex items-center gap-2 rounded-xl bg-white px-5 py-3 text-sm font-bold text-blue-700 hover:bg-blue-50"
                            >
                                Mulai meluncur <ArrowRight className="size-4" />
                            </Link>
                        </div>
                    </section>
                </main>

                <footer className="dark:bg-card/30 border-t bg-white/60">
                    <div className="text-muted-foreground mx-auto flex max-w-7xl flex-col gap-2 px-5 py-7 text-xs sm:flex-row sm:items-center sm:justify-between sm:px-8">
                        <span>
                            © {new Date().getFullYear()} Luncur. Dari file jadi
                            website.
                        </span>
                        <span>Laravel 13 · React · Inertia</span>
                    </div>
                </footer>
            </div>
        </>
    );
}

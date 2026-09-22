import { Check, Copy, Link2, MessageCircle } from 'lucide-react';
import { useState } from 'react';

/**
 * Builds shareable integration snippets from validated input.
 *
 * These are plain links and embed URLs. No OAuth, no API connection, and no
 * fake success state: if the input is not valid the snippet is not produced.
 */
export default function IntegrationGenerator() {
    const [phone, setPhone] = useState('');
    const [message, setMessage] = useState('');
    const [formUrl, setFormUrl] = useState('');
    const [copied, setCopied] = useState<string | null>(null);

    const normalizedPhone = phone.replace(/[^\d]/g, '');
    const phoneValid =
        normalizedPhone.length >= 8 && normalizedPhone.length <= 15;

    const waUrl = phoneValid
        ? `https://wa.me/${normalizedPhone}${
              message.trim() === ''
                  ? ''
                  : `?text=${encodeURIComponent(message.trim())}`
          }`
        : null;

    const formValid =
        /^https:\/\/docs\.google\.com\/forms\/[A-Za-z0-9_\-/]+$/i.test(
            formUrl.trim(),
        );
    const embedUrl = formValid
        ? formUrl.trim().replace(/\/viewform.*$/, '/viewform?embedded=true')
        : null;

    async function copy(key: string, value: string) {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(key);
            window.setTimeout(() => setCopied(null), 2000);
        } catch {
            setCopied(null);
        }
    }

    function snippet(label: string, key: string, value: string) {
        return (
            <div className="space-y-1.5">
                <p className="text-xs font-semibold">{label}</p>
                <div className="flex flex-wrap items-center gap-2">
                    <code className="bg-muted min-w-0 flex-1 truncate rounded-lg px-2 py-1.5 font-mono text-[10px]">
                        {value}
                    </code>
                    <button
                        type="button"
                        onClick={() => void copy(key, value)}
                        className="inline-flex items-center gap-1 rounded-lg border px-2 py-1 text-[10px] font-semibold"
                    >
                        {copied === key ? (
                            <Check className="size-3" />
                        ) : (
                            <Copy className="size-3" />
                        )}
                        {copied === key ? 'Tersalin' : 'Salin'}
                    </button>
                </div>
            </div>
        );
    }

    return (
        <section
            id="integrasi"
            aria-labelledby="integrasi-title"
            className="scroll-mt-6"
        >
            <span className="luncur-kicker">Peralatan</span>
            <h2
                id="integrasi-title"
                className="font-display mt-3 text-2xl font-bold"
            >
                Tautan siap tempel.
            </h2>
            <p className="text-muted-foreground mt-2 text-sm">
                Luncur membuat tautan dan embed dari data yang Anda isi. Tidak
                ada koneksi API atau izin akun yang diambil.
            </p>

            <div className="mt-5 grid gap-4 lg:grid-cols-2">
                <div className="luncur-card space-y-3 rounded-2xl p-5">
                    <h3 className="flex items-center gap-2 text-sm font-bold">
                        <MessageCircle className="size-4 text-blue-600" />{' '}
                        Tombol WhatsApp
                    </h3>
                    <label className="block text-xs font-semibold">
                        Nomor WhatsApp
                        <input
                            value={phone}
                            onChange={(event) => setPhone(event.target.value)}
                            inputMode="tel"
                            placeholder="628123456789"
                            className="mt-1 w-full rounded-lg border px-2 py-1.5 font-normal"
                        />
                    </label>
                    <label className="block text-xs font-semibold">
                        Pesan awal (opsional)
                        <textarea
                            value={message}
                            onChange={(event) => setMessage(event.target.value)}
                            rows={2}
                            className="mt-1 w-full rounded-lg border px-2 py-1.5 font-normal"
                        />
                    </label>
                    {phone !== '' && !phoneValid && (
                        <p className="text-[11px] text-red-600">
                            Nomor harus 8–15 digit setelah karakter non-angka
                            dihapus.
                        </p>
                    )}
                    {waUrl !== null ? (
                        snippet('Tautan wa.me', 'wa', waUrl)
                    ) : (
                        <p className="text-muted-foreground text-[11px]">
                            Isi nomor yang valid untuk melihat tautannya.
                        </p>
                    )}
                </div>

                <div className="luncur-card space-y-3 rounded-2xl p-5">
                    <h3 className="flex items-center gap-2 text-sm font-bold">
                        <Link2 className="size-4 text-blue-600" /> Embed Google
                        Forms
                    </h3>
                    <label className="block text-xs font-semibold">
                        URL formulir
                        <input
                            value={formUrl}
                            onChange={(event) => setFormUrl(event.target.value)}
                            placeholder="https://docs.google.com/forms/d/e/…/viewform"
                            className="mt-1 w-full rounded-lg border px-2 py-1.5 font-normal"
                        />
                    </label>
                    {formUrl !== '' && !formValid && (
                        <p className="text-[11px] text-red-600">
                            Hanya URL docs.google.com/forms yang diterima.
                        </p>
                    )}
                    {embedUrl !== null ? (
                        snippet(
                            'Kode embed',
                            'form',
                            `<iframe src="${embedUrl}" width="100%" height="640" loading="lazy" title="Formulir"></iframe>`,
                        )
                    ) : (
                        <p className="text-muted-foreground text-[11px]">
                            Tempel URL formulir untuk membuat kode embed.
                        </p>
                    )}
                    <p className="text-muted-foreground text-[10px] leading-4">
                        Respons formulir tetap tersimpan di akun Google Anda.
                        Luncur hanya menyediakan kode embed.
                    </p>
                </div>
            </div>
        </section>
    );
}

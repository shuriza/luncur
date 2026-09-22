import { ArrowUpRight, Download, Rocket } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

type Template = {
    id: string;
    name: string;
    category: string;
    headline: string;
    description: string;
    section: string;
    detail: string;
    about: string;
    action: string;
    items: { title: string; text: string }[];
};

type Personalization = {
    name: string;
    headline: string;
    description: string;
    accent: string;
    contact: string;
    image: string;
    detail: string;
    about: string;
    items: Template['items'];
};

const templates: Template[] = [
    {
        id: 'creator',
        name: 'Studio Reka',
        category: 'Portofolio kreator',
        headline: 'Ide yang terasa. Karya yang bercerita.',
        description:
            'Saya merancang identitas visual dan pengalaman digital yang dekat dengan manusia. Mari wujudkan cerita berikutnya bersama.',
        section: 'Yang bisa kita buat bersama',
        detail: 'Desain visual · Identitas merek · Website',
        about: 'Saya percaya desain yang baik dimulai dari mendengarkan. Dari riset dan sketsa hingga hasil akhir, setiap keputusan dibuat untuk menyampaikan pesan dengan jernih.',
        action: 'Diskusikan proyek',
        items: [
            {
                title: 'Identitas visual',
                text: 'Logo, warna, dan panduan visual yang membantu sebuah merek tampil konsisten di setiap pertemuan.',
            },
            {
                title: 'Cerita digital',
                text: 'Website yang menghubungkan pesan, tampilan, dan kebutuhan pengunjung dalam pengalaman yang sederhana.',
            },
            {
                title: 'Konten kreatif',
                text: 'Ilustrasi dan materi kampanye untuk membawa gagasan ke layar, cetak, dan ruang sehari-hari.',
            },
        ],
    },
    {
        id: 'food',
        name: 'Dapur Sore',
        category: 'Usaha kuliner',
        headline: 'Rasa rumahan untuk jeda yang istimewa.',
        description:
            'Camilan hangat dan hidangan sederhana untuk dinikmati bersama. Pilih menu favoritmu, lalu hubungi kami untuk ketersediaan dan pemesanan.',
        section: 'Pilihan dari dapur',
        detail: 'Pesan terlebih dahulu · Pengambilan sesuai kesepakatan',
        about: 'Pesanan disiapkan sesuai jadwal yang disepakati. Sampaikan jumlah pesanan, tanggal pengambilan, dan kebutuhan alergi sebelum memesan. Harga serta ongkos kirim dikonfirmasi melalui kontak kami.',
        action: 'Tanyakan menu & pesan',
        items: [
            {
                title: 'Risol sayur',
                text: 'Kulit renyah dengan isian sayur lembut. Pilihan camilan untuk teman ngobrol dan sajian pertemuan.',
            },
            {
                title: 'Nasi ayam rumahan',
                text: 'Nasi, ayam berbumbu, dan sayuran dalam satu porsi. Sambal disajikan terpisah sesuai permintaan.',
            },
            {
                title: 'Paket berbagi',
                text: 'Kombinasi camilan untuk dinikmati bersama. Konsultasikan isi dan jumlah sesuai kebutuhan acaramu.',
            },
        ],
    },
    {
        id: 'company',
        name: 'Ruang Tumbuh',
        category: 'Profil perusahaan',
        headline: 'Mitra untuk langkah bisnis berikutnya.',
        description:
            'Kami membantu bisnis menyusun arah, merapikan proses, dan membangun kehadiran digital. Mulai dari kebutuhan nyata, menuju hasil yang bisa digunakan.',
        section: 'Layanan kami',
        detail: 'Konsultasi awal · Ruang lingkup jelas · Kolaborasi terbuka',
        about: 'Setiap kerja sama dimulai dengan memahami tantangan Anda. Kami menyusun ruang lingkup dan jadwal bersama, membagikan perkembangan secara berkala, lalu menyerahkan hasil beserta panduan penggunaannya.',
        action: 'Jadwalkan percakapan',
        items: [
            {
                title: 'Strategi bisnis',
                text: 'Memetakan kebutuhan pelanggan, prioritas tim, dan rencana kerja agar langkah berikutnya lebih terarah.',
            },
            {
                title: 'Pengalaman digital',
                text: 'Merancang website informatif dan materi komunikasi yang memudahkan pelanggan memahami layanan Anda.',
            },
            {
                title: 'Pendampingan tim',
                text: 'Sesi kerja bersama untuk menyederhanakan proses dan memastikan solusi dapat dijalankan secara mandiri.',
            },
        ],
    },
    {
        id: 'event',
        name: 'Temu Ide',
        category: 'Acara & komunitas',
        headline: 'Bertemu. Berbagi. Mulai sesuatu.',
        description:
            'Ruang pertemuan untuk orang-orang yang ingin belajar lewat percakapan dan praktik. Bawa rasa ingin tahu, pulang dengan perspektif baru.',
        section: 'Alur pertemuan',
        detail: 'Jadwal dan lokasi: hubungi penyelenggara untuk sesi berikutnya.',
        about: 'Terbuka bagi peserta dengan berbagai latar belakang. Hubungi penyelenggara untuk jadwal, lokasi, biaya, ketersediaan tempat, dan kebutuhan aksesibilitas. Pendaftaran dikonfirmasi langsung oleh penyelenggara.',
        action: 'Info & pendaftaran',
        items: [
            {
                title: '01 / Saling mengenal',
                text: 'Pembukaan dan perkenalan singkat. Ceritakan hal yang sedang kamu kerjakan dan yang ingin kamu pelajari.',
            },
            {
                title: '02 / Belajar lewat praktik',
                text: 'Sesi eksplorasi bersama untuk mencoba pendekatan baru. Diskusi terbuka, bukan hanya presentasi satu arah.',
            },
            {
                title: '03 / Melanjutkan percakapan',
                text: 'Berbagi hasil, merangkum pelajaran, dan saling bertukar kontak atas persetujuan masing-masing.',
            },
        ],
    },
];

// This encoder is used only in HTML text and quoted HTML attributes, never JS/CSS.
function escapeHtml(value: string) {
    return value.replace(
        /[&<>"']/g,
        (character) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[character]!,
    );
}

function contactUrl(value: string): string | null {
    if (!value.trim()) return '';
    try {
        const url = new URL(value.trim());
        if (
            !['http:', 'https:'].includes(url.protocol) ||
            !url.hostname ||
            url.username ||
            url.password
        )
            return null;
        if (url.hostname === 'wa.me' || url.hostname.endsWith('.wa.me')) {
            if (
                url.hostname !== 'wa.me' ||
                url.protocol !== 'https:' ||
                url.port ||
                !/^\/[1-9]\d{7,14}$/.test(url.pathname)
            )
                return null;
        }
        return url.href;
    } catch {
        return null;
    }
}

const templateStyle = `
*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;background:#f5f7fc;color:#17223a;font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;line-height:1.6;overflow-wrap:anywhere}a{color:inherit}a:focus-visible{outline:3px solid var(--accent);outline-offset:5px}.skip{position:absolute;left:16px;top:-80px}.skip:focus{top:12px;background:white;padding:12px;z-index:2}.wrap{max-width:1120px;margin:auto;padding:0 28px}nav{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:26px 0;border-bottom:1px solid #dbe1ed}nav b{font-size:20px}nav div{display:flex;flex-wrap:wrap;gap:18px}nav a{text-decoration:none;font-size:14px}.hero{display:grid;grid-template-columns:1.25fr 1fr;gap:48px;align-items:center;padding:80px 0 64px}.eyebrow{font-size:12px;font-weight:750;letter-spacing:.14em;text-transform:uppercase}.marker{display:inline-block;width:10px;height:10px;border-radius:50%;background:var(--accent);margin-right:9px}h1{font-size:clamp(36px,5.5vw,72px);line-height:1.07;letter-spacing:-.05em;margin:22px 0}h2{font-size:clamp(26px,3vw,38px);line-height:1.2;letter-spacing:-.03em}h3{font-size:21px;line-height:1.3}p{white-space:pre-line;color:#4c5870}.lead{font-size:18px;max-width:660px}.detail{font-size:13px;padding-top:14px;border-top:1px solid #dbe1ed}.button{display:inline-flex;align-items:center;justify-content:center;padding:14px 22px;border-radius:999px;background:#17223a;color:white;text-decoration:none;font-size:14px;font-weight:650;margin:12px 8px 12px 0}.button.secondary{background:white;color:#17223a;border:1px solid #dbe1ed}.visual{aspect-ratio:4/5;border-radius:32px;background:#e9eefb;overflow:hidden;position:relative;border:1px solid #dbe1ed}.visual img{width:100%;height:100%;object-fit:cover}.visual svg{display:block;width:100%;height:100%;color:var(--accent)}section.content{padding:54px 0;border-top:1px solid #dbe1ed}.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;margin-top:30px}.card{padding:28px;background:white;border:1px solid #dbe1ed;border-radius:22px}.card .number{font-size:13px;font-weight:700;border-bottom:3px solid var(--accent);display:inline-block;padding-bottom:8px}.split{display:grid;grid-template-columns:1fr 1.5fr;gap:48px}.contact{background:#17223a;color:white;border-radius:28px;padding:36px;margin:32px 0}.contact p{color:#d1daec}.contact .button{background:white;color:#17223a}footer{display:flex;justify-content:space-between;gap:24px;padding:32px 0;font-size:12px;color:#4c5870}.food{background:#fbf8f2}.food h1,.food h2{font-family:Georgia,serif;letter-spacing:-.04em}.food .visual{border-radius:160px 160px 28px 28px}.company .visual{border-radius:8px}.company .card{border-radius:8px;border-top:4px solid var(--accent)}.event .visual{aspect-ratio:1;border-radius:50%}.event h1{text-transform:uppercase}.event .card{background:#17223a;color:white}.event .card p{color:#d1daec}@media(max-width:720px){.wrap{padding:0 20px}nav{align-items:flex-start}nav div{gap:10px}.hero{grid-template-columns:1fr;gap:28px;padding:44px 0}.visual{aspect-ratio:16/10;max-height:380px}.event .visual{max-width:350px;width:100%;margin:auto}.grid,.split{grid-template-columns:1fr;gap:16px}.card{padding:22px}section.content{padding:36px 0}.contact{padding:26px}footer{flex-direction:column;gap:8px}}@media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}}
`;

function templateDocument(
    template: Template,
    values: Personalization,
    contact: string,
) {
    const text = escapeHtml;
    const accent = /^#[\da-f]{6}$/i.test(values.accent)
        ? values.accent
        : '#155eef';
    const artwork =
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 500" aria-hidden="true"><rect width="400" height="500" fill="#e9eefb"/><circle cx="200" cy="200" r="140" fill="currentColor"/><path d="M60 390 200 150 340 390Z" fill="#fff" fill-opacity=".86"/><circle cx="200" cy="295" r="60" fill="#17223a"/><path d="M40 440H360M40 460H260" stroke="#17223a" stroke-width="4"/></svg>';
    const image =
        /^data:image\/(png|jpeg|webp);base64,[A-Za-z0-9+/=]+$/.test(
            values.image,
        ) && values.image.length <= 1_500_000
            ? `<img src="${text(values.image)}" alt="${text(values.name)}" width="800" height="1000">`
            : artwork;
    const action = contact
        ? `<a class="button" href="${text(contact)}" target="_blank" rel="noopener noreferrer">${text(template.action)} ↗</a>`
        : '';
    return `<!doctype html>
<html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="generator" content="Luncur Templates 2.0.0"><meta name="luncur-template" content="${template.id}@2.0.0"><meta name="description" content="${text(values.description)}"><title>${text(values.name)}</title><style>:root{--accent:${accent}}${templateStyle}</style></head>
<body class="${template.id}"><a class="skip" href="#utama">Lewati navigasi</a><div class="wrap"><nav aria-label="Navigasi utama"><b>${text(values.name)}</b><div><a href="#pilihan">${text(template.section)}</a><a href="#tentang">Tentang</a><a href="#kontak">Kontak</a></div></nav><main id="utama"><header class="hero"><div><span class="eyebrow"><span class="marker"></span>${text(template.category)}</span><h1>${text(values.headline)}</h1><p class="lead">${text(values.description)}</p>${action}<a class="button secondary" href="#pilihan">Jelajahi lebih lanjut ↓</a><p class="detail">${text(values.detail)}</p></div><div class="visual">${image}</div></header><section class="content" id="pilihan"><span class="eyebrow">Kenali lebih dekat</span><h2>${text(template.section)}</h2><div class="grid">${values.items.map((item, index) => `<article class="card"><span class="number">0${index + 1}</span><h3>${text(item.title)}</h3><p>${text(item.text)}</p></article>`).join('')}</div></section><section class="content split" id="tentang"><div><span class="eyebrow">Tentang</span><h2>${text(values.name)}</h2></div><p class="lead">${text(values.about)}</p></section><section class="contact" id="kontak"><span class="eyebrow">Mari terhubung</span><h2>${text(template.action)}</h2><p>${contact ? 'Klik tautan di bawah untuk melanjutkan percakapan atau pendaftaran di layanan tujuan.' : 'Informasi kontak belum dicantumkan.'}</p>${action}<p>${text(values.detail)}</p></section></main><footer><span>${text(values.name)}</span><span>Dibuat dengan Luncur · <a href="#utama">Kembali ke atas ↑</a></span></footer></div></body></html>`;
}

const fieldClass =
    'luncur-focus bg-background mt-1 w-full min-w-0 rounded-lg border px-3 py-2 text-sm font-normal';
const buttonClass =
    'luncur-focus inline-flex items-center justify-center gap-2 rounded-xl px-4 py-3 text-sm font-bold disabled:cursor-not-allowed disabled:opacity-50';

export default function TemplateGallery({
    onSelect,
}: {
    onSelect: (file: File, name: string) => void;
}) {
    const [selected, setSelected] = useState<Template | null>(null);
    const [values, setValues] = useState<Personalization | null>(null);
    const [imageError, setImageError] = useState('');
    const [readingImage, setReadingImage] = useState(false);
    const imageRequest = useRef(0);
    const returnFocus = useRef<HTMLButtonElement | null>(null);
    const contact = contactUrl(values?.contact ?? '');
    const valid =
        values &&
        values.name.trim() &&
        values.headline.trim() &&
        values.description.trim() &&
        contact !== null &&
        !readingImage;
    const html = useMemo(
        () =>
            selected && values
                ? templateDocument(selected, values, contact ?? '')
                : '',
        [selected, values, contact],
    );

    function change(
        key:
            | 'name'
            | 'headline'
            | 'description'
            | 'accent'
            | 'contact'
            | 'detail'
            | 'about',
        value: string,
    ) {
        setValues((current) =>
            current ? { ...current, [key]: value } : current,
        );
    }

    async function loadImage(file?: File) {
        const request = ++imageRequest.current;
        setImageError('');
        setReadingImage(false);
        if (!file) return;
        if (
            !['image/png', 'image/jpeg', 'image/webp'].includes(file.type) ||
            file.size > 1_048_576
        ) {
            setImageError('Gunakan PNG, JPG, atau WebP maksimal 1 MB.');
            return;
        }
        setReadingImage(true);
        let bitmap: ImageBitmap | undefined;
        try {
            bitmap = await createImageBitmap(file);
            if (bitmap.width > 4096 || bitmap.height > 4096)
                throw new Error('dimensions');
            const scale = Math.min(
                1,
                1400 / Math.max(bitmap.width, bitmap.height),
            );
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            const context = canvas.getContext('2d');
            if (!context) throw new Error('canvas');
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const image = canvas.toDataURL('image/webp', 0.85);
            if (image.length > 1_500_000) throw new Error('size');
            if (request === imageRequest.current)
                setValues((current) =>
                    current ? { ...current, image } : current,
                );
        } catch {
            if (request === imageRequest.current)
                setImageError(
                    'Gambar tidak dapat dibaca. Gunakan gambar hingga 4096 × 4096 piksel; coba ukuran lebih kecil.',
                );
        } finally {
            bitmap?.close();
            if (request === imageRequest.current) setReadingImage(false);
        }
    }

    function download() {
        if (!valid) return;
        const url = URL.createObjectURL(
            new Blob([html], { type: 'text/html;charset=utf-8' }),
        );
        const link = document.createElement('a');
        link.href = url;
        link.download = 'index.html';
        link.click();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    return (
        <section
            id="templates"
            aria-labelledby="templates-title"
            className="scroll-mt-6"
        >
            <span className="luncur-kicker">Titik mulai</span>
            <h2
                id="templates-title"
                className="font-display mt-3 text-2xl font-bold"
            >
                Tidak harus mulai dari nol.
            </h2>
            <p className="text-muted-foreground mt-2 text-sm">
                Empat template lengkap, satu file HTML. Sesuaikan isi contoh
                sebelum digunakan; tanpa CDN atau formulir semu.
            </p>
            <Dialog
                open={selected !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        imageRequest.current++;
                        setSelected(null);
                    }
                }}
            >
                <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    {templates.map((template, index) => (
                        <DialogTrigger asChild key={template.id}>
                            <button
                                type="button"
                                onClick={(event) => {
                                    returnFocus.current = event.currentTarget;
                                    imageRequest.current++;
                                    setReadingImage(false);
                                    setImageError('');
                                    setSelected(template);
                                    setValues({
                                        name: template.name,
                                        headline: template.headline,
                                        description: template.description,
                                        accent: '#155eef',
                                        contact: '',
                                        image: '',
                                        detail: template.detail,
                                        about: template.about,
                                        items: template.items.map((item) => ({
                                            ...item,
                                        })),
                                    });
                                }}
                                className="luncur-card luncur-focus group overflow-hidden rounded-3xl text-left transition hover:border-blue-300"
                            >
                                <div
                                    className={`luncur-grid flex min-h-44 flex-col justify-between p-5 ${index % 2 === 0 ? 'bg-blue-600 text-white' : 'bg-blue-50 text-blue-950 dark:bg-blue-950 dark:text-blue-50'}`}
                                >
                                    <span className="text-xs font-bold tracking-widest uppercase">
                                        {template.category}
                                    </span>
                                    <strong className="font-display mt-6 text-2xl leading-tight font-bold">
                                        {template.headline}
                                    </strong>
                                </div>
                                <div className="flex items-center justify-between gap-3 p-5">
                                    <span className="text-sm font-bold">
                                        Personalisasi template
                                    </span>
                                    <ArrowUpRight
                                        aria-hidden="true"
                                        className="size-5 shrink-0 text-blue-600"
                                    />
                                </div>
                            </button>
                        </DialogTrigger>
                    ))}
                </div>
                <DialogContent
                    className="max-h-[92dvh] overflow-y-auto rounded-2xl p-4 sm:max-w-6xl sm:p-6"
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        returnFocus.current?.focus();
                    }}
                >
                    <DialogTitle className="font-display pr-8 text-xl">
                        {selected?.category}
                    </DialogTitle>
                    <DialogDescription>
                        Pratinjau, unduhan, dan file yang digunakan identik.
                        Font sistem dan ilustrasi tersedia tanpa koneksi. Tautan
                        eksternal dinonaktifkan di pratinjau sandbox.
                    </DialogDescription>
                    {values && selected && (
                        <div className="grid min-w-0 gap-5 lg:grid-cols-[340px_minmax(0,1fr)]">
                            <div className="min-w-0 space-y-3 lg:max-h-[60dvh] lg:overflow-y-auto lg:pr-2">
                                <label className="block text-xs font-semibold">
                                    Nama situs
                                    <input
                                        className={fieldClass}
                                        value={values.name}
                                        maxLength={80}
                                        required
                                        onChange={(event) =>
                                            change('name', event.target.value)
                                        }
                                    />
                                </label>
                                <label className="block text-xs font-semibold">
                                    Judul utama
                                    <input
                                        className={fieldClass}
                                        value={values.headline}
                                        maxLength={180}
                                        required
                                        onChange={(event) =>
                                            change(
                                                'headline',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </label>
                                <label className="block text-xs font-semibold">
                                    Deskripsi
                                    <textarea
                                        className={fieldClass}
                                        rows={3}
                                        value={values.description}
                                        maxLength={800}
                                        required
                                        onChange={(event) =>
                                            change(
                                                'description',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </label>
                                <label className="flex items-center justify-between gap-3 text-xs font-semibold">
                                    Warna aksen
                                    <input
                                        type="color"
                                        value={values.accent}
                                        className="luncur-focus h-9 w-16 rounded border p-1"
                                        onChange={(event) =>
                                            change('accent', event.target.value)
                                        }
                                    />
                                </label>
                                <label className="block text-xs font-semibold">
                                    Tautan kontak (opsional)
                                    <input
                                        className={fieldClass}
                                        type="url"
                                        placeholder="https://wa.me/6281234567890"
                                        value={values.contact}
                                        maxLength={2048}
                                        aria-invalid={contact === null}
                                        aria-describedby="template-contact-help"
                                        onChange={(event) =>
                                            change(
                                                'contact',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </label>
                                <p
                                    id="template-contact-help"
                                    className={`text-xs ${contact === null ? 'text-red-600' : 'text-muted-foreground'}`}
                                >
                                    {contact === null
                                        ? 'Masukkan URL http(s) tanpa kredensial. WhatsApp: https://wa.me/ diikuti 8–15 digit nomor internasional.'
                                        : 'Gunakan URL http(s) atau wa.me milikmu. Tanpa tautan, tombol kontak tidak ditampilkan.'}
                                </p>
                                <label className="block text-xs font-semibold">
                                    Gambar (opsional)
                                    <input
                                        type="file"
                                        accept="image/png,image/jpeg,image/webp"
                                        className={`${fieldClass} file:mr-2 file:rounded file:border-0 file:bg-blue-50 file:px-2 file:py-1 file:text-blue-800`}
                                        aria-describedby="template-image-help"
                                        onChange={(event) => {
                                            void loadImage(
                                                event.target.files?.[0],
                                            );
                                            event.target.value = '';
                                        }}
                                    />
                                </label>
                                <p
                                    id="template-image-help"
                                    className="text-muted-foreground text-xs"
                                >
                                    PNG/JPG/WebP ≤ 1 MB, ≤ 4096 × 4096 px.
                                    Disematkan ke HTML; tidak diunggah terpisah.
                                </p>
                                {readingImage && (
                                    <p role="status" className="text-xs">
                                        Memproses gambar…
                                    </p>
                                )}
                                {imageError && (
                                    <p
                                        role="alert"
                                        className="text-xs text-red-600"
                                    >
                                        {imageError}
                                    </p>
                                )}
                                {(values.image || readingImage) && (
                                    <button
                                        type="button"
                                        className="luncur-focus text-xs font-semibold underline"
                                        onClick={() => {
                                            imageRequest.current++;
                                            setReadingImage(false);
                                            setImageError('');
                                            setValues({ ...values, image: '' });
                                        }}
                                    >
                                        Gunakan ilustrasi bawaan
                                    </button>
                                )}
                                <details className="rounded-xl border p-3">
                                    <summary className="luncur-focus cursor-pointer text-xs font-bold">
                                        Isi bagian & informasi tambahan
                                    </summary>
                                    <div className="mt-3 space-y-3">
                                        <label className="block text-xs font-semibold">
                                            Informasi singkat / jadwal & lokasi
                                            <textarea
                                                className={fieldClass}
                                                rows={2}
                                                value={values.detail}
                                                maxLength={400}
                                                onChange={(event) =>
                                                    change(
                                                        'detail',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </label>
                                        <label className="block text-xs font-semibold">
                                            Tentang / cara memesan
                                            <textarea
                                                className={fieldClass}
                                                rows={4}
                                                value={values.about}
                                                maxLength={1200}
                                                onChange={(event) =>
                                                    change(
                                                        'about',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </label>
                                        {values.items.map((item, index) => (
                                            <fieldset
                                                className="space-y-2 rounded-lg border p-2"
                                                key={index}
                                            >
                                                <legend className="px-1 text-xs font-bold">
                                                    Bagian {index + 1}
                                                </legend>
                                                <label className="block text-xs">
                                                    Judul
                                                    <input
                                                        className={fieldClass}
                                                        value={item.title}
                                                        maxLength={100}
                                                        onChange={(event) =>
                                                            setValues({
                                                                ...values,
                                                                items: values.items.map(
                                                                    (
                                                                        entry,
                                                                        i,
                                                                    ) =>
                                                                        i ===
                                                                        index
                                                                            ? {
                                                                                  ...entry,
                                                                                  title: event
                                                                                      .target
                                                                                      .value,
                                                                              }
                                                                            : entry,
                                                                ),
                                                            })
                                                        }
                                                    />
                                                </label>
                                                <label className="block text-xs">
                                                    Isi
                                                    <textarea
                                                        className={fieldClass}
                                                        rows={3}
                                                        value={item.text}
                                                        maxLength={600}
                                                        onChange={(event) =>
                                                            setValues({
                                                                ...values,
                                                                items: values.items.map(
                                                                    (
                                                                        entry,
                                                                        i,
                                                                    ) =>
                                                                        i ===
                                                                        index
                                                                            ? {
                                                                                  ...entry,
                                                                                  text: event
                                                                                      .target
                                                                                      .value,
                                                                              }
                                                                            : entry,
                                                                ),
                                                            })
                                                        }
                                                    />
                                                </label>
                                            </fieldset>
                                        ))}
                                    </div>
                                </details>
                                {(!values.name.trim() ||
                                    !values.headline.trim() ||
                                    !values.description.trim()) && (
                                    <p
                                        role="status"
                                        className="text-xs text-red-600"
                                    >
                                        Nama, judul, dan deskripsi wajib diisi.
                                    </p>
                                )}
                            </div>
                            <iframe
                                title={`Pratinjau ${selected.category}`}
                                srcDoc={html}
                                sandbox=""
                                referrerPolicy="no-referrer"
                                className="h-[55dvh] min-h-80 w-full rounded-xl border bg-white lg:h-[60dvh]"
                            />
                        </div>
                    )}
                    <div className="flex flex-col gap-2 sm:flex-row sm:justify-end">
                        <button
                            type="button"
                            className={`${buttonClass} border`}
                            disabled={!valid}
                            onClick={download}
                        >
                            <Download aria-hidden="true" className="size-4" />
                            Unduh HTML
                        </button>
                        <button
                            type="button"
                            className={`${buttonClass} bg-blue-600 text-white hover:bg-blue-700`}
                            disabled={!valid}
                            onClick={() => {
                                if (!valid || !values) return;
                                onSelect(
                                    new File([html], 'index.html', {
                                        type: 'text/html',
                                    }),
                                    values.name.trim(),
                                );
                                imageRequest.current++;
                                setSelected(null);
                            }}
                        >
                            <Rocket aria-hidden="true" className="size-4" />
                            Gunakan template
                        </button>
                    </div>
                </DialogContent>
            </Dialog>
        </section>
    );
}

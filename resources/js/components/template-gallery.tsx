import { ArrowUpRight, Rocket } from 'lucide-react';
import { useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

const templateStyle = `
*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;background:#f4f7ff;color:#142040;font-family:system-ui,sans-serif}main{max-width:1050px;margin:auto;padding:42px 34px 90px}nav{display:flex;align-items:center;justify-content:space-between;gap:20px;padding-bottom:22px;border-bottom:1px solid #dce4f2}nav b{font-size:18px}nav a{color:inherit;font-size:13px;text-decoration:none}h1{max-width:850px;margin:100px 0 28px;font:600 clamp(44px,9vw,98px)/1.02 Georgia,serif;letter-spacing:-2px}h1 em{color:#155eef;font-weight:400}p{max-width:640px;color:#62708c;font-size:17px;line-height:1.75}.button{display:inline-block;margin:25px 0;padding:14px 23px;border-radius:40px;background:#155eef;color:white;font-size:13px;text-decoration:none}section{margin-top:70px;padding-top:30px;border-top:1px solid #dce4f2}h2{font:500 32px Georgia,serif}footer{margin-top:90px;color:#62708c;font-size:12px}@media(max-width:600px){main{padding:28px 22px 60px}h1{margin-top:65px}}@media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}}
`;

const templates = [
    {
        name: 'Portofolio kreator',
        category: 'Portofolio',
        headline: 'Karya yang bicara.',
        description: 'Portofolio personal untuk karya terbaikmu.',
        html: '<nav><b>studio.</b><a href="#tentang">Tentang saya ↗</a></nav><h1>Karya sederhana.<br><em>Dampak bermakna.</em></h1><p>Setiap ide punya cerita. Ini adalah ruang untuk membagikan perjalanan, karya, dan hal-hal yang saya buat dengan sepenuh hati.</p><a class="button" href="#karya">Jelajahi karya ↓</a><section id="karya"><h2>Ruang karya</h2><p>Portofolio ini siap diisi dengan proyek pilihan. Tambahkan gambar, cerita proses, dan tautan hasil karyamu.</p></section><section id="tentang"><h2>Halo, senang bertemu.</h2><p>Saya seorang kreator yang suka mengubah ide menjadi pengalaman yang bisa dinikmati banyak orang.</p></section>',
    },
    {
        name: 'Dapur rumahan',
        category: 'Usaha kecil',
        headline: 'Usaha kecil, peluang besar.',
        description: 'Etalase sederhana untuk produk andalanmu.',
        html: '<nav><b>Dapur Rumahan</b><a href="#menu">Lihat menu ↗</a></nav><h1>Rasa rumahan.<br><em>Cerita istimewa.</em></h1><p>Dibuat dengan hati, dinikmati bersama. Hidangan hangat untuk menemani momen sederhana yang paling berarti.</p><a class="button" href="#menu">Jelajahi menu ↓</a><section id="menu"><h2>Menu dari dapur kami</h2><p>Risol renyah dengan isian lembut. Dibuat segar setiap hari menggunakan bahan pilihan.</p><p>Sesuaikan deskripsi, harga, dan tautan WhatsApp milik usahamu sebelum membagikan website.</p></section>',
    },
];

function templateDocument(template: (typeof templates)[number]) {
    return `<!doctype html><html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${template.name}</title><style>${templateStyle}</style></head><body><main>${template.html}<footer>Dibuat dengan Luncur. Dari file jadi website.</footer></main></body></html>`;
}

export default function TemplateGallery({
    onSelect,
}: {
    onSelect: (file: File, name: string) => void;
}) {
    const [selected, setSelected] = useState<(typeof templates)[number] | null>(
        null,
    );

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
                Dua template yang bisa kamu pratinjau, luncurkan, dan sesuaikan
                lewat editor.
            </p>
            <Dialog
                open={selected !== null}
                onOpenChange={(open) => {
                    if (!open) setSelected(null);
                }}
            >
                <div className="mt-5 grid gap-4 sm:grid-cols-2">
                    {templates.map((template, index) => (
                        <DialogTrigger asChild key={template.name}>
                            <button
                                type="button"
                                onClick={() => setSelected(template)}
                                className="luncur-card luncur-focus group overflow-hidden rounded-3xl text-left transition hover:border-blue-300"
                            >
                                <div
                                    className={`luncur-grid relative flex min-h-44 flex-col justify-between p-6 ${index === 0 ? 'bg-blue-600 text-white' : 'bg-blue-50 text-blue-950 dark:bg-blue-950 dark:text-blue-50'}`}
                                >
                                    <span className="text-xs font-bold tracking-widest uppercase">
                                        {template.category}
                                    </span>
                                    <strong className="font-display mt-8 text-3xl font-bold">
                                        {template.headline}
                                    </strong>
                                </div>
                                <div className="flex items-center justify-between gap-4 p-5">
                                    <div>
                                        <h3 className="font-bold">
                                            {template.name}
                                        </h3>
                                        <p className="text-muted-foreground mt-1 text-xs">
                                            {template.description}
                                        </p>
                                    </div>
                                    <ArrowUpRight className="size-5 shrink-0 text-blue-600" />
                                </div>
                            </button>
                        </DialogTrigger>
                    ))}
                </div>
                <DialogContent className="max-h-[90dvh] overflow-y-auto rounded-3xl sm:max-w-4xl">
                    <DialogTitle className="font-display pr-6 text-2xl">
                        {selected?.name}
                    </DialogTitle>
                    <DialogDescription>
                        Pratinjau template. Setelah diluncurkan, ubah isi
                        website melalui File &amp; editor.
                    </DialogDescription>
                    {selected && (
                        <iframe
                            title={`Pratinjau ${selected.name}`}
                            srcDoc={templateDocument(selected)}
                            sandbox=""
                            className="h-[50dvh] w-full rounded-2xl border bg-white"
                        />
                    )}
                    <button
                        type="button"
                        className="luncur-focus inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 py-3 text-sm font-bold text-white hover:bg-blue-700"
                        onClick={() => {
                            if (!selected) return;
                            const template = selected;
                            setSelected(null);
                            onSelect(
                                new File(
                                    [templateDocument(template)],
                                    'index.html',
                                    { type: 'text/html' },
                                ),
                                template.name,
                            );
                        }}
                    >
                        <Rocket className="size-4" />
                        Gunakan template
                    </button>
                </DialogContent>
            </Dialog>
        </section>
    );
}

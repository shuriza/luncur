import {
    Globe2,
    Monitor,
    RefreshCcw,
    RotateCw,
    Smartphone,
    Tablet,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

const devices = {
    desktop: { label: 'Desktop', width: 1280, height: 800, icon: Monitor },
    tablet: { label: 'Tablet', width: 768, height: 1024, icon: Tablet },
    phone: { label: 'Ponsel', width: 390, height: 844, icon: Smartphone },
};

type Device = keyof typeof devices;

type Props = {
    name: string;
    publicUrl: string;
    previewUrl: string;
    deploymentId: string;
};

export default function SitePreview({
    name,
    publicUrl,
    previewUrl,
    deploymentId,
}: Props) {
    const [device, setDevice] = useState<Device>('desktop');
    const [rotated, setRotated] = useState(false);
    const [reload, setReload] = useState(0);
    const [availableWidth, setAvailableWidth] = useState(0);
    const container = useRef<HTMLDivElement>(null);
    const preset = devices[device];
    const width = rotated ? preset.height : preset.width;
    const height = rotated ? preset.width : preset.height;
    const scale = Math.min(1, availableWidth / width);

    useEffect(() => {
        const element = container.current;
        if (!element) return;
        const observer = new ResizeObserver(([entry]) => {
            setAvailableWidth(entry.contentRect.width);
        });
        observer.observe(element);
        return () => observer.disconnect();
    }, []);

    return (
        <div
            className="luncur-card min-w-0 overflow-hidden rounded-3xl"
            aria-label="Preview responsif"
        >
            <div className="border-b bg-slate-50/80 p-4 dark:bg-slate-950/40">
                <div className="flex items-center gap-3">
                    <div className="text-muted-foreground dark:bg-card flex min-w-0 flex-1 items-center gap-2 rounded-lg border bg-white px-3 py-2 text-[11px]">
                        <Globe2 className="size-3 shrink-0" />
                        <span className="truncate">{publicUrl}</span>
                    </div>
                    <button
                        type="button"
                        onClick={() => setReload((value) => value + 1)}
                        className="text-muted-foreground hover:bg-muted inline-flex shrink-0 items-center gap-2 rounded-lg p-2 text-xs font-semibold"
                        aria-label="Muat ulang preview"
                    >
                        <RefreshCcw className="size-3.5" />
                        <span className="hidden sm:inline">Muat ulang</span>
                    </button>
                </div>
                <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                    <div
                        className="flex flex-wrap gap-1"
                        role="group"
                        aria-label="Ukuran perangkat"
                    >
                        {(Object.keys(devices) as Device[]).map((key) => {
                            const { label, icon: Icon } = devices[key];
                            return (
                                <button
                                    key={key}
                                    type="button"
                                    aria-pressed={device === key}
                                    onClick={() => {
                                        setDevice(key);
                                        setRotated(false);
                                    }}
                                    className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-semibold ${device === key ? 'bg-blue-600 text-white' : 'text-muted-foreground hover:bg-blue-50 hover:text-blue-700 dark:hover:bg-blue-950'}`}
                                >
                                    <Icon className="size-3.5" />
                                    {label}
                                </button>
                            );
                        })}
                    </div>
                    <button
                        type="button"
                        onClick={() => setRotated((value) => !value)}
                        aria-pressed={rotated}
                        className="hover:bg-muted inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-semibold"
                    >
                        <RotateCw className="size-3.5" /> Putar orientasi
                    </button>
                </div>
                <p className="text-muted-foreground mt-3 text-xs" role="status">
                    {width} × {height} px · Skala tampilan{' '}
                    {Math.round(scale * 100)}%
                </p>
            </div>
            <div className="bg-slate-100/70 p-3 sm:p-4 dark:bg-slate-950/50">
                <div ref={container} className="min-w-0 overflow-hidden">
                    <div
                        className="relative mx-auto overflow-hidden bg-white shadow-sm"
                        style={{ width: width * scale, height: height * scale }}
                    >
                        <iframe
                            key={`${deploymentId}-${reload}`}
                            title={`Preview ${name}`}
                            src={previewUrl}
                            width={width}
                            height={height}
                            style={{
                                width,
                                height,
                                maxWidth: 'none',
                                transform: `scale(${scale})`,
                                transformOrigin: 'top left',
                            }}
                            className="absolute top-0 left-0 border-0 bg-white"
                            sandbox="allow-scripts allow-forms allow-popups"
                        />
                    </div>
                </div>
            </div>
            <p className="text-muted-foreground border-t px-4 py-3 text-xs leading-5">
                Ukuran viewport mengikuti pilihan perangkat. Preview diperkecil
                agar muat; ini bukan emulasi browser atau perangkat fisik.
            </p>
        </div>
    );
}

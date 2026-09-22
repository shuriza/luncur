import AppLogoIcon from '@/components/app-logo-icon';

export default function AppLogo() {
    return (
        <>
            <div className="luncur-gradient flex aspect-square size-9 items-center justify-center rounded-xl text-white shadow-[0_8px_20px_rgba(21,94,239,.28)]">
                <AppLogoIcon className="size-6" />
            </div>
            <div className="ml-1.5 grid min-w-0 flex-1 text-left">
                <span className="font-display truncate text-[15px] leading-tight font-extrabold">
                    Luncur
                </span>
                <span className="text-muted-foreground truncate text-[10px] leading-tight">
                    Dari file jadi website.
                </span>
            </div>
        </>
    );
}

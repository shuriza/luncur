import { Link } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    return (
        <div className="luncur-grid flex min-h-svh flex-col items-center justify-center p-6 md:p-10">
            <div className="w-full max-w-md">
                <div className="luncur-card rounded-[28px] p-6 sm:p-8">
                    <div className="flex flex-col items-center gap-4">
                        <Link
                            href={home()}
                            className="flex flex-col items-center gap-2 font-medium"
                        >
                            <span className="luncur-gradient flex size-12 items-center justify-center rounded-2xl text-white shadow-[0_10px_24px_rgba(21,94,239,.25)]">
                                <AppLogoIcon className="size-8" />
                            </span>
                            <strong className="font-display mt-1 text-lg">
                                Luncur
                            </strong>
                        </Link>
                        <div className="space-y-2 text-center">
                            <h1 className="font-display text-2xl font-bold">
                                {title}
                            </h1>
                            <p className="text-muted-foreground text-center text-sm">
                                {description}
                            </p>
                        </div>
                    </div>
                    <div className="mt-7">{children}</div>
                </div>
                <p className="text-muted-foreground mt-5 text-center text-xs">
                    Dari file jadi website.
                </p>
            </div>
        </div>
    );
}

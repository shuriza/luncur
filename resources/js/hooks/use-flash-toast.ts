import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import type { FlashToast } from '@/types/ui';

/**
 * Surface the server's reason for a refusal as a toast.
 *
 * Two shapes arrive here. A flash message is the ordinary one: the controller
 * wrote a `toast` payload and redirected. The other is an HTTP exception that
 * never became an Inertia response — a 429 from a rate limiter, or a 5xx from
 * an unhandled failure — which Inertia answers with its generic dialog showing
 * the raw HTML body. That dialog explains nothing to the person who was
 * editing a file, so a rate limit is claimed here and reported the same way
 * every other refusal is.
 */
export function useFlashToast(): void {
    useEffect(() => {
        const stopListening = router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const data = flash?.toast as FlashToast | undefined;

            if (!data) {
                return;
            }

            toast[data.type](data.message);
        });

        /*
         * `preventDefault` is what suppresses Inertia's dialog: the event is
         * cancelable, and the client only falls back to the modal when no
         * listener claims it. A per-request `onHttpException` callback runs
         * before this and can claim the response first, which is how a control
         * that can show the reason beside itself keeps doing so.
         */
        const stopHandlingExceptions = router.on('httpException', (event) => {
            const detail = (event as CustomEvent).detail;
            const status = detail?.response?.status;

            if (status === 429) {
                toast.error(
                    'Terlalu banyak permintaan. Tunggu sebentar, lalu coba lagi.',
                );
                event.preventDefault();
            }
        });

        return () => {
            stopListening();
            stopHandlingExceptions();
        };
    }, []);
}

import { useCallback, useMemo, useState } from 'react';

type Identifier = string | number;

export type ProjectDraft = {
    accountId: string;
    projectId: string;
    baseVersion: string;
    path: string;
    content: string;
    updatedAt: number;
    expiresAt: number;
};

const databaseName = 'luncur-project-drafts';
const storeName = 'drafts';
const lifetime = 7 * 24 * 60 * 60 * 1000;

// Serial operations also guarantee that logout cleanup runs after earlier writes.
let pending: Promise<unknown> = Promise.resolve();

function enqueue<T>(operation: () => Promise<T>): Promise<T> {
    const result = pending.then(operation);
    pending = result.catch(() => undefined);
    return result;
}

function openDatabase(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        if (typeof indexedDB === 'undefined') {
            reject(
                new Error('Penyimpanan draft tidak tersedia di browser ini.'),
            );
            return;
        }
        const request = indexedDB.open(databaseName, 1);
        let failed = false;
        request.onupgradeneeded = () => {
            const store = request.result.createObjectStore(storeName, {
                keyPath: ['accountId', 'projectId', 'baseVersion', 'path'],
            });
            store.createIndex('account', 'accountId');
            store.createIndex('project', ['accountId', 'projectId']);
        };
        request.onblocked = () => {
            failed = true;
            reject(
                new Error(
                    'Penyimpanan draft terhalang tab lain. Tutup tab lama lalu coba kembali.',
                ),
            );
        };
        request.onerror = () =>
            reject(
                request.error ?? new Error('Penyimpanan draft gagal dibuka.'),
            );
        request.onsuccess = () => {
            if (failed) {
                request.result.close();
                return;
            }
            request.result.onversionchange = () => request.result.close();
            resolve(request.result);
        };
    });
}

function transact<T>(
    operation: (store: IDBObjectStore, result: (value: T) => void) => void,
): Promise<T> {
    return enqueue(async () => {
        const database = await openDatabase();
        return new Promise<T>((resolve, reject) => {
            let transaction: IDBTransaction;
            try {
                transaction = database.transaction(storeName, 'readwrite');
            } catch (error) {
                database.close();
                reject(error);
                return;
            }
            let result: T;
            transaction.oncomplete = () => {
                database.close();
                resolve(result);
            };
            transaction.onabort = () => {
                database.close();
                reject(
                    transaction.error ??
                        new Error(
                            'Perubahan draft dibatalkan sebelum tersimpan.',
                        ),
                );
            };
            // Request errors abort the transaction by default. Only completion,
            // never an individual request's success, means the data was committed.
            try {
                operation(transaction.objectStore(storeName), (value) => {
                    result = value;
                });
            } catch (error) {
                transaction.abort();
                reject(error);
            }
        });
    });
}

function removeMatching(index: IDBIndex, key: IDBValidKey): void {
    const request = index.openCursor(IDBKeyRange.only(key));
    request.onsuccess = () => {
        const cursor = request.result;
        if (!cursor) return;
        cursor.delete();
        cursor.continue();
    };
}

function requireAccount(accountId: Identifier | null): string {
    if (accountId === null || String(accountId) === '') {
        throw new Error('Masuk ke akun sebelum menggunakan draft lokal.');
    }
    return String(accountId);
}

/** Call on logout/account removal; stop any pending autosave timer first. */
export function clearAccountDrafts(accountId: Identifier): Promise<void> {
    return transact<void>((store, result) => {
        removeMatching(store.index('account'), requireAccount(accountId));
        result(undefined);
    });
}

/**
 * Explicit storage only: listing never recovers content or rebases a draft.
 * Ask for recovery consent before applying read() content to the editor. Use the
 * exact baseVersion from the draft, not a newer server version, when saving it.
 * Every failed operation both rejects and exposes error to the UI.
 */
export function useProjectDrafts(
    accountId: Identifier | null,
    projectId: Identifier,
) {
    const account = accountId === null ? null : String(accountId);
    const project = String(projectId);
    const [failure, setFailure] = useState<{
        account: string | null;
        project: string;
        error: Error;
    } | null>(null);

    const run = useCallback(
        async <T>(operation: (account: string) => Promise<T>): Promise<T> => {
            try {
                const result = await operation(requireAccount(account));
                setFailure((previous) =>
                    previous?.account === account &&
                    previous.project === project
                        ? null
                        : previous,
                );
                return result;
            } catch (cause) {
                const error = new Error(
                    'Draft lokal gagal diproses. Perubahan belum dijamin tersimpan di browser.',
                    { cause },
                );
                setFailure({ account, project, error });
                throw error;
            }
        },
        [account, project],
    );

    const list = useCallback(
        (): Promise<ProjectDraft[]> =>
            run((owner) =>
                transact<ProjectDraft[]>((store, result) => {
                    const drafts: ProjectDraft[] = [];
                    const now = Date.now();
                    const request = store
                        .index('project')
                        .openCursor(IDBKeyRange.only([owner, project]));
                    request.onsuccess = () => {
                        const cursor = request.result;
                        if (!cursor) {
                            result(
                                drafts.sort(
                                    (a, b) => b.updatedAt - a.updatedAt,
                                ),
                            );
                            return;
                        }
                        const draft = cursor.value as ProjectDraft;
                        if (draft.expiresAt <= now) cursor.delete();
                        else drafts.push(draft);
                        cursor.continue();
                    };
                }),
            ),
        [project, run],
    );

    const read = useCallback(
        (baseVersion: Identifier, path: string): Promise<ProjectDraft | null> =>
            run((owner) =>
                transact<ProjectDraft | null>((store, result) => {
                    const key = [owner, project, String(baseVersion), path];
                    const request = store.get(key);
                    request.onsuccess = () => {
                        const draft = request.result as
                            | ProjectDraft
                            | undefined;
                        if (!draft) {
                            result(null);
                        } else if (draft.expiresAt <= Date.now()) {
                            store.delete(key);
                            result(null);
                        } else {
                            result(draft);
                        }
                    };
                }),
            ),
        [project, run],
    );

    const write = useCallback(
        (
            baseVersion: Identifier,
            path: string,
            content: string,
        ): Promise<ProjectDraft> =>
            run((owner) =>
                transact<ProjectDraft>((store, result) => {
                    const now = Date.now();
                    const draft: ProjectDraft = {
                        accountId: owner,
                        projectId: project,
                        baseVersion: String(baseVersion),
                        path,
                        content,
                        updatedAt: now,
                        expiresAt: now + lifetime,
                    };
                    store.put(draft);
                    result(draft);
                }),
            ),
        [project, run],
    );

    const deleteDraft = useCallback(
        (baseVersion: Identifier, path: string): Promise<void> =>
            run((owner) =>
                transact<void>((store, result) => {
                    store.delete([owner, project, String(baseVersion), path]);
                    result(undefined);
                }),
            ),
        [project, run],
    );

    const clearProject = useCallback(
        (): Promise<void> =>
            run((owner) =>
                transact<void>((store, result) => {
                    removeMatching(store.index('project'), [owner, project]);
                    result(undefined);
                }),
            ),
        [project, run],
    );

    return useMemo(
        () => ({
            error:
                failure?.account === account && failure.project === project
                    ? failure.error
                    : null,
            list,
            read,
            write,
            delete: deleteDraft,
            clearProject,
        }),
        [
            account,
            project,
            failure,
            list,
            read,
            write,
            deleteDraft,
            clearProject,
        ],
    );
}

import { useState } from 'react';
import { vi, type Mock } from 'vitest';

/** Was die Seiten abschicken. */
export const post: Mock = vi.fn();

/** Fehler, die der Server für das nächste Formular meldet. */
export const server: { fehler: Record<string, string> } = { fehler: {} };

export const router = {
    post: (url: string, daten: unknown, optionen: { onError?: (e: Record<string, string>) => void }) => {
        post(url, daten);

        if (Object.keys(server.fehler).length > 0) {
            optionen.onError?.(server.fehler);
        }
    },
};

export function useForm<T extends Record<string, string>>(anfang: T) {
    const [data, setzeAlle] = useState(anfang);

    return {
        data,
        errors: server.fehler as Partial<Record<string, string>>,
        processing: false,
        clearErrors: () => {
            server.fehler = {};
        },
        setData: (feld: keyof T | T, wert?: string) =>
            setzeAlle((alt) => (typeof feld === 'object' ? feld : { ...alt, [feld]: wert as string })),
        post: (url: string) => post(url, data),
    };
}

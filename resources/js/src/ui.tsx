import type { ButtonHTMLAttributes, ReactNode } from 'react';

const KNOPF = {
    voll: 'bg-primary text-primary-foreground hover:bg-primary/90',
    rand: 'border border-input bg-background hover:bg-accent hover:text-accent-foreground',
    warn: 'text-destructive hover:bg-destructive/10',
};

export function Knopf({ art = 'rand', className = '', ...rest }: ButtonHTMLAttributes<HTMLButtonElement> & { art?: keyof typeof KNOPF }) {
    return (
        <button
            type="button"
            className={`inline-flex h-9 items-center justify-center rounded-md px-3 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:pointer-events-none disabled:opacity-50 ${KNOPF[art]} ${className}`}
            {...rest}
        />
    );
}

export const FELD =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

// Nur Farben, die jedes Produkt hat: Das SFP kennt kein success/warning.
const KASTEN = {
    erfolg: 'border-primary/30 bg-primary/10 text-foreground',
    hinweis: 'border-border bg-muted text-foreground',
    fehler: 'border-destructive/40 bg-destructive/10 text-foreground',
};

export function Kasten({ art, children }: { art: keyof typeof KASTEN; children: ReactNode }) {
    return (
        <div role={art === 'fehler' ? 'alert' : 'status'} className={`rounded-md border p-3 text-sm ${KASTEN[art]}`}>
            {children}
        </div>
    );
}

export function Feldfehler({ id, text }: { id: string; text?: string }) {
    return text ? (
        <p id={id} role="alert" className="text-sm text-destructive">
            {text}
        </p>
    ) : null;
}

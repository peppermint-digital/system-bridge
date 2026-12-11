// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import { post, server } from './inertia';

vi.mock('@inertiajs/react', () => import('./inertia'));

import { VerbindungZulassen, type VerbindungZulassenProps } from '../src';

type Frage = Extract<VerbindungZulassenProps, { schritt: 'frage' }>;

const FRAGE: Frage = {
    schritt: 'frage',
    vorgang: 'v1',
    name: 'Crewtex-Shop',
    host: 'shop.test',
    gegenstelle_einheit: 'Crewtex',
    darf: ['Bestellungen annehmen'],
    im_gegenzug: ['Bestand melden'],
    zuordnen: { bezeichnung: 'Shop', auswahl: [{ id: '2', name: 'Crewtex', verbunden_mit: null }], neu: true, vorschlag: '2' },
};

beforeEach(() => {
    cleanup();
    post.mockClear();
    server.fehler = {};
});

it('nennt Wer, Wo und Was, bevor zugestimmt wird', () => {
    render(<VerbindungZulassen {...FRAGE} />);

    for (const text of ['Crewtex-Shop möchte sich verbinden (Crewtex)', 'shop.test', 'Bestellungen annehmen', 'Bestand melden']) {
        expect(screen.getByText(text)).toBeDefined();
    }
});

it('laesst mit dem Vorschlag zu', () => {
    render(<VerbindungZulassen {...FRAGE} />);
    fireEvent.click(screen.getByRole('button', { name: 'Zulassen' }));

    expect(post).toHaveBeenCalledWith('/verbindungen/zulassen', { vorgang: 'v1', einheit: '2' });
});

it('laesst ohne Zuordnung nicht zu', () => {
    render(<VerbindungZulassen {...FRAGE} zuordnen={{ ...FRAGE.zuordnen!, vorschlag: null }} />);

    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Zulassen' }).disabled).toBe(true);
});

it('lehnt ab', () => {
    render(<VerbindungZulassen {...FRAGE} zuordnen={null} />);
    fireEvent.click(screen.getByRole('button', { name: 'Ablehnen' }));

    expect(post.mock.calls[0]?.[0]).toBe('/verbindungen/zulassen/ablehnen');
});

it('gibt den Knopf bei einer unbekannten Adresse erst nach dem Abtippen frei', () => {
    render(<VerbindungZulassen schritt="unbekannt" host="fremd.example" link={{ von: 'https://fremd.example', anfrage: 'a', state: 's' }} />);
    const knopf = screen.getByRole<HTMLButtonElement>('button', { name: 'Weiter' });
    const feld = screen.getByLabelText(/Tippe zur Bestätigung/);

    fireEvent.change(feld, { target: { value: 'fremd.exampl' } });
    expect(knopf.disabled).toBe(true);
    fireEvent.change(feld, { target: { value: 'fremd.example' } });
    expect(knopf.disabled).toBe(false);
    fireEvent.click(knopf);

    expect(post).toHaveBeenCalledWith('/verbindungen/zulassen/bestaetigen', { von: 'https://fremd.example', anfrage: 'a', state: 's', host: 'fremd.example' });
});

it('zeigt einen Fehler ohne Zulassen-Knopf', () => {
    render(<VerbindungZulassen schritt="fehler" text="Nicht erreichbar." />);

    expect(screen.getByRole('alert').textContent).toBe('Nicht erreichbar.');
    expect(screen.queryByRole('button', { name: 'Zulassen' })).toBeNull();
});

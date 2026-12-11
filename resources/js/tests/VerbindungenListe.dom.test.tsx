// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import { post, server } from './inertia';

vi.mock('@inertiajs/react', () => import('./inertia'));

import { VerbindungenListe, type VerbindungZeile } from '../src';

const ZIELE = [{ name: 'Manager', adresse: 'https://manager.test' }];
const EINHEITEN = [
    { wert: 'shop:1', name: 'Shop: Crewtex' },
    { wert: 'shop:2', name: 'Shop: Verein' },
];

function zeile(anders: Partial<VerbindungZeile> = {}): VerbindungZeile {
    return {
        id: 7,
        name: 'Manager',
        adresse: 'https://manager.test',
        gegenstelle_einheit: null,
        einheit: 'Crewtex',
        einheit_wert: 'shop:1',
        stand: 'aktiv',
        hinweis: null,
        ich_rufe: ['Bestellungen übergeben'],
        ich_erlaube: ['Bestand melden'],
        standards: [],
        ausgang_ok_am: null,
        eingang_am: null,
        letzter_fehler: null,
        verbunden_von: 'Ada',
        ...anders,
    };
}

function zeige(verbindungen: VerbindungZeile[] = [zeile()], einheiten = EINHEITEN) {
    return render(<VerbindungenListe verbindungen={verbindungen} ziele={ZIELE} einheiten={einheiten} meldung={null} />);
}

beforeEach(() => {
    cleanup();
    post.mockClear();
    server.fehler = {};
});

it('verbindet ein bekanntes System mit einem Klick', () => {
    zeige([]);
    fireEvent.click(screen.getByRole('button', { name: 'Verbinden' }));

    expect(post).toHaveBeenCalledWith('/verbindungen/anfragen', { adresse: 'https://manager.test', host: '', einheit: 'shop:1' });
});

it('schickt die gewaehlte Einheit mit', () => {
    zeige([]);
    fireEvent.change(screen.getByLabelText('Was verbinden?'), { target: { value: 'shop:2' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verbinden' }));

    expect(post.mock.calls[0]?.[1]).toMatchObject({ einheit: 'shop:2' });
});

it('fragt nicht nach der Einheit, wenn es nur eine gibt', () => {
    zeige([], EINHEITEN.slice(0, 1));

    expect(screen.queryByLabelText('Was verbinden?')).toBeNull();
});

it('nimmt eine andere Adresse und laesst sie abtippen, wenn der Server es verlangt', () => {
    const { rerender } = zeige([]);
    fireEvent.change(screen.getByLabelText('System'), { target: { value: 'andere' } });
    fireEvent.change(screen.getByLabelText('Adresse'), { target: { value: 'https://fremd.example' } });
    server.fehler = { host: 'Tippe „fremd.example“ ab.' };
    rerender(<VerbindungenListe verbindungen={[]} ziele={ZIELE} einheiten={EINHEITEN} meldung={null} />);
    fireEvent.change(screen.getByLabelText('Name des Systems abtippen'), { target: { value: 'fremd.example' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verbinden' }));

    expect(post).toHaveBeenCalledWith('/verbindungen/anfragen', { adresse: 'https://fremd.example', host: 'fremd.example', einheit: 'shop:1' });
});

it('trennt erst nach Rueckfrage', () => {
    zeige();
    fireEvent.click(screen.getByRole('button', { name: 'Trennen' }));
    expect(post).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Ja, trennen' }));

    expect(post).toHaveBeenCalledWith('/verbindungen/7/trennen', {});
});

it('laesst die Rueckfrage abbrechen', () => {
    zeige();
    fireEvent.click(screen.getByRole('button', { name: 'Trennen' }));
    fireEvent.click(screen.getByRole('button', { name: 'Abbrechen' }));

    expect(screen.queryByRole('button', { name: 'Ja, trennen' })).toBeNull();
    expect(post).not.toHaveBeenCalled();
});

it.each([
    ['Prüfen', '/verbindungen/7/pruefen', {}],
    ['Schlüssel erneuern', '/verbindungen/7/erneuern', {}],
    ['Neu verbinden', '/verbindungen/anfragen', { adresse: 'https://manager.test', einheit: 'shop:1' }],
])('%s ruft %s', (name, url, daten) => {
    zeige();
    fireEvent.click(screen.getByRole('button', { name }));

    expect(post).toHaveBeenCalledWith(url, daten);
});

it('bietet bei einer getrennten Verbindung nur das Neuverbinden an', () => {
    zeige([zeile({ stand: 'getrennt_von_gegenseite' })]);

    expect(screen.getByText('Von der Gegenseite getrennt')).toBeDefined();
    expect(screen.queryByRole('button', { name: 'Prüfen' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Neu verbinden' })).toBeDefined();
});

it('bietet den Standard nur an, wo er es nicht schon ist', () => {
    zeige([
        zeile({
            standards: [
                { weg: 'a', text: 'A', ist: true },
                { weg: 'b', text: 'B', ist: false },
            ],
        }),
    ]);
    expect(screen.queryByRole('button', { name: 'Als Standard: A' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Als Standard: B' }));

    expect(post).toHaveBeenCalledWith('/verbindungen/7/standard', { weg: 'b' });
});

it('sagt beim Neuverbinden, wenn das System nicht mehr bekannt ist', () => {
    zeige([zeile({ stand: 'getrennt' })]);
    server.fehler = { host: 'Tippe ab' };
    fireEvent.click(screen.getByRole('button', { name: 'Neu verbinden' }));

    expect(screen.getByText(/nicht mehr bekannt/)).toBeDefined();
});

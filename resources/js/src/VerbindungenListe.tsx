import { router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import type { Stand, VerbindungenListeProps, VerbindungZeile } from './typen';
import { FELD, Feldfehler, Kasten, Knopf } from './ui';

const ANDERE = 'andere';

const STAND: Record<Stand, string> = {
    aktiv: 'Verbunden',
    getrennt: 'Getrennt',
    getrennt_von_gegenseite: 'Von der Gegenseite getrennt',
};

function zeit(iso: string | null): string {
    return iso === null ? 'noch nie' : new Date(iso).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' });
}

/** Die Seite „Verbindungen“. Das Produkt legt nur seinen Seitenrahmen darum. */
export function VerbindungenListe({ verbindungen, ziele, einheiten, meldung }: VerbindungenListeProps) {
    return (
        <div className="space-y-6">
            {meldung ? <Kasten art={meldung.art}>{meldung.text}</Kasten> : null}

            <Verbinden ziele={ziele} einheiten={einheiten} />

            <section aria-labelledby="verbindungen-liste" className="space-y-3">
                <h2 id="verbindungen-liste" className="text-base font-semibold">
                    Verbundene Systeme
                </h2>
                {verbindungen.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Noch ist kein System verbunden.</p>
                ) : (
                    <ul className="space-y-3">
                        {verbindungen.map((v) => (
                            <Zeile key={v.id} v={v} />
                        ))}
                    </ul>
                )}
            </section>
        </div>
    );
}

function Verbinden({ ziele, einheiten }: Pick<VerbindungenListeProps, 'ziele' | 'einheiten'>) {
    const [ziel, setZiel] = useState(ziele[0]?.adresse ?? ANDERE);
    const form = useForm({ adresse: ziele[0]?.adresse ?? '', host: '', einheit: einheiten[0]?.wert ?? '' });
    const andere = ziel === ANDERE;

    function waehle(wert: string) {
        setZiel(wert);
        form.clearErrors();
        form.setData({ ...form.data, adresse: wert === ANDERE ? '' : wert, host: '' });
    }

    function absenden(e: FormEvent) {
        e.preventDefault();
        form.post('/verbindungen/anfragen', { preserveScroll: true, preserveState: true });
    }

    return (
        <form onSubmit={absenden} aria-labelledby="verbindung-neu" className="space-y-4 rounded-lg border border-border bg-card p-4">
            <h2 id="verbindung-neu" className="text-base font-semibold">
                Verbindung hinzufügen
            </h2>
            <div className="grid gap-4 sm:grid-cols-2">
                <label className="space-y-1 text-sm">
                    <span>System</span>
                    <select className={FELD} value={ziel} onChange={(e) => waehle(e.target.value)}>
                        {ziele.map((z) => (
                            <option key={z.adresse} value={z.adresse}>
                                {z.name}
                            </option>
                        ))}
                        <option value={ANDERE}>Andere Adresse …</option>
                    </select>
                </label>

                {einheiten.length > 1 ? (
                    <label className="space-y-1 text-sm">
                        <span>Was verbinden?</span>
                        <select className={FELD} value={form.data.einheit} onChange={(e) => form.setData('einheit', e.target.value)}>
                            {einheiten.map((e) => (
                                <option key={e.wert} value={e.wert}>
                                    {e.name}
                                </option>
                            ))}
                        </select>
                    </label>
                ) : null}

                {andere ? (
                    <label className="space-y-1 text-sm">
                        <span>Adresse</span>
                        <input
                            className={FELD}
                            type="url"
                            placeholder="https://"
                            required
                            value={form.data.adresse}
                            onChange={(e) => form.setData('adresse', e.target.value)}
                        />
                    </label>
                ) : null}

                {andere && form.errors.host ? (
                    <label className="space-y-1 text-sm">
                        <span>Name des Systems abtippen</span>
                        <input
                            className={FELD}
                            autoComplete="off"
                            aria-describedby="verbindung-host-fehler"
                            value={form.data.host}
                            onChange={(e) => form.setData('host', e.target.value)}
                        />
                    </label>
                ) : null}
            </div>

            <Feldfehler id="verbindung-host-fehler" text={form.errors.host} />
            <Feldfehler id="verbindung-adresse-fehler" text={form.errors.adresse} />
            <Feldfehler id="verbindung-einheit-fehler" text={form.errors.einheit} />

            <p className="text-sm text-muted-foreground">Du wirst zum anderen System weitergeleitet und stimmst dort zu.</p>
            <Knopf art="voll" type="submit" disabled={form.processing}>
                Verbinden
            </Knopf>
        </form>
    );
}

function Zeile({ v }: { v: VerbindungZeile }) {
    const [fragt, setFragt] = useState(false);
    const [laeuft, setLaeuft] = useState(false);
    const [fehler, setFehler] = useState<string | null>(null);
    const aktiv = v.stand === 'aktiv';

    function tue(was: string, daten: Record<string, string> = {}) {
        setFragt(false);
        setFehler(null);
        router.post(was, daten, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setLaeuft(true),
            onFinish: () => setLaeuft(false),
            // Hier gibt es kein Feld zum Abtippen; das steht im Formular oben.
            onError: (e) =>
                setFehler(
                    e.host
                        ? 'Dieses System ist nicht mehr bekannt. Verbinde es oben über „Andere Adresse“.'
                        : (Object.values(e)[0] ?? 'Das hat nicht geklappt.'),
                ),
        });
    }

    return (
        <li className="space-y-3 rounded-lg border border-border bg-card p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <h3 className="font-medium">
                        {v.name}
                        {v.gegenstelle_einheit ? ` · ${v.gegenstelle_einheit}` : ''}
                    </h3>
                    <p className="text-sm break-words text-muted-foreground">
                        {v.adresse.replace(/^https?:\/\//, '')}
                        {v.einheit ? ` · für ${v.einheit}` : ''}
                    </p>
                </div>
                <span
                    className={`rounded-full px-2 py-0.5 text-xs font-medium ${aktiv && !v.hinweis ? 'bg-primary/10 text-foreground' : 'bg-muted text-muted-foreground'}`}
                >
                    {STAND[v.stand]}
                </span>
            </div>

            {v.hinweis ? <Kasten art="hinweis">{v.hinweis}</Kasten> : null}

            {aktiv ? (
                <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                    <div>
                        <dt className="text-muted-foreground">Wir dort (zuletzt {zeit(v.ausgang_ok_am)})</dt>
                        <dd>{v.ich_rufe.join(', ') || 'nichts'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Sie hier (zuletzt {zeit(v.eingang_am)})</dt>
                        <dd>{v.ich_erlaube.join(', ') || 'nichts'}</dd>
                    </div>
                </dl>
            ) : null}

            {v.letzter_fehler ? <p className="text-sm text-destructive">{v.letzter_fehler}</p> : null}

            {fehler ? <Kasten art="fehler">{fehler}</Kasten> : null}

            <div className="flex flex-wrap gap-2">
                {aktiv ? (
                    <>
                        <Knopf disabled={laeuft} onClick={() => tue(`/verbindungen/${v.id}/pruefen`)}>
                            Prüfen
                        </Knopf>
                        <Knopf disabled={laeuft} onClick={() => tue(`/verbindungen/${v.id}/erneuern`)}>
                            Schlüssel erneuern
                        </Knopf>
                        {v.standards
                            .filter((s) => !s.ist)
                            .map((s) => (
                                <Knopf key={s.weg} disabled={laeuft} onClick={() => tue(`/verbindungen/${v.id}/standard`, { weg: s.weg })}>
                                    Als Standard: {s.text}
                                </Knopf>
                            ))}
                    </>
                ) : null}

                <Knopf disabled={laeuft} onClick={() => tue('/verbindungen/anfragen', { adresse: v.adresse, einheit: v.einheit_wert })}>
                    Neu verbinden
                </Knopf>

                {aktiv && !fragt ? (
                    <Knopf art="warn" disabled={laeuft} onClick={() => setFragt(true)}>
                        Trennen
                    </Knopf>
                ) : null}
            </div>

            {fragt ? (
                <div role="group" aria-label={`${v.name} trennen?`} className="flex flex-wrap items-center gap-2 text-sm">
                    <span>Die Systeme können danach nicht mehr miteinander sprechen.</span>
                    <Knopf art="warn" onClick={() => tue(`/verbindungen/${v.id}/trennen`)}>
                        Ja, trennen
                    </Knopf>
                    <Knopf onClick={() => setFragt(false)}>Abbrechen</Knopf>
                </div>
            ) : null}
        </li>
    );
}

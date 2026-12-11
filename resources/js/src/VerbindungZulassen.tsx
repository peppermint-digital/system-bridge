import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import type { VerbindungZulassenProps } from './typen';
import { FELD, Feldfehler, Kasten, Knopf } from './ui';

type Frage = Extract<VerbindungZulassenProps, { schritt: 'frage' }>;
type Unbekannt = Extract<VerbindungZulassenProps, { schritt: 'unbekannt' }>;

/** Die Seite „Möchtest du das zulassen?“. Das Produkt legt nur seinen Seitenrahmen darum. */
export function VerbindungZulassen(props: VerbindungZulassenProps) {
    return (
        <div className="mx-auto max-w-lg space-y-4 rounded-lg border border-border bg-card p-6">
            {props.schritt === 'fehler' ? (
                <>
                    <h1 className="text-lg font-semibold">Das geht so nicht</h1>
                    <Kasten art="fehler">{props.text}</Kasten>
                    <a href="/verbindungen" className="text-sm underline">
                        Zu den Verbindungen
                    </a>
                </>
            ) : props.schritt === 'unbekannt' ? (
                <Abtippen {...props} />
            ) : (
                <Zustimmen key={props.vorgang} {...props} />
            )}
        </div>
    );
}

function Abtippen({ host, link }: Unbekannt) {
    const form = useForm({ ...link, host: '' });

    function absenden(e: FormEvent) {
        e.preventDefault();
        form.post('/verbindungen/zulassen/bestaetigen');
    }

    return (
        <form onSubmit={absenden} className="space-y-4">
            <h1 className="text-lg font-semibold">Dieses System ist hier nicht bekannt</h1>
            <Kasten art="fehler">
                <strong className="break-all">{host}</strong> möchte sich verbinden. Fahre nur fort, wenn du das selbst angestoßen hast
                und diesem System vertraust.
            </Kasten>
            <label className="block space-y-1 text-sm">
                <span>Tippe zur Bestätigung den Namen ab: {host}</span>
                <input
                    className={FELD}
                    autoComplete="off"
                    spellCheck={false}
                    aria-describedby="abtippen-fehler"
                    value={form.data.host}
                    onChange={(e) => form.setData('host', e.target.value)}
                />
            </label>
            <Feldfehler id="abtippen-fehler" text={form.errors.host} />
            <Knopf type="submit" disabled={form.processing || form.data.host.trim() !== host}>
                Weiter
            </Knopf>
        </form>
    );
}

function Zustimmen({ vorgang, name, host, gegenstelle_einheit, darf, im_gegenzug, zuordnen }: Frage) {
    const form = useForm({ vorgang, einheit: zuordnen?.vorschlag ?? '' });

    function absenden(e: FormEvent) {
        e.preventDefault();
        form.post('/verbindungen/zulassen');
    }

    return (
        <form onSubmit={absenden} className="space-y-4">
            <h1 className="text-lg font-semibold">
                {name} möchte sich verbinden{gegenstelle_einheit ? ` (${gegenstelle_einheit})` : ''}
            </h1>
            <p className="text-sm text-muted-foreground">{host}</p>

            <Liste titel={`${name} darf dann hier:`} punkte={darf} />
            <Liste titel="Und wir dürfen dort:" punkte={im_gegenzug} />

            {zuordnen ? (
                <label className="block space-y-1 text-sm">
                    <span>Zuordnen zu ({zuordnen.bezeichnung})</span>
                    <select className={FELD} required value={form.data.einheit} onChange={(e) => form.setData('einheit', e.target.value)}>
                        <option value="">Bitte wählen</option>
                        {zuordnen.auswahl.map((a) => (
                            <option key={a.id} value={a.id}>
                                {a.name}
                                {a.verbunden_mit ? ` (schon verbunden mit ${a.verbunden_mit})` : ''}
                            </option>
                        ))}
                        {zuordnen.neu ? <option value="neu">Neu anlegen: {gegenstelle_einheit ?? name}</option> : null}
                    </select>
                    <Feldfehler id="zuordnen-fehler" text={form.errors.einheit} />
                </label>
            ) : null}

            <div className="flex flex-wrap gap-2">
                <Knopf art="voll" type="submit" disabled={form.processing || (zuordnen !== null && form.data.einheit === '')}>
                    Zulassen
                </Knopf>
                <Knopf disabled={form.processing} onClick={() => form.post('/verbindungen/zulassen/ablehnen')}>
                    Ablehnen
                </Knopf>
            </div>
        </form>
    );
}

function Liste({ titel, punkte }: { titel: string; punkte: string[] }) {
    return punkte.length === 0 ? null : (
        <div className="text-sm">
            <p className="font-medium">{titel}</p>
            <ul className="list-disc pl-5">
                {punkte.map((p) => (
                    <li key={p}>{p}</li>
                ))}
            </ul>
        </div>
    );
}

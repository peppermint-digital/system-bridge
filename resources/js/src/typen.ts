export type Stand = 'aktiv' | 'getrennt' | 'getrennt_von_gegenseite';

export interface VerbindungZeile {
    id: number;
    name: string;
    adresse: string;
    gegenstelle_einheit: string | null;
    einheit: string | null;
    /** `typ:id`, leer = ganzes System. */
    einheit_wert: string;
    stand: Stand;
    hinweis: string | null;
    ich_rufe: string[];
    ich_erlaube: string[];
    standards: { weg: string; text: string; ist: boolean }[];
    ausgang_ok_am: string | null;
    eingang_am: string | null;
    letzter_fehler: string | null;
    verbunden_von: string | null;
}

/** Props der Seite `verbindungen/index`. */
export interface VerbindungenListeProps {
    verbindungen: VerbindungZeile[];
    /** Bekannte Systeme: hier genügt ein Klick. */
    ziele: { name: string; adresse: string }[];
    einheiten: { wert: string; name: string }[];
    meldung?: { art: 'erfolg' | 'hinweis' | 'fehler'; text: string } | null;
}

/** Props der Seite `verbindungen/zulassen`. */
export type VerbindungZulassenProps =
    | { schritt: 'fehler'; text: string }
    | { schritt: 'unbekannt'; host: string; link: { von: string; anfrage: string; state: string } }
    | {
          schritt: 'frage';
          vorgang: string;
          name: string;
          host: string;
          gegenstelle_einheit: string | null;
          darf: string[];
          im_gegenzug: string[];
          zuordnen: {
              bezeichnung: string;
              auswahl: { id: string; name: string; verbunden_mit: string | null }[];
              neu: boolean;
              vorschlag: string | null;
          } | null;
      };

import { describe, expect, it } from 'vitest';
import { EmailComposerForm } from '../src/EmailComposerForm';
import { germanLabels } from '../src/germanLabels';
import { render } from './support/render';

/**
 * Die Knopfzeile bricht um, statt aus der Spalte zu laufen (pm #1403).
 *
 * Gemessen am 08.12.2026 im Manager: Am Telefon (390 px) und am Schreibtisch
 * neben dem offenen Assistenten war die Zeile „Abbrechen · Als Entwurf sichern
 * · Weiterleiten" breiter als die Spalte. Weil sie rechtsbuendig steht, lief
 * „Abbrechen" links aus dem Bild — 53 px abgeschnitten.
 */
const GRUNDWERTE = {
    labels: germanLabels.verfassen,
    editor: () => null,
    recipients: { all: () => Promise.resolve([]), search: () => Promise.resolve([]) },
    to: [],
    onToChange: () => {},
    subject: '',
    onSubjectChange: () => {},
    bodyHtml: '',
    onBodyHtmlChange: () => {},
    onSend: () => {},
    onCancel: () => {},
    signatureSource: { signatures: [], load: async () => undefined, defaultSignature: () => null },
} as never;

describe('Knopfzeile des Verfassen-Formulars', () => {
    it('bricht in einer schmalen Spalte um', () => {
        const { container, unmount } = render(<EmailComposerForm {...GRUNDWERTE} />);

        const zeile = container.querySelector('[data-slot="verfassen-knoepfe"]');
        expect(zeile).not.toBeNull();
        expect(zeile!.className).toContain('flex-wrap');
        expect(zeile!.textContent).toContain('Abbrechen');
        unmount();
    });
});

<?php

namespace Peppermint\Mailbox\Sending;

/**
 * Wohin ein Agent ohne Rueckfrage schreiben darf (02.12.2026, Auftrag
 * „mail-anhang", Variante S1).
 *
 * ## Die Regel
 *
 * Hausregel: Keine Mail an Kunden ohne Bastians Wort. Ein Agent darf deshalb
 * nur dann selbst senden, wenn JEDER Empfaenger — An, Kopie und Blindkopie —
 * auf einer eigenen Domain liegt. Ist auch nur einer fremd, wird nicht
 * gesendet; die Nachricht bleibt ein Entwurf, und ein Mensch schickt sie im
 * Mail-Browser ab.
 *
 * Fuer den Menschen im Mail-Browser gilt diese Klasse NICHT. Er ist der, der
 * haftet, und er drueckt den Knopf selbst.
 *
 * ## Warum die Blindkopie mitzaehlt
 *
 * Sie ist die bequemste Luecke: Ein Versand „an department@, bcc an den
 * Kunden" saehe in jeder Vorschau intern aus.
 *
 * ## Warum eine Subdomain fremd ist
 *
 * Genaue Gleichheit, keine Endung. `peppermint-digital.de.example.com` endet
 * nicht auf die eigene Domain, `x.peppermint-digital.de` schon — und ob uns
 * die gehoert, weiss diese Klasse nicht. Wer eine Subdomain freigeben will,
 * traegt sie ein. Im Zweifel ist fremd die Antwort, die nichts kaputt macht.
 */
class Versandschutz
{
    /** @var list<string> */
    private readonly array $eigene;

    /**
     * @param  list<string>|null  $eigeneDomains  `null`: aus `mailbox.versand.eigene_domains`
     */
    public function __construct(?array $eigeneDomains = null)
    {
        $roh = $eigeneDomains ?? (array) config('mailbox.versand.eigene_domains', []);

        $this->eigene = array_values(array_filter(array_map(
            fn ($domain): string => $this->normalisiert((string) $domain),
            $roh,
        )));
    }

    /**
     * Die Empfaenger, die NICHT auf einer eigenen Domain liegen — leer heisst:
     * darf ohne Rueckfrage hinaus.
     *
     * Ein Eintrag, der keine Adresse ist, zaehlt als fremd. Eine Pruefung,
     * die bei unlesbarer Eingabe durchlaesst, ist keine.
     *
     * @param  iterable<array{email: string, name?: string|null}|string>  ...$listen
     * @return list<string>
     */
    public function fremde(iterable ...$listen): array
    {
        $fremd = [];

        foreach ($listen as $liste) {
            foreach ($liste as $eintrag) {
                $adresse = trim(is_array($eintrag) ? (string) ($eintrag['email'] ?? '') : (string) $eintrag);

                if (! $this->istEigene($adresse)) {
                    $fremd[] = $adresse;
                }
            }
        }

        return array_values(array_unique($fremd));
    }

    /**
     * @param  iterable<array{email: string, name?: string|null}|string>  ...$listen
     */
    public function darfOhneRueckfrage(iterable ...$listen): bool
    {
        $irgendeiner = false;

        foreach ($listen as $liste) {
            foreach ($liste as $_) {
                $irgendeiner = true;
                break 2;
            }
        }

        // Ohne Empfaenger gibt es nichts zu senden — und nichts zu erlauben.
        return $irgendeiner && $this->fremde(...$listen) === [];
    }

    /** @return list<string> */
    public function eigeneDomains(): array
    {
        return $this->eigene;
    }

    private function istEigene(string $adresse): bool
    {
        // Genau ein @, beide Seiten belegt. Alles andere ist keine Adresse.
        if (substr_count($adresse, '@') !== 1) {
            return false;
        }

        [$lokal, $domain] = explode('@', $adresse);

        if ($lokal === '' || $domain === '') {
            return false;
        }

        return in_array($this->normalisiert($domain), $this->eigene, true);
    }

    private function normalisiert(string $domain): string
    {
        $domain = rtrim(mb_strtolower(trim($domain)), '.');

        // Umlautdomains in ihrer ASCII-Form vergleichen, sonst waeren
        // `xn--…` und die Schreibweise mit Umlaut zwei verschiedene.
        if ($domain !== '' && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            if (is_string($ascii) && $ascii !== '') {
                return $ascii;
            }
        }

        return $domain;
    }
}

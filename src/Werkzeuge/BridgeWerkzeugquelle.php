<?php

namespace Peppermint\Mailbox\Werkzeuge;

use Peppermint\AiBrainBridge\Facades\AiBrain;
use Peppermint\AiBrainBridge\Verbund\Bruecke;
use RuntimeException;

/**
 * Die Produkt-Seite: ueber die Bruecke beim AI Brain fragen — und nur dort.
 *
 * Das Brain ist die Nabe und hat selbst einen Mailbrowser mit eigenen Verben;
 * die gehoeren in die Leiste. Andere PRODUKTE werden seit dem 11.12.2026
 * nicht mehr ueber das Brain abgefragt (pm #11321): Produkte reden direkt
 * miteinander.
 *
 * ## Die Rechte entscheidet immer die Gegenstelle
 *
 * Hier wird nichts geprueft. Ob DIESE Person DIESES Verb ausloesen darf,
 * entscheidet die Nabe, mit ihren eigenen Rollen und ihrer eigenen
 * Postfach-Freigabe.
 *
 * Das ist keine Bequemlichkeit, sondern die Lehre aus zwei Vorfaellen
 * (Memories #4003, #4009): Eine Sichtbarkeitsregel, die anderswo
 * nachgebildet wird, laeuft auseinander — und dann oeffnet die Nachbildung
 * etwas, das das Original zugehalten haette.
 */
class BridgeWerkzeugquelle implements SuchendeWerkzeugquelle
{
    private const HUB_SLUG = 'ai-brain';

    private const HUB = ['slug' => self::HUB_SLUG, 'key' => self::HUB_SLUG, 'label' => 'AI Brain'];

    private const WERKZEUG_LISTE = 'list-mailbox-actions-tool';

    private const WERKZEUG_AUSLOESEN = 'run-mailbox-action-tool';

    public function anbieter(): array
    {
        if (! Bruecke::eingerichtet()) {
            // Die Bruecke ist Pflicht, ihre EINRICHTUNG nicht garantiert:
            // AI Brain hat das Paket, ohne es einzurichten — es ist der Hub.
            // Dann bleiben die eigenen Verben, und zwar vollstaendig.
            return [];
        }

        return [self::HUB];
    }

    public function holen(string $slug, Vorgang $vorgang, string $adresse): array
    {
        $this->nurDieNabe($slug);

        return Auspacken::liste((array) AiBrain::call(self::WERKZEUG_LISTE, $vorgang->toArray()));
    }

    public function ausloesen(string $slug, string $schluessel, Vorgang $vorgang, array $daten, string $adresse): array
    {
        // Der Schluessel reist OHNE Systemkuerzel: Drueben ist er in seinem
        // eigenen Haus eindeutig, und das Kuerzel ist eine Sicht von hier.
        // Schickte man es mit, muesste jedes System wissen, wie es anderswo
        // heisst.
        $nutzlast = $vorgang->toArray() + ['action' => $schluessel, 'input' => $daten];

        $this->nurDieNabe($slug);

        return Auspacken::ergebnis((array) AiBrain::call(self::WERKZEUG_AUSLOESEN, $nutzlast));
    }

    public function auswaehlen(string $slug, string $schluessel, string $feld, string $suche, Vorgang $vorgang, string $adresse): array
    {
        /*
         * Dieselbe Faehigkeit wie das Auflisten, nur mit `field` und `query`
         * dabei. Ein Stand drueben, der die beiden noch nicht kennt,
         * antwortet mit seiner VERB-Liste — darum packt `Auspacken::auswahl()`
         * nur aus, was wirklich nach Treffern aussieht, und gibt sonst nichts
         * heraus. Eine Verbliste als Auswahl anzubieten waere die schlimmere
         * Antwort: zwanzig Knoepfe, die nichts auswaehlen.
         */
        $nutzlast = $vorgang->toArray() + ['action' => $schluessel, 'field' => $feld, 'query' => $suche];

        $this->nurDieNabe($slug);

        return Auspacken::auswahl((array) AiBrain::call(self::WERKZEUG_LISTE, $nutzlast));
    }

    /**
     * Ein anderes System als die Nabe ist hier nicht erreichbar — laut, denn
     * eine leere Antwort laese sich als „dort gibt es nichts zu tun".
     */
    private function nurDieNabe(string $slug): void
    {
        if ($slug !== self::HUB_SLUG) {
            throw new RuntimeException("„{$slug}\" wird nicht ueber AI Brain abgefragt — hier antwortet nur die Nabe selbst.");
        }
    }
}

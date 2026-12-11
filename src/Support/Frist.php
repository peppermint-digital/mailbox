<?php

namespace Peppermint\Mailbox\Support;

use Closure;
use Peppermint\Mailbox\Exceptions\FristAbgelaufen;

/**
 * Bis wann ein Aufruf am Postfach fertig sein muss.
 *
 * ## Warum ein Timeout je Verbindung nicht genügt
 *
 * Ein Webaufruf hat EIN Zeitfenster (PHP-FPM bricht in Produktion nach 60 s
 * ab, ohne Logzeile). Ein Postfachaufruf besteht aber aus vielen Schritten:
 * verbinden, anmelden, je Ordner suchen, je Treffer holen. Jeder darf für sich
 * kurz sein und die Summe trotzdem zu lang. Deshalb läuft hier EINE Uhr, und
 * jeder Schritt bekommt nur, was noch übrig ist.
 *
 * Dieselbe Frist darf an mehrere Postfächer gehen: Sie gilt dann für alle
 * zusammen.
 *
 * ## Die Reserve
 *
 * Nach einer Suche kommt meist noch etwas, etwa das Holen der Treffer.
 * `searchAll()` fängt deshalb keinen Ordner mehr an, wenn nur noch die Reserve
 * übrig ist. Ohne sie verbrauchte die Suche alles, und ihre Treffer ließen
 * sich nicht mehr lesen.
 */
final class Frist
{
    private readonly float $beginn;

    private readonly Closure $uhr;

    private function __construct(
        private readonly float $sekunden,
        private readonly float $reserve,
        ?Closure $uhr,
    ) {
        $this->uhr = $uhr ?? static fn (): float => hrtime(true) / 1e9;
        $this->beginn = ($this->uhr)();
    }

    /**
     * @param  (Closure(): float)|null  $uhr  Sekunden; für Tests austauschbar
     */
    public static function sekunden(float $sekunden, float $reserve = 0, ?Closure $uhr = null): self
    {
        return new self($sekunden, $reserve, $uhr);
    }

    /** Was noch übrig ist, nie unter null. */
    public function rest(): float
    {
        return max(0.0, $this->sekunden - (($this->uhr)() - $this->beginn));
    }

    public function abgelaufen(): bool
    {
        return $this->rest() <= 0;
    }

    /** Ist nur noch die Reserve übrig? Dann beginnt keine Suche mehr. */
    public function nurNochReserve(): bool
    {
        return $this->rest() <= $this->reserve;
    }

    /** @throws FristAbgelaufen */
    public function pruefen(): void
    {
        if ($this->abgelaufen()) {
            throw $this->ueberschritten();
        }
    }

    public function ueberschritten(): FristAbgelaufen
    {
        return FristAbgelaufen::nach($this->sekunden);
    }
}

<?php

namespace Peppermint\Mailbox\Exceptions;

use Peppermint\Mailbox\Imap\RetryPolicy;
use Peppermint\Mailbox\Support\Frist;
use RuntimeException;

/**
 * Die {@see Frist} des Aufrufers ist um, bevor das Postfach fertig war.
 *
 * Ein eigener Typ, weil die {@see RetryPolicy} genau diesen Fehler NICHT
 * wiederholen darf — er liest sich sonst wie ein Leitungsfehler, und jede
 * Wiederholung verlängerte, was die Frist gerade begrenzen soll.
 */
class FristAbgelaufen extends RuntimeException
{
    public static function nach(float $sekunden): self
    {
        return new self(sprintf(
            'Das Postfach ist in %d Sekunden nicht fertig geworden.',
            (int) round($sekunden),
        ));
    }
}

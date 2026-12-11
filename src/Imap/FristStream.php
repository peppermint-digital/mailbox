<?php

namespace Peppermint\Mailbox\Imap;

use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use Peppermint\Mailbox\Support\Frist;

/**
 * Ein IMAP-Strom, der die {@see Frist} des Aufrufers einhält (#1732).
 *
 * Der `timeout` der IMAP-Bibliothek gilt nur für den Verbindungsaufbau. Beim
 * Lesen zählt PHPs `default_socket_timeout` (60 s), und die Bibliothek liest
 * nach einem Ablauf noch ein zweites Mal: Ein hängender Server hält einen
 * einzigen Befehl damit rund 120 s fest, egal was als `timeout` angegeben ist.
 */
class FristStream extends ImapStream
{
    public function __construct(private readonly Frist $frist) {}

    public function open(string $transport, string $host, int $port, int $timeout, array $options = []): bool
    {
        $this->frist->pruefen();

        $offen = parent::open($transport, $host, $port, min($timeout, (int) ceil($this->frist->rest())), $options);

        // Auch die Verschlüsselung bei STARTTLS liest, ohne hier vorbeizukommen.
        $this->zeitBegrenzen();

        return $offen;
    }

    public function fgets(): string|false
    {
        $this->zeitBegrenzen();

        $zeile = parent::fgets();

        $this->zeitPruefen();

        return $zeile;
    }

    public function read(int $length): string|false
    {
        $daten = '';

        // Stückweise, weil die Frist sonst bei einem tröpfelnden Anhang nach
        // jedem Tropfen von vorn begänne.
        while (strlen($daten) < $length && $this->opened() && ! feof($this->stream)) {
            $this->zeitBegrenzen();

            $stueck = fread($this->stream, $length - strlen($daten));

            $this->zeitPruefen();

            if ($stueck === false) {
                return false;
            }

            $daten .= $stueck;
        }

        return $this->opened() ? $daten : false;
    }

    private function zeitBegrenzen(): void
    {
        $this->frist->pruefen();

        if ($this->opened()) {
            $rest = $this->frist->rest();
            $sekunden = (int) $rest;

            // Nie 0/0: Das hieße für PHP „gar nicht warten".
            stream_set_timeout($this->stream, $sekunden, max(1000, (int) (($rest - $sekunden) * 1e6)));
        }
    }

    private function zeitPruefen(): void
    {
        // Gewartet wird genau bis zum Ende der Frist — ist die Wartezeit um,
        // ist es die Frist auch, selbst wenn die Uhr eine Millisekunde nachgeht.
        if ($this->meta()['timed_out'] ?? false) {
            throw $this->frist->ueberschritten();
        }
    }
}

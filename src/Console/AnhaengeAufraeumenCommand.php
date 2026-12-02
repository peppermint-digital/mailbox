<?php

namespace Peppermint\Mailbox\Console;

use Illuminate\Console\Command;
use Peppermint\Mailbox\Sending\Anhangsablage;

/**
 * Abgelaufene Uploads der {@see Anhangsablage} entfernen.
 *
 * Das Ablegen raeumt nebenbei schon auf. Der Befehl ist fuer den Planer, damit
 * eine Datei nicht liegen bleibt, nur weil danach niemand mehr hochlaedt.
 */
class AnhaengeAufraeumenCommand extends Command
{
    protected $signature = 'mailbox:anhaenge-aufraeumen';

    protected $description = 'Entfernt abgelaufene Mail-Anhänge, die Agenten hochgeladen haben';

    public function handle(Anhangsablage $ablage): int
    {
        $this->info($ablage->aufraeumen().' abgelaufene Ablage(n) entfernt.');

        return self::SUCCESS;
    }
}

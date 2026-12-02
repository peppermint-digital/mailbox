<?php

namespace Peppermint\Mailbox\Sending;

use Peppermint\Mailbox\Exceptions\VersandGescheitert;
use Peppermint\Mailbox\Http\HandlesSending;
use Peppermint\Mailbox\Models\MailAccount;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;

/**
 * Eine Nachricht hinausgeben — ohne HTTP dazwischen (02.12.2026, Auftrag
 * „mail-anhang").
 *
 * ## Warum das aus dem Endpunkt herausgezogen ist
 *
 * Bis v0.225.1 stand dieser Ablauf in {@see HandlesSending::versenden()}
 * und gab eine `JsonResponse` zurueck. Ein MCP-Werkzeug, das eine Mail
 * verschicken soll, haette ihn deshalb nachbauen muessen — und eine zweite
 * Abschrift ist genau die Stelle, an der die Regel „nach dem Hinausgeben ist
 * nichts mehr ein Fehlschlag" vergessen wird. Jetzt nehmen Oberflaeche und
 * Agent denselben Weg.
 *
 * ## Die Reihenfolge ist der Vertrag
 *
 * 1. Bauen. 2. Hinausgeben — scheitert das, kommt {@see VersandGescheitert},
 *    und es ist NICHTS verschickt.
 * 3. Kopie in „Gesendet", wenn der Anbieter sie nicht selbst ablegt. Ein
 *    Fehlschlag hier steht im Ergebnis (`false`), wirft aber nie: Die Mail ist
 *    draussen, und wer jetzt eine Fehlermeldung liest, schickt sie zweimal.
 */
class Versand
{
    public function __construct(private readonly Mailer $mailer = new Mailer) {}

    /**
     * @param  bool  $anbieterLegtKopieAb  Exchange, Office 365, Gmail: `true` — dann wird nicht angehaengt.
     *
     * @throws VersandGescheitert wenn die Nachricht NICHT hinausging
     */
    public function senden(MailAccount $konto, Outgoing $nachricht, bool $anbieterLegtKopieAb = false): Gesendet
    {
        $mime = $this->mailer->build($konto, $nachricht);

        try {
            (new SymfonyMailer($this->mailer->transportFor($konto)))->send($mime);
        } catch (\Throwable $e) {
            throw new VersandGescheitert('Die Nachricht konnte nicht versendet werden: '.$e->getMessage(), previous: $e);
        }

        $messageId = (string) $mime->getHeaders()->get('Message-ID')?->getBodyAsString();

        // Ab hier ist die Nachricht draussen.
        $kopie = $anbieterLegtKopieAb ? null : $this->mailer->copyToSent($konto, $mime);

        return new Gesendet($messageId, $kopie, $mime);
    }
}

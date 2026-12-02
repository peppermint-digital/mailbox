<?php

namespace Peppermint\Mailbox\Sending;

use Peppermint\Mailbox\Exceptions\EntwurfsAnhaengeNichtLesbar;
use Peppermint\Mailbox\Http\BearbeitetEntwuerfe;
use Peppermint\Mailbox\Mailboxes;
use Peppermint\Mailbox\Models\MailAccount;

/**
 * Einen abgelegten Entwurf so verschicken, wie er im Postfach liegt — ohne
 * Browser dazwischen (02.12.2026, Auftrag „mail-anhang").
 *
 * Die Regeln dafuer stehen schon in {@see BearbeitetEntwuerfe}: Anhaenge VOR
 * dem Versand holen und bei einem Fehlschlag nicht senden; den Entwurf erst
 * NACH dem Versand abloesen, und in den Papierkorb statt endgueltig, wenn die
 * Kopie in „Gesendet" fehlt. Diese Klasse benutzt denselben Zug, statt ihn
 * abzuschreiben.
 */
class Entwurfsversand
{
    use BearbeitetEntwuerfe;

    /**
     * Der Entwurf als ausgehende Nachricht — oder `null`, wenn er nicht mehr
     * im Ordner liegt.
     *
     * @return array{nachricht: Outgoing, entwurf: array<string, mixed>}|null
     *
     * @throws EntwurfsAnhaengeNichtLesbar
     */
    public function laden(MailAccount $konto, string $ordner, int|string $uid): ?array
    {
        $entwurf = Mailboxes::for($konto)->message($ordner, $uid);

        if ($entwurf === null) {
            return null;
        }

        $anhaenge = $this->entwurfsAnhaenge($konto, $ordner, $uid);

        $kopfzeilen = array_filter([
            'In-Reply-To' => $this->klammern($entwurf['in_reply_to'] ?? null),
            'References' => $entwurf['references'] ?? null,
        ], static fn ($wert): bool => is_string($wert) && trim($wert) !== '');

        return [
            'nachricht' => new Outgoing(
                subject: (string) ($entwurf['subject'] ?? ''),
                html: $this->entwurfsRumpf($entwurf),
                to: array_values($entwurf['to'] ?? []),
                cc: array_values($entwurf['cc'] ?? []),
                bcc: array_values($entwurf['bcc'] ?? []),
                text: ($entwurf['body_text'] ?? '') !== '' ? (string) $entwurf['body_text'] : null,
                rawAttachments: $anhaenge,
                headers: $kopfzeilen,
            ),
            'entwurf' => $entwurf,
        ];
    }

    public function abloesen(MailAccount $konto, string $ordner, int|string $uid, ?bool $kopieInGesendet): void
    {
        $this->entwurfAbloesen($konto, $ordner, $uid, $kopieInGesendet);
    }

    /**
     * Die Formatierer liefern `In-Reply-To` mal mit, mal ohne spitze Klammern.
     * Ohne Klammern erkennt das Mailprogramm des Empfaengers den Bezug nicht.
     */
    private function klammern(?string $id): ?string
    {
        $id = trim((string) $id);

        if ($id === '') {
            return null;
        }

        return str_starts_with($id, '<') ? $id : '<'.$id.'>';
    }
}

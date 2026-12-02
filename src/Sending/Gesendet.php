<?php

namespace Peppermint\Mailbox\Sending;

use Peppermint\Mailbox\Http\BearbeitetEntwuerfe;
use Symfony\Component\Mime\Email as MimeEmail;

/**
 * Was nach einem gelungenen Versand feststeht.
 *
 * `kopieInGesendet`: `true` abgelegt, `false` versucht und gescheitert, `null`
 * gar nicht versucht, weil der Anbieter sie selbst ablegt. Die Unterscheidung
 * zwischen `false` und `null` braucht {@see BearbeitetEntwuerfe::entwurfAbloesen()}:
 * Nur bei `false` gibt es KEINE Kopie, und der Entwurf darf nicht endgueltig
 * verschwinden.
 */
final class Gesendet
{
    public function __construct(
        public readonly string $messageId,
        public readonly ?bool $kopieInGesendet,
        public readonly MimeEmail $mime,
    ) {}
}

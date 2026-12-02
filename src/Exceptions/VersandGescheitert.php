<?php

namespace Peppermint\Mailbox\Exceptions;

/**
 * Die Nachricht ging NICHT hinaus.
 *
 * Nur fuer diesen einen Fall: Alles, was nach dem Hinausgeben schiefgeht
 * (Kopie in „Gesendet", Buchfuehrung des Produkts), ist kein Fehlschlag des
 * Versands und wirft diese Ausnahme nie. Wer sie faengt, darf sich darauf
 * verlassen, dass ein zweiter Versuch keine Doppelung erzeugt.
 */
class VersandGescheitert extends \RuntimeException {}

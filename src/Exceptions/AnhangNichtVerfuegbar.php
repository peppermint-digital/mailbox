<?php

namespace Peppermint\Mailbox\Exceptions;

/**
 * Ein hochgeladener Anhang ist fuer diesen Aufruf nicht zu haben — unbekannt,
 * abgelaufen, von einer anderen Person hochgeladen, oder die Grenzen sind
 * ueberschritten.
 *
 * Die Meldung ist fuer den Aufrufer geschrieben und sagt, was zu tun ist.
 * Unbekannt und fremd lauten absichtlich gleich: Wer eine fremde Kennung
 * raet, soll nicht erfahren, dass es sie gibt.
 */
class AnhangNichtVerfuegbar extends \RuntimeException {}

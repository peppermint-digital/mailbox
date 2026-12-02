<?php

namespace Peppermint\Mailbox\Http;

use Illuminate\Http\Request;
use Peppermint\Mailbox\Exceptions\EntwurfsAnhaengeNichtLesbar;
use Peppermint\Mailbox\Mailboxes;
use Peppermint\Mailbox\Models\MailAccount;

/**
 * Einen Entwurf weiterbearbeiten — in jedem Produkt derselbe Weg.
 *
 * ## Warum das hierhergehoert und nicht in vier Controller
 *
 * Gemeldet von Bastian am 31.10.2026: „In der Verwaltung lassen sich
 * Entwuerfe im Mail-Browser nicht weiterbearbeiten, im Manager schon."
 *
 * Die Erkennung des Ordners war nie das Problem — `looksLikeFolder()` findet
 * `Entw&APw-rfe` genauso wie `Drafts` oder die Marke `\Drafts`. Es fehlte
 * schlicht die zweite Haelfte: Nur der Projekt-Manager hatte in seinem
 * Controller den Code, der einen Entwurf in den Verfasser laedt und ihn beim
 * Senden abloest. Die anderen drei hatten eine Verfassen-Seite ohne jede
 * Entwurfs-Unterstuetzung — und folglich blieb auch der Knopf weg, denn die
 * Leseansicht zeigt ihn nur, wenn das Produkt einen Rueckruf dafuer hat.
 *
 * Das ist genau die Form, gegen die dieses Paket gebaut ist: Eine Faehigkeit,
 * die in einem Produkt gewachsen ist und in den anderen drei fehlt, ohne dass
 * jemand das entschieden haette.
 *
 * ## Was das Produkt beisteuert
 *
 * Zwei Zeilen: den Zug einbinden und das Ergebnis von
 * {@see entwurfAusAnfrage()} an die Verfassen-Seite durchreichen. Mehr nicht —
 * die Route und die Seite gehoeren dem Produkt, alles dazwischen liegt hier.
 *
 * ## Die drei Dinge, die hier teuer erkauft sind
 *
 * Sie stehen im Manager seit Bug #1155 und wandern mit, weil sie sonst in drei
 * Produkten neu gelernt werden muessten:
 *
 * 1. **Ein Entwurf ohne HTML bleibt nicht leer.** Hat ein Entwurf nur
 *    `body_text`, stuende die Maske ohne Rueckfall leer da und der Mensch
 *    schriebe alles noch einmal.
 *
 *    Hier stand bis zum 31.10.2026 „Entwuerfe, die ein anderes System abgelegt
 *    hat (nanoclaw ueber Graph oder IMAP), haben OFT nur `body_text`". Als
 *    allgemeine Aussage ist das nicht belegt, und fuer das Postfach, um das es
 *    ging, ist es falsch: `mail-rollout3` hat am 31.10.2026 vier Entwuerfe an
 *    henneberg@ nachgesehen, darunter zwei von nanoclaw (27.10. und 29.10.) —
 *    **alle vier trugen `body_html`**, in der Form `<meta http-equiv=…>Text<br>`.
 *    Office 365 bzw. Graph legt dort immer einen HTML-Teil an, und das
 *    Entwurfs-Werkzeug von AI Brain erzeugt ebenfalls HTML aus dem Text.
 *
 *    Der Rueckfall bleibt trotzdem, und zwar als das, was er ist: ein Riegel
 *    gegen einen Fall, der an diesem Postfach nicht vorkommt, aber vorkommen
 *    KANN — ein per IMAP-`append` abgelegter Entwurf aus einem Skript muss
 *    keinen HTML-Teil haben. Er kostet vier Zeilen; eine leere Maske kostet
 *    einen ganzen Text.
 * 2. **Die Anhaenge kommen aus dem ENTWURF, nicht aus dem Browser** — und sie
 *    muessen VOR dem Versand geholt werden. Bis zum Versand ist der Entwurf
 *    die einzige Kopie seiner Dateien.
 * 3. **Der Entwurf wird erst NACH erfolgreichem Versand entfernt**, und ein
 *    Fehlschlag dabei darf nie als „Fehler beim Senden" ankommen. Sonst
 *    schickt jemand eine Mail ein zweites Mal, die laengst drausssen ist.
 */
trait BearbeitetEntwuerfe
{
    /**
     * Der Entwurf, mit dem die Verfassen-Seite vorbelegt werden soll.
     *
     * `null`, wenn keiner angefragt ist oder er nicht mehr im Postfach liegt.
     * Beides ist kein Fehler: Wer den Entwurf inzwischen woanders geloescht
     * hat, soll eine leere Maske bekommen und keine Fehlerseite.
     *
     * @return array{account_id: int|string, folder: string, uid: int|string, to: array, cc: array, bcc: array, subject: string, body_html: string, attachments: list<array{filename: string, size: int}>}|null
     */
    protected function entwurfAusAnfrage(Request $request, MailAccount $konto): ?array
    {
        $ordner = $request->query('draft_folder');
        $uid = $request->query('draft_uid');

        if (! is_string($ordner) || $ordner === '' || $uid === null || $uid === '') {
            return null;
        }

        try {
            $nachricht = Mailboxes::for($konto)->message($ordner, is_numeric($uid) ? (int) $uid : (string) $uid);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        if ($nachricht === null) {
            return null;
        }

        return [
            /*
             * Das Konto reist MIT dem Entwurf (31.10.2026, Befund von
             * mail-rollout3).
             *
             * Die Verfassen-Seiten in CRM, Verwaltung und AI Brain setzen ihr
             * Konto auf `accounts[0]` — die erste Zeile der Liste. Bei einem
             * Entwurf aus einem ZWEITEN Postfach ginge die Nachricht damit
             * ueber das falsche Konto hinaus, und abgeloest wuerde der Entwurf
             * auch nicht: Das Abloesen fragt dasselbe falsche Postfach.
             *
             * Das Produkt soll das nicht selbst zusammensuchen muessen. Wer
             * den Entwurf hat, hat auch sein Konto — also reist es mit.
             */
            'account_id' => $konto->id,
            'folder' => $ordner,
            'uid' => is_numeric($uid) ? (int) $uid : (string) $uid,
            'to' => $nachricht['to'] ?? [],
            'cc' => $nachricht['cc'] ?? [],
            /*
             * Die Blindkopie steht im Entwurf, wenn der Ablegende sie selbst
             * geschrieben hat (Symfony laesst sie beim Bauen weg, siehe
             * Bug #1202; `mail-draft-update-tool` und Outlook schreiben sie).
             * Seit v0.226.0 liest der Formatierer sie mit — vorher stand hier
             * `[]`, und ein wiederaufgenommener Entwurf verlor sie still.
             */
            'bcc' => $nachricht['bcc'] ?? [],
            'subject' => (string) ($nachricht['subject'] ?? ''),
            'body_html' => $this->entwurfsRumpf($nachricht),
            /*
             * Nur Name und Groesse, nicht der Inhalt (Bug #1155, zweite
             * Haelfte). Die Dateien gehen beim Senden mit, aus dem Entwurf —
             * zu SEHEN waren sie bisher trotzdem nicht, und bei einer Mail,
             * die eine Rechnung ankuendigt, ist Vertrauen zu wenig.
             *
             * Der Inhalt bleibt draussen: Er wuerde die Seitenantwort um die
             * volle Dateigroesse aufblaehen, fuer eine Liste von Namen.
             */
            'attachments' => array_values(array_map(
                static fn (array $anhang): array => [
                    'filename' => (string) ($anhang['filename'] ?? 'Anhang'),
                    'size' => (int) ($anhang['size'] ?? 0),
                ],
                $nachricht['attachments'] ?? [],
            )),
        ];
    }

    /**
     * Der Rumpf fuer den Editor — mit Rueckfall auf den Text.
     *
     * `nl2br(e(...))`: Erst entschaerfen, dann Umbrueche setzen. Andersherum
     * waere das `<br>` gleich wieder Text.
     *
     * @param  array<string, mixed>  $nachricht
     */
    protected function entwurfsRumpf(array $nachricht): string
    {
        $html = (string) ($nachricht['body_html'] ?? '');

        if ($html !== '') {
            return $html;
        }

        $text = (string) ($nachricht['body_text'] ?? '');

        return $text === '' ? '' : nl2br(e($text));
    }

    /**
     * Die Anhaenge des Entwurfs, mit Bytes — VOR dem Versand zu holen.
     *
     * ## Ein Fehlschlag hier bricht ab und sendet NICHT
     *
     * Hier stand bis zum 31.10.2026 ein `catch`, das den Fehler meldete und
     * eine leere Liste zurueckgab. Die Nachricht ging dann ohne ihre Anhaenge
     * hinaus — und der Absender erfuhr es nicht.
     *
     * Der Projekt-Manager bricht in diesem Fall ab, und das ist die richtige
     * Entscheidung: **Lieber nicht gesendet als ohne die Rechnung.** Eine Mail
     * ohne den angekuendigten Anhang laesst sich nicht zurueckholen; ein
     * Abbruch mit klarer Meldung kostet einen zweiten Versuch.
     *
     * Beim Umzug ins Paket war das verlorengegangen — gefunden von
     * `mail-rollout3` beim Vergleich gegen den Manager. Genau die Sorte
     * Einzelheit, die beim Herausziehen einer Faehigkeit als Kleinkram
     * aussieht.
     *
     * KEINE Anhaenge zu haben ist etwas anderes als sie nicht holen zu
     * KOENNEN. Das Erste ist eine leere Liste, das Zweite diese Ausnahme.
     *
     * @return list<array{contents: string, filename: string, mime?: string|null}>
     *
     * @throws EntwurfsAnhaengeNichtLesbar
     */
    protected function entwurfsAnhaenge(MailAccount $konto, ?string $ordner, int|string|null $uid): array
    {
        if ($ordner === null || $ordner === '' || $uid === null || $uid === '') {
            return [];
        }

        try {
            $postfach = Mailboxes::for($konto);

            /*
             * ZUERST nachsehen, ob der Entwurf ueberhaupt noch da ist
             * (31.10.2026, Befund von mail-2b).
             *
             * `attachments()` gibt fuer eine Nachricht, die es nicht mehr
             * gibt, eine LEERE LISTE heraus — nachgesehen in
             * `Imap\MailboxClient::attachments()`, Zeile „if (! $nachricht)
             * return []". Das ist fuer sich richtig, hier aber genau der
             * stille Verlust, gegen den dieser ganze Zug gebaut ist: Die
             * Nachricht ginge ohne ihre Anhaenge hinaus, und der Absender
             * erfuehre es nie.
             *
             * Der Fall war im normalen Ablauf erreichbar: Entwurf oeffnen,
             * „Als Entwurf speichern" (die Vorfassung wird entfernt), dann
             * doch senden — mit der Kennung der entfernten Fassung. Die
             * Oberflaeche schreibt die Fassung seit v0.200.0 fort, aber zwei
             * offene Fenster oder ein anderer Klient genuegen weiterhin.
             *
             * Ein Abruf mehr auf einem Weg, der schon mehrere macht, gegen
             * einen Verlust, den niemand bemerkt: Das ist kein Tauschgeschaeft,
             * ueber das man lange nachdenkt.
             */
            if ($postfach->message($ordner, $uid) === null) {
                throw new EntwurfsAnhaengeNichtLesbar(
                    'Dieser Entwurf liegt nicht mehr im Postfach — vermutlich wurde er inzwischen gespeichert '
                    .'oder gelöscht. Die Nachricht wurde NICHT gesendet, weil ihre Anhänge daran hängen. '
                    .'Bitte die Seite neu laden und erneut senden.'
                );
            }

            $dateien = $postfach->attachments($ordner, $uid);
        } catch (EntwurfsAnhaengeNichtLesbar $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            throw new EntwurfsAnhaengeNichtLesbar(
                'Die Anhänge des Entwurfs konnten nicht geladen werden. Die Nachricht wurde NICHT gesendet — '
                .'ohne ihre Anhänge hinauszugehen wäre schlimmer als ein zweiter Versuch.',
                previous: $e,
            );
        }

        return array_values(array_map(static fn (array $datei): array => [
            'contents' => $datei['contents'],
            'filename' => $datei['filename'],
            'mime' => $datei['mime_type'] ?? null,
        ], $dateien));
    }

    /**
     * Den Entwurf abloesen, nachdem die Nachricht draussen ist.
     *
     * ## Warum `purge()` und nicht `delete()` — mit einer Ausnahme
     *
     * `purge()` loescht endgueltig, und der Vertrag nennt genau diesen Fall
     * beim Namen: „a draft that was just replaced". `delete()` legt in den
     * Papierkorb, und ein Papierkorb, der sich mit jeder Zwischenfassung eines
     * Entwurfs fuellt, ist nichts, was jemand bestellt hat.
     *
     * **Die Ausnahme ist der Grund, warum hier ueberhaupt unterschieden wird.**
     * Endgueltig loeschen darf man nur, wenn es noch eine Kopie GIBT. Die
     * Kopie in „Gesendet" kann fehlschlagen, ohne dass der Versand scheitert
     * (so ist es gewollt, siehe {@see HandlesSending::versenden()}). Faellt sie
     * aus und wuerde der Entwurf trotzdem endgueltig geloescht, stuende der
     * Mensch mit NICHTS da: keine Kopie im Gesendet-Ordner und kein Entwurf.
     *
     * Deshalb: `$kopie === false` heisst „wir wissen, dass keine Kopie
     * entstanden ist" → Papierkorb statt endgueltig. `true` heisst „Kopie
     * liegt", `null` heisst „der Anbieter legt sie selbst ab" — in beiden
     * Faellen ist der Entwurf wirklich entbehrlich.
     *
     * Ein Fehlschlag hier wird gemeldet und verschluckt. Die Nachricht ist
     * drausssen; nichts danach darf beim Absender als Fehler ankommen.
     */
    protected function entwurfAbloesen(MailAccount $konto, ?string $ordner, int|string|null $uid, ?bool $kopie): void
    {
        if ($ordner === null || $ordner === '' || $uid === null || $uid === '') {
            return;
        }

        try {
            $postfach = Mailboxes::for($konto);

            if ($kopie === false) {
                $postfach->delete($ordner, $uid);

                return;
            }

            $postfach->purge($ordner, $uid);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

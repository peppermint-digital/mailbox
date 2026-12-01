<?php

use DirectoryTree\ImapEngine\Support\Str as ImapEngineStr;
use Peppermint\Mailbox\Imap\MailboxClient;
use Peppermint\Mailbox\Imap\RetryPolicy;
use Peppermint\Mailbox\Models\MailAccount;

/**
 * Die restlichen Verben aus #5844: Sonderordner, Zählen, Archivieren,
 * Token-Suche, Verbindungstest.
 *
 * Jedes lag nur im Manager. Was hier geprüft wird, ist nicht die Mechanik —
 * die ist klein — sondern die Entscheidungen: Kennzeichnung schlägt Namen,
 * schon archiviert ist kein Fehlschlag, und die Volltextsuche allein
 * entscheidet nichts.
 */
/** Wie verbKlient, aber mit dem losen Formatierer — fuer Zeilen statt Zustand. */
function verbKlientMitFormatierer(array $ordner): MailboxClient
{
    return new MailboxClient(
        account: MailAccount::fromRemote([
            'id' => 1, 'email' => 'post@example.test', 'password' => 'geheim',
            'imap_host' => 'imap.example.test', 'auth_type' => 'password',
            'oauth_access_token' => null, 'oauth_token_expires_at' => null,
        ]),
        retry: new RetryPolicy(maxRetries: 1, sleeper: fn () => null, jitter: fn () => 0.0),
        connector: fn () => suchPostfach($ordner),
    );
}

function verbKlient(array $ordner): MailboxClient
{
    return new MailboxClient(
        account: MailAccount::fromRemote([
            'id' => 1, 'email' => 'post@example.test', 'password' => 'geheim',
            'imap_host' => 'imap.example.test', 'auth_type' => 'password',
            'oauth_access_token' => null, 'oauth_token_expires_at' => null,
        ]),
        retry: new RetryPolicy(maxRetries: 1, sleeper: fn () => null, jitter: fn () => 0.0),
        connector: fn () => suchPostfach($ordner),
    );
}

describe('Sonderordner (IMAP)', function () {
    it('nimmt die Kennzeichnung, nicht den Namen', function () {
        // Ein Ordner „Ablage" mit \Archive ist das Archiv — auch wenn weiter
        // oben einer steht, der zufaellig „Archiv" heisst.
        $klient = verbKlient([
            suchOrdner('Archiv-alt', []),
            suchOrdner('Ablage', ['\\Archive']),
        ]);

        expect($klient->specialFolder('Archive'))->toBe('Ablage');
    });

    it('faellt auf den Namen zurueck, wenn nichts gekennzeichnet ist', function () {
        $klient = verbKlient([suchOrdner('INBOX', []), suchOrdner('Gesendete Elemente', [])]);

        expect($klient->specialFolder('Sent'))->toBe('Gesendete Elemente');
    });

    it('ist null, wenn es ihn nicht gibt', function () {
        expect(verbKlient([suchOrdner('INBOX', [])])->specialFolder('Archive'))->toBeNull();
    });
});

describe('Zaehlen seit (IMAP)', function () {
    it('zaehlt nur, was neuer ist', function () {
        $klient = verbKlient([suchOrdner('INBOX', [], [
            kettenNachricht(1, 'neu', '2026-09-05T10:00:00+00:00'),
            kettenNachricht(2, 'auch neu', '2026-09-04T10:00:00+00:00'),
            kettenNachricht(3, 'alt', '2026-09-01T10:00:00+00:00'),
        ])]);

        $anzahl = $klient->countNewSince('INBOX', new DateTimeImmutable('2026-09-03T00:00:00+00:00'));

        expect($anzahl)->toBe(2);
    });

    it('antwortet auf einen unbekannten Ordner mit null Treffern', function () {
        expect(verbKlient([suchOrdner('INBOX', [])])->countNewSince('Weg', new DateTimeImmutable('2026-01-01')))
            ->toBe(0);
    });
});

describe('Archivieren (IMAP)', function () {
    it('zaehlt schon Archiviertes als erledigt, nicht als Fehlschlag', function () {
        // Sonst sieht ein zweiter Klick kaputt aus.
        $klient = verbKlient([suchOrdner('Archiv', ['\\Archive'])]);

        expect($klient->archive('Archiv', [1, 2, 3]))->toBe(['archived' => 3, 'failed' => 0]);
    });

    it('meldet alles als gescheitert, wenn es gar kein Archiv gibt', function () {
        // Ehrlicher als ein stilles „erledigt" auf einem Postfach ohne Archiv.
        $klient = verbKlient([suchOrdner('INBOX', ['\\Inbox'])]);

        expect($klient->archive('INBOX', [1, 2]))->toBe(['archived' => 0, 'failed' => 2]);
    });

    it('fragt bei einer leeren Auswahl gar nicht erst nach', function () {
        $klient = verbKlient([]);

        expect($klient->archive('INBOX', []))->toBe(['archived' => 0, 'failed' => 0]);
    });
});

describe('Token-Suche (IMAP)', function () {
    it('entscheidet an der Message-ID, nicht an der Volltextsuche', function () {
        // Die Volltextsuche ist alles, was IMAP hat — sie trifft auch eine
        // Mail, die den Token nur zitiert. Die waere hier ein Fehlgriff.
        $token = 'abc-123-token';
        $klient = verbKlient([suchOrdner('Sent', ['\\Sent'], [
            kettenNachricht(7, 'Probe', '2026-09-05T10:00:00+00:00', "<probe.{$token}@example.test>"),
            kettenNachricht(8, 'Zitiert nur', '2026-09-05T11:00:00+00:00', '<echt@example.test>'),
        ])]);

        expect($klient->findByToken('Sent', $token))->toBe([7]);
    });

    /*
     * P2 (gemeldet von aibrain-mail-verschieben, 01.12.2026): Die Volltextsuche
     * (TEXT) fand bei Office 365 die Message-ID aelterer Mails NICHT — die
     * Suche in der Kopfzeile (HEADER Message-ID) fand dieselbe Mail. Gesucht
     * wird deshalb dort, wo das Token steht. HEADER trifft auch Teilstuecke,
     * entschieden wird weiter an der Message-ID.
     */
    it('sucht das Token in der Kopfzeile Message-ID und nicht im Volltext', function () {
        $token = 'abc-123-token';
        $ordner = suchOrdner('Sent', ['\\Sent'], [
            kettenNachricht(7, 'Probe', '2026-09-05T10:00:00+00:00', "<probe.{$token}@example.test>"),
        ]);

        expect(verbKlient([$ordner])->findByToken('Sent', $token))->toBe([7])
            ->and($ordner->gesucht['header'] ?? null)->toBe(['Message-ID', $token])
            ->and($ordner->gesucht)->not->toHaveKey('text');
    });
});

describe('Verbindungstest', function () {
    it('sagt bei Erfolg, was gefunden wurde', function () {
        $ergebnis = verbKlient([suchOrdner('INBOX', []), suchOrdner('Sent', [])])->probe();

        expect($ergebnis['ok'])->toBeTrue()
            ->and($ergebnis['message'])->toContain('2 Ordner');
    });

    it('gibt den Wortlaut des Servers weiter, statt ihn auszulegen', function () {
        // „Nein" ohne Grund schickt jemanden ins falsche Feld.
        $klient = new MailboxClient(
            account: MailAccount::fromRemote([
                'id' => 1, 'email' => 'post@example.test', 'password' => 'falsch',
                'imap_host' => 'imap.example.test', 'auth_type' => 'password',
                'oauth_access_token' => null, 'oauth_token_expires_at' => null,
            ]),
            retry: new RetryPolicy(maxRetries: 0, sleeper: fn () => null, jitter: fn () => 0.0),
            connector: fn () => throw new RuntimeException('AUTHENTICATIONFAILED Invalid credentials'),
        );

        $ergebnis = $klient->probe();

        expect($ergebnis['ok'])->toBeFalse()
            ->and($ergebnis['message'])->toContain('AUTHENTICATIONFAILED');
    });
});

describe('dieselben Verben ueber JMAP', function () {
    it('findet den Sonderordner an der Rolle', function () {
        expect(jmapKlient()->specialFolder('Sent'))->toBe('Sent Items');
    });

    it('laesst den Server zaehlen — aber nicht ueber die Obergrenze hinaus', function () {
        // Ein Produkt, das ueber IMAP hoechstens `scan` bekommt, darf ueber
        // JMAP nicht ploetzlich eine andere Zahl sehen.
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/query' => [['Email/query', ['total' => 999], 'c0']],
        ]);

        expect($klient->batch(fn ($p) => $p->countNewSince('Inbox', new DateTimeImmutable('2026-09-01'), scan: 50)))
            ->toBe(50);
    });

    it('archiviert mehrere in EINEM Aufruf', function () {
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/set' => [['Email/set', ['updated' => ['m1' => null, 'm2' => null]], 's0']],
        ], $protokoll);

        // „Archives" traegt keine Rolle im Fake — der Namensrueckfall greift.
        $ergebnis = $klient->batch(fn ($p) => $p->archive('Inbox', ['m1', 'm2']));

        $aufrufe = collect($protokoll)->last()['payload']['methodCalls'];

        expect($ergebnis)->toBe(['archived' => 2, 'failed' => 0])
            ->and($aufrufe)->toHaveCount(1)
            ->and(array_keys($aufrufe[0][1]['update']))->toBe(['m1', 'm2']);
    });

    it('meldet einen Verbindungsfehler mit dem Wortlaut des Servers', function () {
        $klient = jmapKlient(['Mailbox/get' => [['error', ['type' => 'accountNotFound'], 'f0']]]);

        $ergebnis = $klient->probe();

        expect($ergebnis['ok'])->toBeFalse()
            ->and($ergebnis['message'])->toContain('accountNotFound');
    });
});

describe('alle Anhaenge auf einmal', function () {
    it('laesst Inline-BILDER weg, aber nicht ein inline PDF', function () {
        // Das Bild steht schon im Rumpf; es noch einmal anzuhaengen wuerde es
        // beim Weiterleiten verdoppeln. Ein PDF ist eine Datei, die jemand
        // angehaengt hat — egal was die Disposition sagt.
        $mail = [
            'id' => 'm1',
            'attachments' => [
                ['blobId' => 'b1', 'name' => 'logo.png', 'type' => 'image/png', 'cid' => 'logo@x'],
                ['blobId' => 'b2', 'name' => 'Vertrag.pdf', 'type' => 'application/pdf', 'cid' => 'v@x'],
                ['blobId' => 'b3', 'name' => 'Angebot.pdf', 'type' => 'application/pdf', 'disposition' => 'attachment'],
            ],
        ];

        $klient = jmapKlient(['Email/get' => [['Email/get', ['list' => [$mail]], 'e0']], 'blob' => 'BYTES']);

        $anhaenge = $klient->attachments('Inbox', 'm1');

        expect(array_column($anhaenge, 'filename'))->toBe(['Vertrag.pdf', 'Angebot.pdf'])
            ->and($anhaenge[0]['mime_type'])->toBe('application/pdf')
            ->and($anhaenge[0]['contents'])->toBe('BYTES');
    });

    it('ist leer, wenn es die Nachricht nicht mehr gibt', function () {
        $klient = jmapKlient(['Email/get' => [['Email/get', ['list' => []], 'e0']]]);

        expect($klient->attachments('Inbox', 'weg'))->toBe([]);
    });
});

describe('eine Nachricht ablegen', function () {
    it('laedt sie hoch und legt sie dann ab — zwei Schritte, ein Verb', function () {
        // JMAP trennt beides. Genau deshalb gibt es das Verb: Ein Produkt soll
        // davon nichts wissen muessen.
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'upload' => ['blobId' => 'blob-neu'],
            'Email/import' => [['Email/import', ['created' => ['neu' => ['id' => 'm-neu']]], 'i0']],
        ], $protokoll);

        $kennung = $klient->batch(fn ($p) => $p->append('Sent Items', "From: a@b\r\n\r\nText", ['\\Seen']));

        $hochladen = collect($protokoll)->first(fn (array $a): bool => $a['method'] === 'POST_RAW');
        $ablegen = collect($protokoll)->last()['payload']['methodCalls'][0][1];

        expect($kennung)->toBe('m-neu')
            ->and($hochladen['url'])->toContain('/jmap/upload/c/')
            ->and($hochladen['payload']['__raw'])->toContain('From: a@b')
            ->and($ablegen['emails']['neu']['blobId'])->toBe('blob-neu')
            ->and($ablegen['emails']['neu']['mailboxIds'])->toBe(['e' => true])
            // IMAP-Kennzeichen werden uebersetzt — der Aufrufer schreibt
            // weiter \Seen.
            ->and($ablegen['emails']['neu']['keywords'])->toBe(['$seen' => true]);
    });

    it('macht aus einer Absage beim Ablegen keinen stillen Erfolg', function () {
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/import' => [['Email/import', ['notCreated' => ['neu' => ['type' => 'tooLarge']]], 'i0']],
        ]);

        expect(fn () => $klient->batch(fn ($p) => $p->append('Sent Items', 'Text')))
            ->toThrow(RuntimeException::class, 'tooLarge');
    });

    it('legt nicht in einen Ordner ab, den es nicht gibt', function () {
        // Ohne das laege die gesendete Kopie irgendwo — oder nirgends.
        expect(fn () => jmapKlient()->append('Gibt-Es-Nicht', 'Text'))
            ->toThrow(RuntimeException::class, 'Folder not found');
    });

    /*
     * Das Eingangsdatum (#9115).
     *
     * Ein Umzug legt Nachrichten ab, die es schon gibt. Ohne `receivedAt`
     * setzt der Server seine eigene Uhr — und ein Postfach, in dem alle
     * 70.000 Nachrichten am Umzugstag eingegangen sind, hat vollstaendige
     * Bytes und keine Sortierung mehr. Auffallen wuerde es erst, wenn jemand
     * eine alte Mail sucht, und dann ist die Quelle womoeglich abgeschaltet.
     */
    it('gibt das Eingangsdatum mit, wenn der Aufrufer eines kennt', function () {
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'upload' => ['blobId' => 'blob-alt'],
            'Email/import' => [['Email/import', ['created' => ['neu' => ['id' => 'm-alt']]], 'i0']],
        ], $protokoll);

        $klient->batch(fn ($p) => $p->append(
            'Sent Items',
            "From: a@b\r\n\r\nText",
            ['\\Seen'],
            new DateTimeImmutable('2019-03-07 08:14:55', new DateTimeZone('UTC')),
        ));

        $ablegen = collect($protokoll)->last()['payload']['methodCalls'][0][1];

        expect($ablegen['emails']['neu']['receivedAt'])->toBe('2019-03-07T08:14:55Z');
    });

    it('laesst das Feld WEG, wenn kein Datum kommt', function () {
        /*
         * Die wichtigere Richtung. Eine Gesendet-Kopie und ein Entwurf sind
         * JETZT entstanden; dort ist die Uhr des Servers die richtige Antwort.
         * Ein Feld, das immer mitgeht, waere eine Behauptung ueber einen
         * Zeitpunkt, den der Aufrufer nicht kennt.
         */
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'upload' => ['blobId' => 'blob-neu'],
            'Email/import' => [['Email/import', ['created' => ['neu' => ['id' => 'm-neu']]], 'i0']],
        ], $protokoll);

        $klient->batch(fn ($p) => $p->append('Sent Items', "From: a@b\r\n\r\nText", ['\\Seen']));

        $ablegen = collect($protokoll)->last()['payload']['methodCalls'][0][1];

        expect($ablegen['emails']['neu'])->not->toHaveKey('receivedAt');
    });

    it('rechnet eine fremde Zeitzone nach UTC, statt sie mitzuschleppen', function () {
        /*
         * Der Nutzer lebt in Europe/Berlin, die Quelle liefert oft Ortszeit.
         * Wuerde der Zeitstempel ungerechnet mit einem Z dahinter geschrieben,
         * waere jede Nachricht eine oder zwei Stunden daneben — gleichmaessig,
         * also unauffaellig. 09:14:55 in Berlin (Winter, +01:00) ist 08:14:55 UTC.
         */
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'upload' => ['blobId' => 'blob-tz'],
            'Email/import' => [['Email/import', ['created' => ['neu' => ['id' => 'm-tz']]], 'i0']],
        ], $protokoll);

        $klient->batch(fn ($p) => $p->append(
            'Sent Items',
            'Text',
            [],
            new DateTimeImmutable('2019-03-07 09:14:55', new DateTimeZone('Europe/Berlin')),
        ));

        $ablegen = collect($protokoll)->last()['payload']['methodCalls'][0][1];

        expect($ablegen['emails']['neu']['receivedAt'])->toBe('2019-03-07T08:14:55Z');
    });

    it('wirft, wenn ein IMAP-Postfach das Datum nicht halten kann', function () {
        /*
         * Fail-closed, und das ist der Punkt. IMAPs APPEND kennt ein Datum
         * (RFC 3501), die Bibliothek darunter gibt es nicht her. Es still
         * fallen zu lassen waere die gefaehrlichere Variante: Der Umzug
         * meldete Erfolg und lieferte ein Postfach mit falschen Daten.
         *
         * Wer OHNE Datum anhaengt, merkt davon nichts — deshalb wirft es nur
         * hier und nicht im Normalfall.
         */
        expect(fn () => verbKlient([])->append(
            'Sent Items',
            'Text',
            [],
            new DateTimeImmutable('2019-03-07 08:14:55'),
        ))->toThrow(RuntimeException::class, 'arrival date');
    });
});

describe('endgueltig loeschen', function () {
    it('nimmt nicht den Umweg ueber den Papierkorb', function () {
        // Fuer den ersetzten Entwurf: Ein Papierkorb, der sich mit jeder
        // Zwischenfassung fuellt, ist auch nicht das Gewuenschte.
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/set' => [['Email/set', ['destroyed' => ['m1']], 's0']],
        ], $protokoll);

        expect($klient->purge('Drafts', 'm1'))->toBeTrue();

        $aufruf = collect($protokoll)->last()['payload']['methodCalls'][0][1];

        expect($aufruf['destroy'])->toBe(['m1'])
            ->and($aufruf)->not->toHaveKey('update');
    });

    it('antwortet mit false, wenn die Nachricht schon weg ist', function () {
        $klient = jmapKlient(['Email/set' => [['Email/set', [
            'destroyed' => [],
            'notDestroyed' => ['m1' => ['type' => 'notFound']],
        ], 's0']]]);

        expect($klient->purge('Drafts', 'm1'))->toBeFalse();
    });
});

describe('was seit dem letzten Lauf dazukam', function () {
    it('grenzt ueber IMAP auf den uid-Bereich danach ein', function () {
        // Eine hoehere uid heisst: Der Server hat sie spaeter gesehen. Das ist
        // NICHT dasselbe wie ein spaeteres Datum — und fuer einen Index genau
        // das Richtige.
        $ordner = suchOrdner('INBOX', [], [
            kettenNachricht(11, 'neu', '2026-09-05T10:00:00+00:00', '<a@x>'),
        ]);

        $zeilen = verbKlientMitFormatierer([$ordner])->newerThan('INBOX', 10, 50);

        expect($ordner->gesucht['uid'] ?? null)->toBe([11, INF])
            ->and($zeilen)->toHaveCount(1)
            // Kein IMAP-Objekt nach draussen.
            ->and($zeilen[0])->not->toHaveKey('message');
    });

    /*
     * P1 (gemeldet von aibrain-mail-verschieben, 01.12.2026): Der Vertrag sagt
     * „newest first" — geliefert wurde aufsteigend, gemessen an einem echten
     * Postfach: olderThan(53905, 3) -> [53885, 53900, 53904]. Der Server gibt
     * UID FETCH in UID-Reihenfolge zurueck, egal wie gefragt wurde.
     */
    it('liefert rueckwaerts die neueste zuerst, wie der Vertrag sagt', function () {
        // Aufsteigend, wie der Server sie liefert.
        $ordner = suchOrdner('INBOX', [], [
            kettenNachricht(5, 'alt', '2026-09-01T10:00:00+00:00', '<a@x>'),
            kettenNachricht(8, 'mittel', '2026-09-02T10:00:00+00:00', '<b@x>'),
            kettenNachricht(9, 'juenger', '2026-09-03T10:00:00+00:00', '<c@x>'),
        ]);

        $zeilen = verbKlientMitFormatierer([$ordner])->olderThan('INBOX', 10, 3);

        expect(array_column($zeilen, 'uid'))->toBe([9, 8, 5]);
    });

    it('geht rueckwaerts nicht unter uid 1 — und fragt dann gar nicht erst', function () {
        // Sonst fragt ein frischer Index den Server nach dem Bereich 1 bis 0.
        // Der Ordner ist absichtlich NICHT leer: Ohne den Riegel kaeme hier
        // etwas zurueck.
        $ordner = suchOrdner('INBOX', [], [kettenNachricht(1, 'die einzige', '2026-09-05T10:00:00+00:00', '<a@x>')]);

        expect(verbKlientMitFormatierer([$ordner])->olderThan('INBOX', 1))->toBe([])
            ->and($ordner->gesucht)->toBe([]);
    });

    it('fragt ueber JMAP nach der Ankunftszeit der Bezugsnachricht', function () {
        // JMAP kennt keine uids. Es kennt, wann etwas ankam.
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/get' => [['Email/get', ['list' => [['id' => 'm5', 'receivedAt' => '2026-09-05T10:00:00Z']]], 'e0']],
            'Email/query' => [
                ['Email/query', ['ids' => ['m5', 'm6'], 'total' => 2], 'q0'],
                ['Email/get', ['list' => [
                    ['id' => 'm5', 'subject' => 'die Bezugsnachricht', 'attachments' => []],
                    ['id' => 'm6', 'subject' => 'danach', 'attachments' => []],
                ]], 'g0'],
            ],
        ], $protokoll);

        $zeilen = $klient->batch(fn ($p) => $p->newerThan('Inbox', 'm5', 20));

        $filter = collect($protokoll)->last()['payload']['methodCalls'][0][1]['filter'];

        expect($filter['after'])->toBe('2026-09-05T10:00:00Z')
            // Die Grenze ist einschliessend — die Bezugsnachricht selbst
            // gehoert nicht ins Ergebnis.
            ->and(array_column($zeilen, 'subject'))->toBe(['danach']);
    });

    /*
     * P3 (gemeldet von aibrain-mail-verschieben, 01.12.2026): JMAP `before` ist
     * streng kleiner (RFC 8621), `after` schliesst ein. Mails mit DERSELBEN
     * Ankunftszeit wie die Bezugsnachricht fielen beim Rueckwaertsblaettern
     * heraus. Jetzt entscheidet bei Gleichstand die Kennung: kleinere id gilt
     * als aelter, groessere als neuer — so taucht keine Mail in beiden
     * Richtungen auf und keine in keiner.
     */
    it('verliert rueckwaerts keine Mail mit derselben Ankunftszeit', function () {
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/get' => [['Email/get', ['list' => [['id' => 'm5', 'receivedAt' => '2026-09-05T10:00:00Z']]], 'e0']],
            'Email/query' => [
                ['Email/query', ['ids' => ['m6', 'm5', 'm4', 'm3'], 'total' => 4], 'q0'],
                ['Email/get', ['list' => [
                    ['id' => 'm6', 'subject' => 'gleiche Sekunde, groessere id', 'receivedAt' => '2026-09-05T10:00:00Z', 'attachments' => []],
                    ['id' => 'm5', 'subject' => 'die Bezugsnachricht', 'receivedAt' => '2026-09-05T10:00:00Z', 'attachments' => []],
                    ['id' => 'm4', 'subject' => 'gleiche Sekunde, kleinere id', 'receivedAt' => '2026-09-05T10:00:00Z', 'attachments' => []],
                    ['id' => 'm3', 'subject' => 'davor', 'receivedAt' => '2026-09-05T09:00:00Z', 'attachments' => []],
                ]], 'g0'],
            ],
        ], $protokoll);

        $zeilen = $klient->batch(fn ($p) => $p->olderThan('Inbox', 'm5', 20));

        $filter = collect($protokoll)->last()['payload']['methodCalls'][0][1]['filter'];

        // Einschliesslich derselben Sekunde gefragt …
        expect($filter['before'])->toBe('2026-09-05T10:00:01Z')
            // … und bei Gleichstand nach Kennung entschieden.
            ->and(array_column($zeilen, 'subject'))->toBe(['gleiche Sekunde, kleinere id', 'davor']);
    });

    it('nimmt vorwaerts bei gleicher Ankunftszeit nur die groessere Kennung', function () {
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/get' => [['Email/get', ['list' => [['id' => 'm5', 'receivedAt' => '2026-09-05T10:00:00Z']]], 'e0']],
            'Email/query' => [
                ['Email/query', ['ids' => ['m7', 'm6', 'm5', 'm4'], 'total' => 4], 'q0'],
                ['Email/get', ['list' => [
                    ['id' => 'm7', 'subject' => 'spaeter', 'receivedAt' => '2026-09-05T11:00:00Z', 'attachments' => []],
                    ['id' => 'm6', 'subject' => 'gleiche Sekunde, groessere id', 'receivedAt' => '2026-09-05T10:00:00Z', 'attachments' => []],
                    ['id' => 'm5', 'subject' => 'die Bezugsnachricht', 'receivedAt' => '2026-09-05T10:00:00Z', 'attachments' => []],
                    ['id' => 'm4', 'subject' => 'gleiche Sekunde, kleinere id', 'receivedAt' => '2026-09-05T10:00:00Z', 'attachments' => []],
                ]], 'g0'],
            ],
        ], $protokoll);

        $zeilen = $klient->batch(fn ($p) => $p->newerThan('Inbox', 'm5', 20));

        expect(array_column($zeilen, 'subject'))->toBe(['spaeter', 'gleiche Sekunde, groessere id']);
    });

    it('raet nicht, wenn es die Bezugsnachricht nicht mehr gibt', function () {
        // Ein Index, der raet, verdoppelt Zeilen. Geprueft wird deshalb nicht
        // nur das leere Ergebnis, sondern dass gar keine Abfrage rausging.
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/get' => [['Email/get', ['list' => []], 'e0']],
        ], $protokoll);

        expect($klient->batch(fn ($p) => $p->newerThan('Inbox', 'weg')))->toBe([]);

        $abfragen = collect($protokoll)->filter(
            fn (array $a): bool => ($a['payload']['methodCalls'][0][0] ?? '') === 'Email/query'
        );

        expect($abfragen)->toBeEmpty();
    });
});

describe('nur die Kennungen', function () {
    it('holt ueber IMAP keine Inhalte — das ist der ganze Punkt', function () {
        // Ohne withHeaders/withFlags/withBody ueberspringt die Bibliothek den
        // FETCH und liefert allein die Nummern aus UID SEARCH ALL.
        $ordner = suchOrdner('INBOX', [], [
            kettenNachricht(3, 'a', '2026-09-03T10:00:00+00:00'),
            kettenNachricht(7, 'b', '2026-09-04T10:00:00+00:00'),
        ]);

        $kennungen = verbKlientMitFormatierer([$ordner])->handles('INBOX');

        expect($kennungen)->toBe([3, 7])
            ->and($ordner->gesucht['ohne'] ?? [])->toBe(['headers', 'flags', 'body']);
    });

    it('fragt ueber JMAP nur die Abfrage, nicht die Nachrichten dazu', function () {
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/query' => [['Email/query', ['ids' => ['m1', 'm2', 'm3']], 'q0']],
        ], $protokoll);

        $kennungen = $klient->batch(fn ($p) => $p->handles('Inbox'));

        $aufrufe = collect($protokoll)->last()['payload']['methodCalls'];

        expect($kennungen)->toBe(['m1', 'm2', 'm3'])
            // EIN Methodenaufruf, kein Email/get daneben.
            ->and($aufrufe)->toHaveCount(1)
            ->and($aufrufe[0][0])->toBe('Email/query');
    });

    it('antwortet auf einen unbekannten Ordner leer', function () {
        expect(verbKlientMitFormatierer([suchOrdner('INBOX', [])])->handles('Weg'))->toBe([]);
    });
});

it('holt fuer den Erstlauf die neuesten Zeilen ohne Rumpf', function () {
    // Nicht page(): das formatiert, und Formatieren fasst den Rumpf an. Ein
    // Index ueber siebzig Ordner zu je zweihundert Zeilen zahlte das
    // vierzehntausendmal fuer Text, den er wegwirft.
    $ordner = suchOrdner('INBOX', [], [
        kettenNachricht(9, 'neu', '2026-09-05T10:00:00+00:00', '<a@x>'),
    ]);

    $zeilen = verbKlientMitFormatierer([$ordner])->newest('INBOX', 200);

    expect($zeilen)->toHaveCount(1)
        ->and($zeilen[0]['subject'])->toBe('neu')
        ->and($zeilen[0])->not->toHaveKey('preview')
        ->and($zeilen[0])->not->toHaveKey('message')
        ->and($ordner->gesucht['limit'] ?? null)->toBe(200);
});

it('baut den offenen Bereich als von:* — nicht als einzelne Kennung', function () {
    // Der Grund fuer INF statt '*' oder null, und er ist eine Eigenschaft der
    // Bibliothek, nicht unsere Wahl: '*' wirft (sie verlangt int|float|null),
    // null ergibt die EINE Kennung statt aller darueber. Der Zuwachs-Lauf des
    // Verzeichnisses lief deshalb monatelang ins Leere.
    expect(ImapEngineStr::set(501, INF))->toBe('501:*')
        ->and(ImapEngineStr::set(501, null))->toBe('501')
        ->and(ImapEngineStr::set(1, 499))->toBe('1:499');
});

<?php

use Peppermint\Mailbox\Imap\MailboxClient;
use Peppermint\Mailbox\Imap\MessageFormatter;
use Peppermint\Mailbox\Imap\RetryPolicy;
use Peppermint\Mailbox\Models\MailAccount;
use Peppermint\Mailbox\Search\Criteria;
use Peppermint\Mailbox\Support\Frist;

/**
 * Die Suche — das erste der Verben, die dem Vertrag fehlten (#5844).
 *
 * Sie lag bisher nur im Manager (ImapService, 1763 Zeilen). CRM und Verwaltung
 * hatten deshalb nie eine. Hier steht sie einmal, fuer beide Transporte.
 */

/** Ein Formatierer, der jede Nachricht nimmt — geprueft wird die Suche, nicht die Formatierung. */
function loserFormatierer(): MessageFormatter
{
    return new class extends MessageFormatter
    {
        // Parametertyp darf in PHP erweitert werden; die Fakes sind keine
        // ImapEngine-Nachrichten und sollen es auch nicht sein.
        public function summary(mixed $message): array
        {
            return ['uid' => $message->uid, 'subject' => $message->subject, 'date' => $message->date];
        }
    };
}

/** Ein Ordner, dessen Nachrichten-Abfrage mitschreibt, wonach gesucht wurde. */
function suchOrdner(string $pfad, array $flags = [], array $nachrichten = [], bool $sperrt = false): object
{
    return new class($pfad, $flags, $nachrichten, $sperrt)
    {
        public array $gesucht = [];

        public function __construct(
            private string $pfad,
            private array $flags,
            private array $nachrichten,
            private bool $sperrt,
        ) {}

        public function path(): string
        {
            return $this->pfad;
        }

        public function name(): string
        {
            return $this->pfad;
        }

        public function flags(): array
        {
            return $this->flags;
        }

        /**
         * Wie ein echter Ordner: MESSAGES und UIDVALIDITY.
         *
         * Seit dem Kopfzeilen-Verzeichnis (#6119) fragt die Listenseite danach,
         * statt zu zaehlen — ein Befehl wie vorher, halb so teuer, und die
         * Gueltigkeit kommt mit.
         */
        public function status(): array
        {
            return [
                'MESSAGES' => (string) count($this->nachrichten),
                'UIDVALIDITY' => '14',
                'UIDNEXT' => (string) (count($this->nachrichten) + 1),
            ];
        }

        public function messages(): object
        {
            if ($this->sperrt) {
                throw new RuntimeException("Ordner gesperrt: {$this->pfad}");
            }

            return new class($this->nachrichten, $this)
            {
                public function __construct(private array $nachrichten, private $ordner) {}

                public function newest(): static
                {
                    return $this;
                }

                /**
                 * Eine Spanne (`newerThan`) ODER eine Liste von Kennungen.
                 *
                 * Die Liste filtert wirklich. Sonst gaebe die Attrappe auf die
                 * Frage „die Flags dieser fuenfundzwanzig" die Flags von allen
                 * heraus, und ein Test koennte nicht sehen, ob die Seite
                 * zuviel fragt — genau das, was dieses Paket heute zweimal
                 * uebersehen hat.
                 */
                public function uid(int|string|array $von, int|float|null $bis = null): static
                {
                    if (is_array($von)) {
                        $this->ordner->gesucht['kennungen'] = $von;

                        $gesucht = array_map('strval', $von);

                        $this->nachrichten = array_values(array_filter(
                            $this->nachrichten,
                            static fn (object $n): bool => in_array((string) $n->uid(), $gesucht, true),
                        ));

                        return $this;
                    }

                    $this->ordner->gesucht['uid'] = [$von, $bis];

                    return $this;
                }

                /** Wie beim Server: die Gesamtzahl im Ordner, vor dem limit(). */
                public function count(): int
                {
                    return count($this->nachrichten);
                }

                public function text(string $w): static
                {
                    $this->ordner->gesucht['text'] = $w;

                    return $this;
                }

                public function from(string $w): static
                {
                    $this->ordner->gesucht['from'] = $w;

                    return $this;
                }

                public function subject(string $w): static
                {
                    $this->ordner->gesucht['subject'] = $w;

                    return $this;
                }

                public function since(DateTimeInterface $w): static
                {
                    $this->ordner->gesucht['since'] = $w->format('Y-m-d');

                    return $this;
                }

                public function unseen(): static
                {
                    $this->ordner->gesucht['unseen'] = true;

                    return $this;
                }

                public function header(string $kopf, string $wert): static
                {
                    $this->ordner->gesucht['header'] = [$kopf, $wert];

                    return $this;
                }

                public function withHeaders(): static
                {
                    $this->ordner->gesucht['mit'][] = 'kopf';

                    return $this;
                }

                public function withBodyStructure(): static
                {
                    // Die Liste zaehlt Anhaenge aus der BODYSTRUCTURE statt aus
                    // dem Rumpf, den sie gar nicht laedt (Bug #1025).
                    $this->ordner->gesucht['mit'][] = 'struktur';

                    return $this;
                }

                public function withoutHeaders(): static
                {
                    $this->ordner->gesucht['ohne'][] = 'headers';

                    return $this;
                }

                public function withoutFlags(): static
                {
                    $this->ordner->gesucht['ohne'][] = 'flags';

                    return $this;
                }

                public function withoutBody(): static
                {
                    $this->ordner->gesucht['ohne'][] = 'body';

                    return $this;
                }

                public function withFlags(): static
                {
                    $this->ordner->gesucht['mit'][] = 'flags';

                    return $this;
                }

                public function limit(int $n): static
                {
                    $this->ordner->gesucht['limit'] = $n;
                    $this->nachrichten = array_slice($this->nachrichten, 0, $n);

                    return $this;
                }

                public function get(): array
                {
                    return $this->nachrichten;
                }
            };
        }
    };
}

function suchNachricht(int $uid, string $betreff, string $datum): object
{
    return new class($uid, $betreff, $datum)
    {
        public function __construct(public int $uid, public string $subject, public string $date) {}
    };
}

function suchPostfach(array $ordner): object
{
    return new class($ordner)
    {
        public function __construct(private array $ordner) {}

        public function folders(): object
        {
            return new class($this->ordner)
            {
                public function __construct(private array $ordner) {}

                public function get(): array
                {
                    return $this->ordner;
                }
            };
        }

        public function disconnect(): void {}
    };
}

function suchKlient(object $postfach): MailboxClient
{
    return new MailboxClient(
        account: MailAccount::fromRemote([
            'id' => 1, 'email' => 'post@example.test', 'password' => 'geheim',
            'imap_host' => 'imap.example.test', 'auth_type' => 'password',
            'oauth_access_token' => null, 'oauth_token_expires_at' => null,
        ]),
        retry: new RetryPolicy(maxRetries: 1, sleeper: fn () => null, jitter: fn () => 0.0),
        connector: fn () => $postfach,
        formatter: loserFormatierer(),
    );
}

describe('die Suchanfrage', function () {
    it('nimmt leere Angaben nicht als Suche', function () {
        expect(Criteria::fromArray([])->isEmpty())->toBeTrue()
            ->and(Criteria::fromArray(['text' => '   '])->isEmpty())->toBeTrue()
            ->and(Criteria::fromArray(['unseen' => true])->isEmpty())->toBeFalse();
    });

    it('liest das Datum genau einmal, statt es jedem Transport zu ueberlassen', function () {
        $c = Criteria::fromArray(['since' => '2026-09-01 08:30:00']);

        expect($c->since)->toBeInstanceOf(DateTimeImmutable::class);
    });

    it('nimmt eine Message-ID als vollwertige Suche', function () {
        // Vorher war sie keine: Eine Anfrage, die NUR die Message-ID nennt,
        // haette als „leer" gegolten und waere abgewiesen worden.
        expect(Criteria::fromArray(['message_id' => '<a@b.test>'])->isEmpty())->toBeFalse();
    });

    it('fuehrt die Message-ID ohne spitze Klammern, egal wie sie hereinkommt', function () {
        foreach (['<a@b.test>', 'a@b.test', '  <a@b.test>  '] as $form) {
            expect(Criteria::fromArray(['message_id' => $form])->messageId)->toBe('a@b.test');
        }
    });

    it('laesst die Gross- und Kleinschreibung der Message-ID in Ruhe', function () {
        // RFC 5322: der lokale Teil ist empfindlich. Wer kleinschreibt, sucht
        // womoeglich eine andere Mail — und findet nichts, was wie ein
        // sauberes „gibt es nicht" aussieht.
        expect(Criteria::fromArray(['message_id' => '<AbC@Example.TEST>'])->messageId)->toBe('AbC@Example.TEST');
    });

    it('uebersetzt die Message-ID in einen JMAP-Kopfzeilen-Filter', function () {
        $filter = Criteria::fromArray(['message_id' => 'a@b.test'])->toJmapFilter();

        // JMAP hat kein eigenes Feld dafuer; `header` ist der Weg.
        expect($filter['header'])->toBe(['Message-ID', '<a@b.test>']);
    });

    it('uebersetzt sich in einen JMAP-Filter', function () {
        $filter = Criteria::fromArray([
            'text' => 'Angebot', 'from' => 'kunde@example.test',
            'since' => '2026-09-01T00:00:00+02:00', 'unseen' => true,
        ])->toJmapFilter();

        expect($filter['text'])->toBe('Angebot')
            ->and($filter['from'])->toBe('kunde@example.test')
            // In UTC mit Z — ein lokaler Versatz wird von manchen Servern
            // stillschweigend ignoriert.
            ->and($filter['after'])->toBe('2026-08-31T22:00:00Z')
            // JMAP kennt kein NICHT: ungelesen ist die ABWESENHEIT von $seen.
            ->and($filter['notKeyword'])->toBe('$seen');
    });
});

describe('Suche in einem Ordner (IMAP)', function () {
    it('reicht alle Angaben an die Abfrage durch', function () {
        $ordner = suchOrdner('INBOX', ['\\Inbox'], [suchNachricht(1, 'Angebot', '2026-09-01T10:00:00+00:00')]);

        suchKlient(suchPostfach([$ordner]))->search('INBOX', Criteria::fromArray([
            'text' => 'Angebot', 'from' => 'kunde@x', 'subject' => 'A', 'since' => '2026-09-01', 'unseen' => true,
        ]), 25);

        expect($ordner->gesucht)->toMatchArray([
            'text' => 'Angebot', 'from' => 'kunde@x', 'subject' => 'A', 'since' => '2026-09-01', 'unseen' => true, 'limit' => 25,
        ]);
    });

    /**
     * Die Message-ID ist der einzige Schluessel, der eine Mail ueber einen
     * Umzug hinweg wiederfindet (#9832, Stufe 3). Eine UID gilt nur innerhalb
     * ihres Ordners und nur, solange die Mail dort liegt.
     */
    it('sucht nach der Message-ID im Kopf, in spitzen Klammern', function () {
        $ordner = suchOrdner('INBOX', ['\\Inbox'], [suchNachricht(1, 'Angebot', '2026-09-01T10:00:00+00:00')]);

        suchKlient(suchPostfach([$ordner]))->search('INBOX', Criteria::fromArray([
            'message_id' => 'abc123@example.test',
        ]), 25);

        // Im Kopf STEHT sie in spitzen Klammern — IMAP sucht woertlich.
        expect($ordner->gesucht['header'])->toBe(['Message-ID', '<abc123@example.test>']);
    });

    it('sortiert nach Datum, nicht nach uid', function () {
        // uid sagt, wann der Server die Mail sah — nicht, wann sie geschickt wurde.
        $ordner = suchOrdner('INBOX', [], [
            suchNachricht(9, 'alt', '2026-01-01T10:00:00+00:00'),
            suchNachricht(1, 'neu', '2026-09-01T10:00:00+00:00'),
        ]);

        [$zeilen, $gesamt] = suchKlient(suchPostfach([$ordner]))->search('INBOX', Criteria::fromArray(['text' => 'x']));

        expect($zeilen[0]['subject'])->toBe('neu')->and($gesamt)->toBe(2);
    });

    it('antwortet auf einen unbekannten Ordner leer', function () {
        [$zeilen, $gesamt] = suchKlient(suchPostfach([suchOrdner('INBOX')]))
            ->search('Gibt-Es-Nicht', Criteria::fromArray(['text' => 'x']));

        expect($zeilen)->toBe([])->and($gesamt)->toBe(0);
    });

    it('weist eine leere Suche ab, statt das ganze Postfach zu holen', function () {
        expect(fn () => suchKlient(suchPostfach([suchOrdner('INBOX')]))->search('INBOX', Criteria::fromArray([])))
            ->toThrow(InvalidArgumentException::class, 'every message');
    });
});

describe('Suche ueber alle Ordner (IMAP)', function () {
    $postfach = fn () => suchPostfach([
        suchOrdner('INBOX', ['\\Inbox'], [suchNachricht(1, 'Treffer Eingang', '2026-09-02T10:00:00+00:00')]),
        suchOrdner('Gel&APY-schte Elemente', ['\\Trash'], [suchNachricht(2, 'Weggeworfen', '2026-09-03T10:00:00+00:00')]),
        suchOrdner('Junk', ['\\Junk'], [suchNachricht(3, 'Spam', '2026-09-04T10:00:00+00:00')]),
        suchOrdner('Entw&APw-rfe', ['\\Drafts'], [suchNachricht(4, 'Nie abgeschickt', '2026-09-05T10:00:00+00:00')]),
        suchOrdner('Archiv', [], [suchNachricht(5, 'Treffer Archiv', '2026-09-01T10:00:00+00:00')]),
    ]);

    it('laesst Papierkorb und Spam aus — an der Kennzeichnung, nicht am Namen', function () use ($postfach) {
        // O365 liefert Ordnernamen UTF-7-kodiert; ein Namensvergleich auf
        // „geloescht" liefe dort ins Leere. Am echten Postfach gemessen: 10 von
        // 50 Treffern kamen aus dem Papierkorb, bevor das ueber die Flags lief.
        [$zeilen, $gesamt, $durchsucht] = suchKlient($postfach())->searchAll(Criteria::fromArray(['text' => 'x']));

        expect(array_column($zeilen, 'subject'))->not->toContain('Weggeworfen')
            ->and(array_column($zeilen, 'subject'))->not->toContain('Spam')
            ->and($gesamt)->toBe(3)
            ->and($durchsucht)->toBe(3);
    });

    it('FINDET den Entwurf — er ist der eigene Text, nicht geloeschte Post', function () use ($postfach) {
        /*
         * Hier stand bis zum 31.10.2026 das Gegenteil, in derselben Zeile wie
         * Papierkorb und Spam. Der Entwurfsordner traegt hier beides, was ihn
         * frueher ausgeschlossen hat: die Kennzeichnung `\Drafts` UND den
         * kodierten Namen `Entw&APw-rfe`. Beide Wege muessen ihn jetzt
         * durchlassen.
         *
         * Gefunden hat die Luecke eine Rollout-Session, die einen Pruefpunkt
         * nicht ausfuehren konnte: 0 Treffer in 20 Ordnern fuer ihre eigenen
         * Testentwuerfe.
         */
        [$zeilen] = suchKlient($postfach())->searchAll(Criteria::fromArray(['text' => 'x']));

        expect(array_column($zeilen, 'subject'))->toContain('Nie abgeschickt');
    });

    it('erkennt den Papierkorb an der Kennzeichnung, auch wenn der Name harmlos ist', function () {
        // Der Fall, den der Namensvergleich NICHT loest: ein Ordner heisst
        // „Ablage 2026" und traegt trotzdem \Trash.
        $klient = suchKlient(suchPostfach([
            suchOrdner('Ablage 2026', ['\\Trash'], [suchNachricht(1, 'Weggeworfen', '2026-09-02T10:00:00+00:00')]),
            suchOrdner('Archiv', [], [suchNachricht(2, 'Treffer', '2026-09-01T10:00:00+00:00')]),
        ]));

        [$zeilen, , $durchsucht] = $klient->searchAll(Criteria::fromArray(['text' => 'x']));

        expect(array_column($zeilen, 'subject'))->toBe(['Treffer'])
            ->and($durchsucht)->toBe(1);
    });

    it('erkennt ihn auch am kodierten Namen, wenn der Server keine Kennzeichen liefert', function () {
        // Der umgekehrte Fall: Server ohne Special-Use. Dann bleibt nur der
        // Name — und O365 liefert ihn UTF-7-kodiert.
        $klient = suchKlient(suchPostfach([
            suchOrdner('Gel&APY-schte Elemente', [], [suchNachricht(1, 'Weggeworfen', '2026-09-02T10:00:00+00:00')]),
            suchOrdner('Archiv', [], [suchNachricht(2, 'Treffer', '2026-09-01T10:00:00+00:00')]),
        ]));

        [$zeilen, , $durchsucht] = $klient->searchAll(Criteria::fromArray(['text' => 'x']));

        expect(array_column($zeilen, 'subject'))->toBe(['Treffer'])
            ->and($durchsucht)->toBe(1);
    });

    it('haengt an jede Zeile den Ordner, in dem sie gefunden wurde', function () use ($postfach) {
        /*
         * Am BETREFF festgemacht, nicht an der Position. Die Liste ist nach
         * Datum sortiert — als am 31.10.2026 die Entwuerfe dazukamen, wurde
         * aus `zeilen[0]` eine andere Mail, und der Test fiel, ohne dass an
         * dem, was er pruefen soll, etwas falsch war.
         *
         * Und der Ordner am Treffer ist seit demselben Tag mehr als eine
         * Angabe: Er ist der Grund, aus dem ein Entwurf im Suchergebnis
         * stehen darf, ohne mit einer normalen Mail verwechselt zu werden.
         */
        [$zeilen] = suchKlient($postfach())->searchAll(Criteria::fromArray(['text' => 'x']));

        $ordnerZu = array_combine(array_column($zeilen, 'subject'), array_column($zeilen, 'folder'));

        expect($ordnerZu['Treffer Eingang'])->toBe('INBOX')
            ->and($ordnerZu['Treffer Archiv'])->toBe('Archiv')
            ->and($ordnerZu['Nie abgeschickt'])->toBe('Entw&APw-rfe');
    });

    it('laesst einen gesperrten Ordner die Suche nicht beenden', function () {
        // Und er zaehlt nicht mit — die Zahl steht in der Oberfläche.
        $klient = suchKlient(suchPostfach([
            suchOrdner('INBOX', [], [suchNachricht(1, 'Da', '2026-09-02T10:00:00+00:00')]),
            suchOrdner('Kaputt', [], [], sperrt: true),
            suchOrdner('Archiv', [], [suchNachricht(2, 'Auch da', '2026-09-01T10:00:00+00:00')]),
        ]));

        [$zeilen, , $durchsucht] = $klient->searchAll(Criteria::fromArray(['text' => 'x']));

        expect($zeilen)->toHaveCount(2)->and($durchsucht)->toBe(2);
    });

    it('deckelt je Ordner und schneidet dann auf die Gesamtzahl', function () {
        $klient = suchKlient(suchPostfach([
            suchOrdner('INBOX', [], [
                suchNachricht(1, 'A', '2026-09-05T10:00:00+00:00'),
                suchNachricht(2, 'B', '2026-09-04T10:00:00+00:00'),
                suchNachricht(3, 'C', '2026-09-03T10:00:00+00:00'),
            ]),
        ]));

        [$zeilen, $gesamt] = $klient->searchAll(Criteria::fromArray(['text' => 'x']), limit: 1, perFolder: 2);

        expect($zeilen)->toHaveCount(1)->and($gesamt)->toBe(2);
    });
});

describe('Suche ueber alle Ordner (IMAP), unvollstaendig', function () {
    it('gibt heraus, was sie hat, und nennt die Ordner, die fehlen', function () {
        $postfach = suchPostfach([
            suchOrdner('INBOX', [], [suchNachricht(1, 'Da', '2026-09-02T10:00:00+00:00')]),
            suchOrdner('Papierkorb', ['\\Trash'], [suchNachricht(2, 'Weg', '2026-09-02T10:00:00+00:00')]),
            suchOrdner('Archiv', [], [suchNachricht(3, 'Nicht mehr', '2026-09-01T10:00:00+00:00')]),
            suchOrdner('Alt', [], [suchNachricht(4, 'Auch nicht', '2026-09-01T10:00:00+00:00')]),
        ]);

        // Die Uhr springt nach dem ersten Ordner: 31 von 40 s sind weg, die
        // Reserve von 10 ist angebrochen.
        $aufrufe = 0;
        $client = new MailboxClient(
            account: MailAccount::fromRemote([
                'id' => 1, 'email' => 'post@example.test', 'password' => 'geheim',
                'imap_host' => 'imap.example.test', 'auth_type' => 'password',
                'oauth_access_token' => null, 'oauth_token_expires_at' => null,
            ]),
            connector: fn () => $postfach,
            formatter: loserFormatierer(),
            frist: Frist::sekunden(40, reserve: 10, uhr: function () use (&$aufrufe) {
                // Beginn, Pruefung beim Verbinden, erster Ordner — dann spaet.
                return ++$aufrufe <= 3 ? 0.0 : 31.0;
            }),
        );

        [$zeilen, $gesamt, $durchsucht, $ausgelassen] = $client->searchAll(Criteria::fromArray(['text' => 'x']));

        expect(array_column($zeilen, 'subject'))->toBe(['Da'])
            ->and($gesamt)->toBe(1)
            ->and($durchsucht)->toBe(1)
            // Der Papierkorb fehlt hier zu Recht: Er gehoert nie zur Suche.
            ->and($ausgelassen)->toBe(['Archiv', 'Alt']);
    });

    it('nennt auch einen Ordner, der sich sperrt', function () {
        $client = suchKlient(suchPostfach([
            suchOrdner('INBOX', [], [suchNachricht(1, 'Da', '2026-09-02T10:00:00+00:00')]),
            suchOrdner('Kaputt', [], [], sperrt: true),
        ]));

        expect($client->searchAll(Criteria::fromArray(['text' => 'x']))[3])->toBe(['Kaputt']);
    });

    it('nennt nichts, wenn alles durchsucht ist', function () {
        $client = suchKlient(suchPostfach([suchOrdner('INBOX')]));

        expect($client->searchAll(Criteria::fromArray(['text' => 'x']))[3])->toBe([]);
    });
});

describe('Suche (JMAP)', function () {
    it('sucht in einem Ordner mit inMailbox plus den Angaben', function () {
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/query' => [
                ['Email/query', ['ids' => ['m1'], 'total' => 3], 'q0'],
                ['Email/get', ['list' => [['id' => 'm1', 'subject' => 'Angebot', 'attachments' => []]]], 'g0'],
            ],
        ], $protokoll);

        [$zeilen, $gesamt] = $klient->batch(fn ($p) => $p->search('Inbox', Criteria::fromArray(['text' => 'Angebot'])));

        $filter = collect($protokoll)->last()['payload']['methodCalls'][0][1]['filter'];

        expect($filter)->toBe(['text' => 'Angebot', 'inMailbox' => 'a'])
            ->and($gesamt)->toBe(3)
            ->and($zeilen[0]['subject'])->toBe('Angebot');
    });

    it('sucht ueber alle Ordner in EINEM Aufruf — per inMailboxOtherThan', function () {
        // IMAP muss Ordner fuer Ordner laufen, JMAP nennt die Ausnahmen.
        $klient = jmapKlient([
            'Mailbox/get' => [jmapOrdner()],
            'Email/query' => [
                ['Email/query', ['ids' => ['m1'], 'total' => 1], 'q0'],
                ['Email/get', ['list' => [[
                    'id' => 'm1', 'subject' => 'Treffer', 'attachments' => [], 'mailboxIds' => ['j' => true],
                ]]], 'g0'],
            ],
        ], $protokoll);

        [$zeilen, $gesamt, $durchsucht] = $klient->batch(
            fn ($p) => $p->searchAll(Criteria::fromArray(['text' => 'Treffer']))
        );

        $aufrufe = collect($protokoll)->last()['payload']['methodCalls'];
        $filter = $aufrufe[0][1]['filter'];

        expect($aufrufe)->toHaveCount(2)
            ->and($filter['text'])->toBe('Treffer')
            // b = Deleted Items (role trash) ist der einzige ausgeschlossene
            // Ordner im Fake.
            ->and($filter['inMailboxOtherThan'])->toBe(['b'])
            ->and($gesamt)->toBe(1)
            ->and($durchsucht)->toBe(4)
            // Der Ordner der Zeile kommt aus mailboxIds, nicht aus der Abfrage.
            ->and($zeilen[0]['folder'])->toBe('Archives/2025');
    });

    it('weist eine leere Suche genauso ab wie IMAP', function () {
        expect(fn () => jmapKlient()->searchAll(Criteria::fromArray([])))
            ->toThrow(InvalidArgumentException::class, 'every message');
    });
});

it('gibt in beiden Transporten dieselben Felder zurueck', function () {
    // Der Vertrag: eine Suchzeile sieht aus wie eine Listenzeile, sonst muesste
    // die Oberfläche wissen, woher sie kommt.
    $imap = suchKlient(suchPostfach([suchOrdner('INBOX', [], [suchNachricht(1, 'A', '2026-09-01T10:00:00+00:00')])]));
    [$imapZeilen] = $imap->search('INBOX', Criteria::fromArray(['text' => 'A']));

    $jmap = jmapKlient([
        'Mailbox/get' => [jmapOrdner()],
        'Email/query' => [
            ['Email/query', ['ids' => ['m1'], 'total' => 1], 'q0'],
            ['Email/get', ['list' => [['id' => 'm1', 'subject' => 'A', 'attachments' => []]]], 'g0'],
        ],
    ]);
    [$jmapZeilen] = $jmap->search('Inbox', Criteria::fromArray(['text' => 'A']));

    // Der lose Formatierer im IMAP-Fake liefert bewusst weniger Felder; was er
    // liefert, muss die JMAP-Seite aber auch haben.
    foreach (array_keys($imapZeilen[0]) as $feld) {
        expect($jmapZeilen[0])->toHaveKey($feld);
    }
});

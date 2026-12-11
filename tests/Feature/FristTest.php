<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Peppermint\Mailbox\Contracts\Mailbox;
use Peppermint\Mailbox\Exceptions\FristAbgelaufen;
use Peppermint\Mailbox\Exceptions\NichtErreichbar;
use Peppermint\Mailbox\Imap\MailboxClient;
use Peppermint\Mailbox\Imap\RetryPolicy;
use Peppermint\Mailbox\Jmap\JmapClient;
use Peppermint\Mailbox\Mailboxes;
use Peppermint\Mailbox\Models\MailAccount;
use Peppermint\Mailbox\Support\Frist;

/**
 * Ein Aufruf am Postfach endet, wenn die Zeit seines Aufrufers um ist (#1732).
 *
 * Der hängende Server unten ist ein echter Prozess an einem echten Port: Das
 * Verhalten, um das es geht, steckt in PHPs Strömen und in der
 * IMAP-Bibliothek. Eine Attrappe hätte den Fehler nicht gezeigt.
 */
function fristKonto(array $werte = []): MailAccount
{
    return MailAccount::fromRemote(array_merge([
        'id' => 1, 'email' => 'post@example.test', 'username' => 'u', 'password' => 'p',
        'imap_host' => '127.0.0.1', 'imap_port' => 1, 'imap_encryption' => 'none',
        'auth_type' => 'password', 'oauth_access_token' => null, 'oauth_token_expires_at' => null,
    ], $werte));
}

/**
 * Ein IMAP-Server, der Anmeldungen annimmt und danach nicht mehr antwortet.
 *
 * @param  string  $beiListe  was er auf LIST noch schickt, bevor er hängt
 * @return array{0: resource, 1: int} Prozess und Port
 */
function haengenderServer(string $beiListe = ''): array
{
    $code = <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo parse_url('tcp://'.stream_socket_get_name($s, false), PHP_URL_PORT), "\n";
        $c = stream_socket_accept($s, 30);
        fwrite($c, "* OK ready\r\n");
        while (($z = fgets($c)) !== false) {
            if (preg_match('/\{(\d+)\}\s*$/', $z)) { fwrite($c, "+ ok\r\n"); continue; }
            if (! preg_match('/^(TAG\d+) (\w+)/', $z, $t)) {
                if (isset($login)) { fwrite($c, "$login OK\r\n"); unset($login); }
                continue;
            }
            if ($t[2] === 'LIST') { fwrite($c, base64_decode($argv[1] ?? '')); sleep(30); exit; }
            fwrite($c, "$t[1] OK\r\n");
        }
        PHP;

    // LOGIN kommt mit synchronisierenden Literalen: Die letzte Zeile trägt
    // keine Marke, die Antwort braucht aber die des Befehls.
    $code = str_replace(
        "if (preg_match('/\\{(\\d+)\\}\\s*\$/', \$z)) {",
        "if (preg_match('/\\{(\\d+)\\}\\s*\$/', \$z)) { if (preg_match('/^(TAG\\d+) /', \$z, \$m)) { \$login = \$m[1]; }",
        $code,
    );

    $prozess = proc_open([PHP_BINARY, '-r', $code, '--', base64_encode($beiListe)], [1 => ['pipe', 'w']], $rohre);

    return [$prozess, (int) fgets($rohre[1])];
}

function dauer(callable $arbeit): float
{
    $beginn = microtime(true);
    $arbeit();

    return microtime(true) - $beginn;
}

describe('die Frist selbst', function () {
    it('zaehlt herunter, kennt ihre Reserve und laeuft ab', function () {
        $jetzt = 100.0;
        $frist = Frist::sekunden(40, reserve: 10, uhr: function () use (&$jetzt) {
            return $jetzt;
        });

        expect($frist->rest())->toBe(40.0)->and($frist->nurNochReserve())->toBeFalse();

        $jetzt = 131.0;
        expect($frist->rest())->toBe(9.0)
            ->and($frist->nurNochReserve())->toBeTrue()
            ->and($frist->abgelaufen())->toBeFalse();

        $jetzt = 150.0;
        expect($frist->rest())->toBe(0.0)
            ->and(fn () => $frist->pruefen())->toThrow(FristAbgelaufen::class, '40 Sekunden');
    });

    it('gilt als nicht erreichbar, aber nicht als wiederholbar', function () {
        // Wiederholbar waere sie nach dem Wortlaut jederzeit geworden, sobald
        // jemand „timeout" in den Satz schreibt. Der Typ entscheidet.
        expect(NichtErreichbar::trifftZu(new FristAbgelaufen('timeout')))->toBeTrue()
            ->and((new RetryPolicy)->isRetryable(new FristAbgelaufen('timeout')))->toBeFalse();
    });
});

describe('ein haengender IMAP-Server', function () {
    it('haelt den Aufruf nicht laenger fest als die Frist', function () {
        [$prozess, $port] = haengenderServer();

        try {
            $client = new MailboxClient(fristKonto(['imap_port' => $port]), frist: Frist::sekunden(1.5));
            $gefangen = null;

            $dauer = dauer(function () use ($client, &$gefangen) {
                try {
                    $client->folders();
                } catch (Throwable $fehler) {
                    $gefangen = $fehler;
                }
            });
        } finally {
            proc_terminate($prozess, 9);
        }

        expect($gefangen)->toBeInstanceOf(FristAbgelaufen::class)
            // Untergrenze: Sonst waere ein sofortiger Verbindungsfehler gruen.
            ->and($dauer)->toBeGreaterThan(1.0)->toBeLessThan(4.0);
    });

    it('auch mitten in einem angekuendigten Block nicht', function () {
        [$prozess, $port] = haengenderServer("* LIST () \"/\" {500}\r\nabc");

        try {
            $client = new MailboxClient(fristKonto(['imap_port' => $port]), frist: Frist::sekunden(1.5));
            $gefangen = null;

            $dauer = dauer(function () use ($client, &$gefangen) {
                try {
                    $client->folders();
                } catch (Throwable $fehler) {
                    $gefangen = $fehler;
                }
            });
        } finally {
            proc_terminate($prozess, 9);
        }

        expect($gefangen)->toBeInstanceOf(FristAbgelaufen::class)
            ->and($dauer)->toBeGreaterThan(1.0)->toBeLessThan(4.0);
    });
});

describe('die Wiederholungen', function () {
    it('warten nicht ueber das Ende der Frist hinaus', function () {
        $gewartet = [];
        $versuche = 0;
        $politik = new RetryPolicy(
            sleeper: function (float $s) use (&$gewartet) {
                $gewartet[] = $s;
            },
            jitter: fn () => 0.0,
        );

        // 5 s Frist: Die erste Pause (2 s) passt, die zweite (4 s) passt der
        // stehenden Uhr nach auch noch, die dritte (8 s) nicht mehr.
        $arbeit = function () use (&$versuche) {
            $versuche++;
            throw new RuntimeException('Connection reset by peer');
        };

        expect(fn () => $politik->run($arbeit, frist: Frist::sekunden(5, uhr: fn () => 0.0)))
            ->toThrow(RuntimeException::class, 'reset');

        expect($gewartet)->toBe([2.0, 4.0])->and($versuche)->toBe(3);
    });

    it('meldet keinen Versuch an, der nicht mehr stattfindet', function () {
        $gemeldet = 0;

        try {
            (new RetryPolicy)->run(
                fn () => throw new RuntimeException('Connection reset by peer'),
                function () use (&$gemeldet) {
                    $gemeldet++;
                },
                Frist::sekunden(1, uhr: fn () => 0.0),
            );
        } catch (RuntimeException) {
        }

        expect($gemeldet)->toBe(0);
    });
});

describe('JMAP', function () {
    it('gibt der Anfrage nur, was von der Frist uebrig ist', function () {
        $grenze = null;
        Http::fake(function ($anfrage, array $optionen) use (&$grenze) {
            $grenze = $optionen['timeout'];

            return Http::response('kaputt', 500);
        });

        $client = new JmapClient(fristKonto(['protocol' => 'jmap']), frist: Frist::sekunden(7, uhr: fn () => 0.0));

        expect(fn () => $client->folders())->toThrow(RuntimeException::class, 'HTTP 500')
            ->and($grenze)->toBe(7);
    });

    it('fragt nach dem Ende gar nicht erst', function () {
        $gefragt = 0;
        $client = new JmapClient(
            fristKonto(['protocol' => 'jmap']),
            sender: function () use (&$gefragt) {
                $gefragt++;

                return [];
            },
            frist: Frist::sekunden(0),
        );

        expect(fn () => $client->folders())->toThrow(FristAbgelaufen::class)->and($gefragt)->toBe(0);
    });

    it('nennt den Abbruch beim Namen, wenn die Frist ihn ausgeloest hat', function () {
        $jetzt = 0.0;
        $client = new JmapClient(
            fristKonto(['protocol' => 'jmap']),
            sender: function () use (&$jetzt) {
                $jetzt = 8.0;
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
            frist: Frist::sekunden(7, uhr: function () use (&$jetzt) {
                return $jetzt;
            }),
        );

        expect(fn () => $client->folders())->toThrow(FristAbgelaufen::class);
    });
});

it('kommt ueber Mailboxes::for bei beiden Transporten und bei der Attrappe an', function () {
    $frist = Frist::sekunden(0);

    expect(fn () => Mailboxes::for(fristKonto(), frist: $frist)->folders())->toThrow(FristAbgelaufen::class)
        ->and(fn () => Mailboxes::for(fristKonto(['protocol' => 'jmap']), frist: $frist)->folders())
        ->toThrow(FristAbgelaufen::class);

    $gesehen = null;
    Mailboxes::fake(function ($konto, $f) use (&$gesehen) {
        $gesehen = $f;

        return Mockery::mock(Mailbox::class);
    });

    try {
        Mailboxes::for(fristKonto(), frist: $frist);
    } finally {
        Mailboxes::fake(null);
    }

    expect($gesehen)->toBe($frist);
});

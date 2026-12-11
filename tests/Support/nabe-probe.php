<?php

/*
 * Laeuft in einem EIGENEN Prozess (siehe KeinProduktUeberDieNabeTest).
 *
 * Die Bruecke ist in dieser Suite nicht installiert, und Attrappen unter ihren
 * echten Klassennamen gaelten fuer jeden Test danach — der Dienstanbieter fragt
 * `class_exists()`. Ein eigener Prozess haelt sie fern.
 */

namespace Peppermint\AiBrainBridge\Verbund {
    class Bruecke
    {
        public static function eingerichtet(): bool
        {
            return true;
        }
    }

    class Huelle
    {
        public static function schaelen(array $antwort, string $feld): array
        {
            return $antwort;
        }

        public static function zeilen(array $huelle, string $feld): array
        {
            return $huelle[$feld] ?? [];
        }

        public static function woerter(array $huelle, string $feld): array
        {
            return $huelle[$feld] ?? [];
        }
    }
}

namespace Peppermint\AiBrainBridge\Facades {
    class AiBrain
    {
        public static array $aufrufe = [];

        public static function call(string $werkzeug, array $argumente = []): array
        {
            self::$aufrufe[] = $werkzeug;

            return isset($argumente['input'])
                ? ['ok' => true, 'message' => 'Getan.']
                : ['tools' => [['key' => 'zustaendig', 'label' => 'Zuständig']], 'failed' => []];
        }

        public static function __callStatic(string $name, array $argumente): never
        {
            throw new \LogicException("Produkt-Abfrage ueber die Nabe: {$name}()");
        }
    }
}

namespace {
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    use Peppermint\AiBrainBridge\Facades\AiBrain;
    use Peppermint\Mailbox\Werkzeuge\BridgeWerkzeugquelle;
    use Peppermint\Mailbox\Werkzeuge\Vorgang;

    $quelle = new BridgeWerkzeugquelle;
    $vorgang = new Vorgang(postfach: 'info@beispiel.test', kette: 'k1', nachricht: '<1@beispiel.test>', betreff: 'Test');
    $fehler = function (callable $aufruf): string {
        try {
            $aufruf();

            return 'kein Fehler';
        } catch (Throwable $e) {
            return $e::class.': '.$e->getMessage();
        }
    };

    $bericht = [
        'anbieter' => array_column($quelle->anbieter(), 'slug'),
        'holen' => $quelle->holen('ai-brain', $vorgang, 'ich@beispiel.test'),
        'ausloesen' => $quelle->ausloesen('ai-brain', 'zustaendig', $vorgang, [], 'ich@beispiel.test'),
        'auswaehlen' => $quelle->auswaehlen('ai-brain', 'zustaendig', 'person', 'b', $vorgang, 'ich@beispiel.test'),
        'aufrufe' => AiBrain::$aufrufe,
        'fremd' => [
            $fehler(fn () => $quelle->holen('peppermint-crm', $vorgang, 'ich@beispiel.test')),
            $fehler(fn () => $quelle->ausloesen('peppermint-crm', 'x', $vorgang, [], 'ich@beispiel.test')),
            $fehler(fn () => $quelle->auswaehlen('peppermint-crm', 'x', 'f', 'b', $vorgang, 'ich@beispiel.test')),
        ],
    ];

    echo json_encode($bericht, JSON_THROW_ON_ERROR);
}

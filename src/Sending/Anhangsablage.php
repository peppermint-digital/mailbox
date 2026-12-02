<?php

namespace Peppermint\Mailbox\Sending;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Peppermint\Mailbox\Exceptions\AnhangNichtVerfuegbar;
use Peppermint\Mailbox\Http\NimmtAnhaengeAn;
use Peppermint\Mailbox\Mcp\HandelndePerson;

/**
 * Dateien, die ein Agent fuer eine Mail hochgeladen hat — fuer kurze Zeit
 * (02.12.2026, Auftrag „mail-anhang").
 *
 * ## Warum es das gibt
 *
 * Ein MCP-Werkzeug laeuft nicht dort, wo die Datei liegt. Die Bytes als Base64
 * in den Aufruf zu schreiben hiesse, das Modell schreibt jedes Byte als Text
 * ab: ein 200-KB-PDF sind rund 270.000 Zeichen Ausgabe. Stattdessen holt sich
 * der Agent einen signierten Link ({@see uploadLink()}), laedt die Datei mit
 * `curl` hoch und nennt danach nur noch die Kennung.
 *
 * ## Nur auf der Platte, ohne Tabelle
 *
 * Eine Datei und eine `meta.json` daneben, je Kennung ein Ordner. Eine
 * Tabelle haette vier Produkten eine Migration abverlangt fuer etwas, das
 * nach 24 Stunden wieder weg ist.
 *
 * ## Eine Kennung gilt nur fuer die Person, die hochgeladen hat
 *
 * Wer eine fremde Kennung kennt — aus einem Protokoll, aus einer
 * Nachbarsitzung —, bekommt dieselbe Antwort wie fuer eine unbekannte. Die
 * Person ist die ADRESSE, klein geschrieben: Dieselbe Person hat in jedem
 * System eine andere Nummer (siehe {@see HandelndePerson}).
 */
class Anhangsablage
{
    private const KENNUNG = '/^[A-Za-z0-9]{40}$/';

    public function __construct(private readonly ?Filesystem $platte = null) {}

    /**
     * Einen signierten Link zum Hochladen — gebunden an die Person.
     *
     * Die Route gehoert dem Produkt (wie alle Routen dieses Pakets); ihr
     * Controller benutzt {@see NimmtAnhaengeAn}.
     *
     * @return array{upload_url: string, gueltig_bis: string}
     */
    public function uploadLink(string $person, string $route): array
    {
        $bis = Carbon::now()->addMinutes(max(1, (int) config('mailbox.anhaenge.link_minuten', 15)));

        return [
            'upload_url' => URL::temporarySignedRoute($route, $bis, ['person' => $this->person($person)]),
            'gueltig_bis' => $bis->toIso8601String(),
        ];
    }

    /**
     * Eine Datei ablegen.
     *
     * @return array{anhang_id: string, dateiname: string, mime: string, groesse: int, sha256: string, gueltig_bis: string}
     *
     * @throws AnhangNichtVerfuegbar wenn die Datei leer oder zu gross ist
     */
    public function ablegen(string $person, string $inhalt, string $dateiname, ?string $mime = null): array
    {
        $this->aufraeumen();

        $groesse = strlen($inhalt);

        if ($groesse === 0) {
            throw new AnhangNichtVerfuegbar('Die Datei ist leer — abgelegt wurde nichts.');
        }

        $grenze = $this->grenzeDatei();

        if ($groesse > $grenze) {
            throw new AnhangNichtVerfuegbar(sprintf(
                'Die Datei ist %s groß, erlaubt sind %s je Datei.',
                $this->lesbar($groesse),
                $this->lesbar($grenze),
            ));
        }

        $kennung = Str::random(40);
        $bis = Carbon::now()->addHours(max(1, (int) config('mailbox.anhaenge.aufbewahrung_stunden', 24)));
        $name = $this->sichererName($dateiname);
        $meta = [
            'person' => $this->person($person),
            'dateiname' => $name,
            'mime' => $mime !== null && $mime !== '' ? $mime : 'application/octet-stream',
            'groesse' => $groesse,
            'sha256' => hash('sha256', $inhalt),
            'gueltig_bis' => $bis->toIso8601String(),
        ];

        $this->platte()->put($this->ordner($kennung).'/datei', $inhalt);
        $this->platte()->put($this->ordner($kennung).'/meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return ['anhang_id' => $kennung] + array_diff_key($meta, ['person' => true]);
    }

    /**
     * Die Anhaenge zu diesen Kennungen, in der Form von
     * {@see Outgoing::$rawAttachments} — oder eine Absage.
     *
     * Alles oder nichts: Eine Mail, der einer von drei Anhaengen fehlt, geht
     * nicht hinaus. Lieber nicht gesendet als ohne die Rechnung.
     *
     * @param  list<string>  $kennungen
     * @return list<array{contents: string, filename: string, mime: string, sha256: string}>
     *
     * @throws AnhangNichtVerfuegbar
     */
    public function holen(string $person, array $kennungen): array
    {
        $person = $this->person($person);
        $dateien = [];
        $summe = 0;

        foreach (array_values(array_unique($kennungen)) as $kennung) {
            $kennung = trim((string) $kennung);
            $meta = $this->meta($kennung);

            if ($meta === null || ! hash_equals((string) ($meta['person'] ?? ''), $person)) {
                throw new AnhangNichtVerfuegbar(
                    "Den Anhang „{$kennung}“ gibt es nicht, oder er ist abgelaufen. "
                    .'Bitte die Datei neu hochladen (mail-attachment-upload-tool).'
                );
            }

            $inhalt = (string) $this->platte()->get($this->ordner($kennung).'/datei');
            $summe += strlen($inhalt);

            $dateien[] = [
                'contents' => $inhalt,
                'filename' => (string) $meta['dateiname'],
                'mime' => (string) $meta['mime'],
                'sha256' => (string) $meta['sha256'],
            ];
        }

        $this->pruefeSumme($summe);

        return $dateien;
    }

    /**
     * Die Gesamtgroesse einer Mail pruefen — auch fuer Anhaenge, die nicht
     * aus der Ablage kommen (Base64 im Aufruf, Anhaenge eines Entwurfs).
     *
     * @throws AnhangNichtVerfuegbar
     */
    public function pruefeSumme(int $bytes): void
    {
        $grenze = max(1, (int) config('mailbox.anhaenge.max_gesamt_kb', 25600)) * 1024;

        if ($bytes > $grenze) {
            throw new AnhangNichtVerfuegbar(sprintf(
                'Die Anhänge sind zusammen %s groß, eine Mail darf höchstens %s tragen.',
                $this->lesbar($bytes),
                $this->lesbar($grenze),
            ));
        }
    }

    public function grenzeDatei(): int
    {
        return max(1, (int) config('mailbox.anhaenge.max_datei_kb', 20480)) * 1024;
    }

    /**
     * Abgelaufene Ablagen entfernen. Gibt die Zahl der entfernten zurueck.
     *
     * Laeuft bei jedem Ablegen mit; dazu gibt es den Befehl
     * `mailbox:anhaenge-aufraeumen` fuer den Planer.
     */
    public function aufraeumen(): int
    {
        $entfernt = 0;
        $jetzt = Carbon::now();

        foreach ($this->platte()->directories($this->wurzel()) as $ordner) {
            $roh = $this->platte()->get($ordner.'/meta.json');
            $meta = is_string($roh) ? json_decode($roh, true) : null;
            $bis = is_array($meta) ? ($meta['gueltig_bis'] ?? null) : null;

            // Ohne lesbare Frist ist der Ordner ein Rest — weg damit.
            if (! is_string($bis) || Carbon::parse($bis)->lessThanOrEqualTo($jetzt)) {
                $this->platte()->deleteDirectory($ordner);
                $entfernt++;
            }
        }

        return $entfernt;
    }

    /** @return array<string, mixed>|null */
    private function meta(string $kennung): ?array
    {
        // Die Kennung wird Teil eines Pfads. Nur das Muster, das wir selbst
        // vergeben, kommt bis zur Platte.
        if (preg_match(self::KENNUNG, $kennung) !== 1) {
            return null;
        }

        $roh = $this->platte()->get($this->ordner($kennung).'/meta.json');
        $meta = is_string($roh) ? json_decode($roh, true) : null;

        if (! is_array($meta) || ! isset($meta['gueltig_bis'])) {
            return null;
        }

        if (Carbon::parse((string) $meta['gueltig_bis'])->lessThanOrEqualTo(Carbon::now())) {
            return null;
        }

        return $meta;
    }

    private function platte(): Filesystem
    {
        return $this->platte ?? Storage::disk((string) config('mailbox.anhaenge.disk', 'local'));
    }

    private function wurzel(): string
    {
        return trim((string) config('mailbox.anhaenge.verzeichnis', 'mailbox-anhaenge'), '/');
    }

    private function ordner(string $kennung): string
    {
        return $this->wurzel().'/'.$kennung;
    }

    private function person(string $person): string
    {
        return mb_strtolower(trim($person));
    }

    /**
     * Nur der Name, ohne Pfad und ohne Steuerzeichen. Er landet im
     * `Content-Disposition` der Mail.
     */
    private function sichererName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name));

        return $name === '' || $name === '.' || $name === '..' ? 'anhang' : mb_substr($name, 0, 200);
    }

    private function lesbar(int $bytes): string
    {
        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1, ',', '.').' MB'
            : number_format($bytes / 1024, 0, ',', '.').' KB';
    }
}

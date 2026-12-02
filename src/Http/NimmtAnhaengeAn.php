<?php

namespace Peppermint\Mailbox\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Peppermint\Mailbox\Exceptions\AnhangNichtVerfuegbar;
use Peppermint\Mailbox\Sending\Anhangsablage;

/**
 * Der Endpunkt hinter dem Upload-Link der {@see Anhangsablage}.
 *
 * Das Produkt legt eine Route an (POST, ohne Sitzung, ohne CSRF — der Aufrufer
 * ist `curl`), gibt ihr einen Namen und ruft hier {@see anhangAnnehmen()} auf.
 *
 * ## Die Signatur wird HIER geprueft
 *
 * Nicht nur ueber die `signed`-Middleware des Produkts: Vergisst ein Produkt
 * sie, waere die Route ein offener Briefkasten mit frei waehlbarer Person.
 * Zweimal pruefen kostet nichts; einmal vergessen kostet, dass jeder unter
 * jedem Namen ablegen kann.
 */
trait NimmtAnhaengeAn
{
    public function anhangAnnehmen(Request $request): JsonResponse
    {
        if (! $request->hasValidSignature()) {
            return response()->json([
                'success' => false,
                'message' => 'Der Link ist ungültig oder abgelaufen. Bitte einen neuen holen (mail-attachment-upload-tool).',
            ], 403);
        }

        $person = trim((string) $request->query('person', ''));
        $datei = $request->file('datei');

        if ($person === '' || $datei === null || ! $datei->isValid()) {
            return response()->json([
                'success' => false,
                'message' => 'Erwartet wird genau eine Datei im Feld „datei“, z. B. curl -F datei=@rechnung.pdf "<link>".',
            ], 422);
        }

        $ablage = app(Anhangsablage::class);

        try {
            $abgelegt = $ablage->ablegen(
                $person,
                (string) file_get_contents($datei->getRealPath()),
                (string) ($request->input('dateiname') ?: $datei->getClientOriginalName()),
                $datei->getMimeType(),
            );
        } catch (AnhangNichtVerfuegbar $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true] + $abgelegt);
    }
}

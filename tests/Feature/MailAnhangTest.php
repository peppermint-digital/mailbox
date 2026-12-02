<?php

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Peppermint\Mailbox\Contracts\Mailbox;
use Peppermint\Mailbox\Exceptions\AnhangNichtVerfuegbar;
use Peppermint\Mailbox\Exceptions\EntwurfsAnhaengeNichtLesbar;
use Peppermint\Mailbox\Exceptions\VersandGescheitert;
use Peppermint\Mailbox\Http\NimmtAnhaengeAn;
use Peppermint\Mailbox\Mailboxes;
use Peppermint\Mailbox\Models\MailAccount;
use Peppermint\Mailbox\Sending\Anhangsablage;
use Peppermint\Mailbox\Sending\Entwurfsversand;
use Peppermint\Mailbox\Sending\Mailer;
use Peppermint\Mailbox\Sending\Outgoing;
use Peppermint\Mailbox\Sending\RecordingTransport;
use Peppermint\Mailbox\Sending\Versand;
use Peppermint\Mailbox\Sending\Versandschutz;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Mail mit Anhang fuer Agenten (02.12.2026, Auftrag „mail-anhang").
 *
 * Drei Zusagen, und je eine Mutationsprobe dahinter:
 *  - Der Schutz laesst nur durch, was VOLLSTAENDIG intern ist — auch Blindkopie.
 *  - Eine hochgeladene Datei gibt es nur fuer die Person, die sie hochlud.
 *  - Der Versand ohne HTTP haelt die Reihenfolge: gescheitert heisst nichts
 *    verschickt, alles danach ist kein Fehlschlag.
 *
 * Dateieigene Helfernamen (Praefix `anh`), weil Pest alle Testdateien in
 * denselben Prozess laedt.
 */
function anhKonto(): MailAccount
{
    return MailAccount::fromRemote([
        'id' => 7,
        'email' => 'agent@peppermint-digital.de',
        'label' => 'Agent',
        'auth_type' => 'password',
        'username' => 'agent',
        'password' => 'geheim',
        'smtp_host' => 'smtp.example.test',
        'smtp_port' => 587,
    ]);
}

function anhSchutz(): Versandschutz
{
    return new Versandschutz(['peppermint-digital.de', 'Peppermintgroup.DE', 'crewtex.de']);
}

afterEach(function () {
    Mailer::fake(null);
    Mailboxes::fake(null);
    Carbon::setTestNow();
});

// --- Versandschutz ----------------------------------------------------------

it('laesst eine rein interne Mail ohne Rueckfrage durch', function () {
    expect(anhSchutz()->darfOhneRueckfrage(
        [['email' => 'department@peppermint-digital.de']],
        [['email' => 'Tolksdorf@PeppermintGroup.de']],
        ['info@crewtex.de'],
    ))->toBeTrue();
});

it('haelt eine Mail an, sobald EIN Empfaenger fremd ist — auch in der Blindkopie', function () {
    $schutz = anhSchutz();

    expect($schutz->darfOhneRueckfrage([['email' => 'department@peppermint-digital.de']], [], [['email' => 'kunde@example.com']]))->toBeFalse()
        ->and($schutz->fremde([['email' => 'department@peppermint-digital.de']], [['email' => 'kunde@example.com']], []))
        ->toBe(['kunde@example.com']);
});

it('zaehlt Subdomains, Anhaengsel und Unlesbares als fremd', function (string $adresse) {
    expect(anhSchutz()->darfOhneRueckfrage([$adresse]))->toBeFalse();
})->with([
    'Subdomain' => 'x@mail.peppermint-digital.de',
    'Endung angehaengt' => 'x@peppermint-digital.de.example.com',
    'Vorne angehaengt' => 'x@evilpeppermint-digital.de',
    'zwei @' => 'a@b@peppermint-digital.de',
    'ohne lokalen Teil' => '@peppermint-digital.de',
    'leer' => '',
]);

it('erlaubt ohne Empfaenger nichts und ohne Domainliste nichts', function () {
    expect(anhSchutz()->darfOhneRueckfrage([], [], []))->toBeFalse()
        ->and((new Versandschutz([]))->darfOhneRueckfrage(['a@peppermint-digital.de']))->toBeFalse();
});

it('liest die eigenen Domains aus der Konfiguration', function () {
    config()->set('mailbox.versand.eigene_domains', ['peppermint-digital.de']);

    expect((new Versandschutz)->darfOhneRueckfrage(['a@peppermint-digital.de']))->toBeTrue()
        ->and((new Versandschutz)->darfOhneRueckfrage(['a@crewtex.de']))->toBeFalse();
});

// --- Anhangsablage ----------------------------------------------------------

it('legt eine Datei ab und gibt sie derselben Person zurueck — byte-gleich', function () {
    Storage::fake('local');
    $ablage = new Anhangsablage;
    $inhalt = "%PDF-1.4\n".random_bytes(2000);

    $abgelegt = $ablage->ablegen('Henneberg@Peppermint-Digital.de', $inhalt, '../../etc/DEMO-2026-12-001.pdf', 'application/pdf');

    expect($abgelegt['anhang_id'])->toMatch('/^[A-Za-z0-9]{40}$/')
        ->and($abgelegt['dateiname'])->toBe('DEMO-2026-12-001.pdf')
        ->and($abgelegt['groesse'])->toBe(strlen($inhalt))
        ->and($abgelegt)->not->toHaveKey('person');

    $geholt = $ablage->holen('henneberg@peppermint-digital.de', [$abgelegt['anhang_id']]);

    expect($geholt)->toHaveCount(1)
        ->and($geholt[0]['contents'])->toBe($inhalt)
        ->and($geholt[0]['mime'])->toBe('application/pdf')
        ->and($geholt[0]['sha256'])->toBe(hash('sha256', $inhalt));
});

it('gibt einer anderen Person dieselbe Absage wie fuer eine unbekannte Kennung', function () {
    Storage::fake('local');
    $ablage = new Anhangsablage;
    $id = $ablage->ablegen('a@peppermint-digital.de', 'inhalt', 'x.pdf')['anhang_id'];

    expect(fn () => $ablage->holen('b@peppermint-digital.de', [$id]))
        ->toThrow(AnhangNichtVerfuegbar::class, 'gibt es nicht');
});

it('vergisst eine Datei nach Ablauf und raeumt sie weg', function () {
    Storage::fake('local');
    $ablage = new Anhangsablage;
    $id = $ablage->ablegen('a@peppermint-digital.de', 'inhalt', 'x.pdf')['anhang_id'];

    Carbon::setTestNow(Carbon::now()->addHours(25));

    expect(fn () => $ablage->holen('a@peppermint-digital.de', [$id]))->toThrow(AnhangNichtVerfuegbar::class)
        ->and($ablage->aufraeumen())->toBe(1)
        ->and(Storage::disk('local')->directories('mailbox-anhaenge'))->toBe([]);
});

it('laesst keine Kennung bis zur Platte, die nicht von uns stammt', function () {
    Storage::fake('local');

    expect(fn () => (new Anhangsablage)->holen('a@peppermint-digital.de', ['../../.env']))
        ->toThrow(AnhangNichtVerfuegbar::class);
});

it('weist leere und zu grosse Dateien ab, und zu viel in einer Mail', function () {
    Storage::fake('local');
    config()->set('mailbox.anhaenge.max_datei_kb', 1);
    config()->set('mailbox.anhaenge.max_gesamt_kb', 1);
    $ablage = new Anhangsablage;

    expect(fn () => $ablage->ablegen('a@x.de', '', 'leer.pdf'))->toThrow(AnhangNichtVerfuegbar::class, 'leer')
        ->and(fn () => $ablage->ablegen('a@x.de', str_repeat('x', 1025), 'gross.pdf'))->toThrow(AnhangNichtVerfuegbar::class, 'je Datei');

    $a = $ablage->ablegen('a@x.de', str_repeat('x', 600), 'a.pdf')['anhang_id'];
    $b = $ablage->ablegen('a@x.de', str_repeat('y', 600), 'b.pdf')['anhang_id'];

    expect(fn () => $ablage->holen('a@x.de', [$a, $b]))->toThrow(AnhangNichtVerfuegbar::class, 'zusammen');
});

// --- Upload-Endpunkt --------------------------------------------------------

class AnhangEndpunktFuerTest
{
    use NimmtAnhaengeAn;
}

function anhUploadAnfrage(string $url, ?UploadedFile $datei): Request
{
    $anfrage = Request::create($url, 'POST', [], [], $datei ? ['datei' => $datei] : []);

    return $anfrage;
}

it('nimmt eine Datei ueber den signierten Link an — fuer die Person aus dem Link', function () {
    Storage::fake('local');
    Route::post('/mail-anhang', fn () => null)->name('test.mail-anhang');
    $ablage = new Anhangsablage;
    app()->instance(Anhangsablage::class, $ablage);

    $link = $ablage->uploadLink('Agent@Peppermint-Digital.de', 'test.mail-anhang')['upload_url'];
    $datei = UploadedFile::fake()->createWithContent('beleg.pdf', '%PDF-1.4 demo');

    $antwort = (new AnhangEndpunktFuerTest)->anhangAnnehmen(anhUploadAnfrage($link, $datei));
    $daten = $antwort->getData(true);

    expect($antwort->getStatusCode())->toBe(200)
        ->and($daten['dateiname'])->toBe('beleg.pdf')
        ->and($ablage->holen('agent@peppermint-digital.de', [$daten['anhang_id']])[0]['contents'])->toBe('%PDF-1.4 demo');
});

it('weist einen Link mit veraenderter Person ab und legt nichts ab', function () {
    Storage::fake('local');
    Route::post('/mail-anhang', fn () => null)->name('test.mail-anhang');
    $link = (new Anhangsablage)->uploadLink('agent@peppermint-digital.de', 'test.mail-anhang')['upload_url'];
    $gefaelscht = str_replace('agent%40', 'chef%40', $link);

    $antwort = (new AnhangEndpunktFuerTest)->anhangAnnehmen(
        anhUploadAnfrage($gefaelscht, UploadedFile::fake()->createWithContent('x.pdf', 'x')),
    );

    expect($gefaelscht)->not->toBe($link)
        ->and($antwort->getStatusCode())->toBe(403)
        ->and(Storage::disk('local')->directories('mailbox-anhaenge'))->toBe([]);
});

it('weist einen abgelaufenen Link ab', function () {
    Storage::fake('local');
    Route::post('/mail-anhang', fn () => null)->name('test.mail-anhang');
    $link = (new Anhangsablage)->uploadLink('agent@peppermint-digital.de', 'test.mail-anhang')['upload_url'];

    Carbon::setTestNow(Carbon::now()->addMinutes(16));

    $antwort = (new AnhangEndpunktFuerTest)->anhangAnnehmen(
        anhUploadAnfrage($link, UploadedFile::fake()->createWithContent('x.pdf', 'x')),
    );

    expect($antwort->getStatusCode())->toBe(403);
});

// --- Versand ohne HTTP ------------------------------------------------------

it('verschickt mit Anhang und legt keine Kopie an, wenn der Anbieter es selbst tut', function () {
    $postausgang = new RecordingTransport;
    Mailer::fake(fn () => $postausgang);

    $gesendet = (new Versand)->senden(anhKonto(), new Outgoing(
        subject: 'DEMO',
        html: '<p>x</p>',
        to: [['email' => 'department@peppermint-digital.de']],
        rawAttachments: [['contents' => '%PDF demo', 'filename' => 'DEMO.pdf', 'mime' => 'application/pdf']],
    ), anbieterLegtKopieAb: true);

    $mime = $postausgang->letzteNachricht();

    expect($postausgang->anzahl())->toBe(1)
        ->and($gesendet->kopieInGesendet)->toBeNull()
        ->and($gesendet->messageId)->toBe((string) $mime->getHeaders()->get('Message-ID')?->getBodyAsString())
        ->and($mime->getAttachments())->toHaveCount(1)
        ->and($mime->getAttachments()[0]->getBody())->toBe('%PDF demo');
});

it('wirft VersandGescheitert, wenn der Transport scheitert — und meldet nichts als gesendet', function () {
    Mailer::fake(fn () => new class implements TransportInterface
    {
        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            throw new RuntimeException('550 abgelehnt');
        }

        public function __toString(): string
        {
            return 'kaputt://';
        }
    });

    expect(fn () => (new Versand)->senden(anhKonto(), new Outgoing(
        subject: 'x', html: 'x', to: [['email' => 'a@peppermint-digital.de']],
    ), true))->toThrow(VersandGescheitert::class, '550 abgelehnt');
});

// --- Entwurfsversand --------------------------------------------------------

it('macht aus einem Entwurf die Nachricht — mit Anhaengen, Blindkopie und Bezug', function () {
    Mailboxes::fake(function () {
        $attrappe = Mockery::mock(Mailbox::class);
        $attrappe->shouldReceive('message')->with('Drafts', 41)->andReturn([
            'subject' => 'DEMO-2026-12-001',
            'to' => [['email' => 'department@peppermint-digital.de', 'name' => '']],
            'cc' => [],
            'bcc' => [['email' => 'archiv@peppermint-digital.de', 'name' => '']],
            'body_html' => '<p>Anbei</p>',
            'body_text' => 'Anbei',
            'in_reply_to' => 'a@x',
            'references' => '<a@x>',
            'attachments' => [['filename' => 'DEMO.pdf', 'size' => 9]],
        ]);
        $attrappe->shouldReceive('attachments')->with('Drafts', 41)->andReturn([
            ['filename' => 'DEMO.pdf', 'mime_type' => 'application/pdf', 'contents' => '%PDF demo'],
        ]);

        return $attrappe;
    });

    $geladen = (new Entwurfsversand)->laden(anhKonto(), 'Drafts', 41);
    $n = $geladen['nachricht'];

    expect($n->subject)->toBe('DEMO-2026-12-001')
        ->and($n->bcc)->toBe([['email' => 'archiv@peppermint-digital.de', 'name' => '']])
        ->and($n->rawAttachments[0]['contents'])->toBe('%PDF demo')
        ->and($n->headers)->toBe(['In-Reply-To' => '<a@x>', 'References' => '<a@x>']);
});

it('gibt null fuer einen verschwundenen Entwurf und bricht ab, wenn seine Anhaenge nicht lesbar sind', function () {
    Mailboxes::fake(function () {
        $attrappe = Mockery::mock(Mailbox::class);
        $attrappe->shouldReceive('message')->with('Drafts', 1)->andReturn(null);
        $attrappe->shouldReceive('message')->with('Drafts', 2)->andReturn(['subject' => 'x', 'to' => []]);
        $attrappe->shouldReceive('attachments')->with('Drafts', 2)->andThrow(new RuntimeException('IMAP weg'));

        return $attrappe;
    });

    expect((new Entwurfsversand)->laden(anhKonto(), 'Drafts', 1))->toBeNull()
        ->and(fn () => (new Entwurfsversand)->laden(anhKonto(), 'Drafts', 2))->toThrow(EntwurfsAnhaengeNichtLesbar::class);
});

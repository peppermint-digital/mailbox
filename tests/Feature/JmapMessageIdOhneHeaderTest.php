<?php

use Peppermint\Mailbox\Jmap\JmapClient;
use Peppermint\Mailbox\Models\MailAccount;
use Peppermint\Mailbox\Search\Criteria;

/**
 * Suche nach einer Message-ID, wenn der Server `header` nicht auswertet (Bug #1651).
 *
 * Gemessen am 01.12.2026 an mail.peppermint-digital.com (Stalwart):
 * `header: ['Message-ID', …]` gab in jeder Schreibweise 0 Treffer, auch
 * `header: ['Subject', …]` — `subject: …` fand dieselbe Mail. Der Sender hier
 * antwortet genau so: Ein Filter mit `header` ist immer leer.
 *
 * Der Ordner haelt 260 Mails, die gesuchte ist die 255. — sie liegt also auf
 * der ZWEITEN Seite. Eine Loesung, die nur die erste Seite ansieht, faellt hier.
 */
/** Sitzung und Ordner wie in JmapClientTest — eigene Namen, Pest-Hilfen sind global. */
function stalwartSitzung(): array
{
    return [
        'username' => 'info@example.test',
        'apiUrl' => 'https://mail.example.test/jmap/',
        'downloadUrl' => 'https://mail.example.test/jmap/download/{accountId}/{blobId}/{name}?accept={type}',
        'uploadUrl' => 'https://mail.example.test/jmap/upload/{accountId}/',
        'primaryAccounts' => ['urn:ietf:params:jmap:mail' => 'c'],
        'accounts' => ['c' => ['name' => 'info@example.test']],
    ];
}

function stalwartOrdner(): array
{
    return ['Mailbox/get', ['list' => [
        ['id' => 'a', 'name' => 'Inbox', 'parentId' => null, 'role' => 'inbox'],
    ]], 'f0'];
}

function stalwartOhneHeader(?array &$protokoll = null, int $anzahl = 260, string $gesucht = 'ziel@kunde.test', int $an = 255): JmapClient
{
    $protokoll = [];

    $konto = MailAccount::fromRemote([
        'id' => 7, 'email' => 'info@example.test', 'username' => null, 'password' => 'geheim',
        'protocol' => 'jmap', 'imap_host' => 'mail.example.test', 'auth_type' => 'password',
        'oauth_access_token' => null, 'oauth_token_expires_at' => null,
    ]);

    $alle = [];
    for ($i = 1; $i <= $anzahl; $i++) {
        $alle[] = ['id' => 'm'.$i, 'messageId' => [$i === $an ? $gesucht : "mail{$i}@kunde.test"]];
    }

    $sender = function (string $method, string $url, array $payload) use (&$protokoll, $alle): array {
        if ($method === 'GET') {
            return stalwartSitzung();
        }

        $protokoll[] = $payload['methodCalls'];
        [$name, $argumente] = $payload['methodCalls'][0];

        if ($name === 'Mailbox/get') {
            return ['methodResponses' => [stalwartOrdner()]];
        }

        if ($name === 'Email/query') {
            if (isset($argumente['filter']['header'])) {
                return ['methodResponses' => [
                    ['Email/query', ['ids' => [], 'total' => 0], 'q0'],
                    ['Email/get', ['list' => []], 'g0'],
                ]];
            }

            $seite = array_slice($alle, $argumente['position'] ?? 0, $argumente['limit']);

            return ['methodResponses' => [
                ['Email/query', ['ids' => array_column($seite, 'id')], 'q0'],
                ['Email/get', ['list' => $seite], 'g0'],
            ]];
        }

        // Email/get mit festen Kennungen: die Zeilen fuer die Antwort.
        return ['methodResponses' => [['Email/get', ['list' => array_map(fn (string $id): array => [
            'id' => $id, 'subject' => 'Treffer '.$id, 'messageId' => ['ziel@kunde.test'], 'attachments' => [],
        ], $argumente['ids'])], 'g1']]];
    };

    return new JmapClient(account: $konto, sender: $sender);
}

it('findet die Mail ueber die Message-ID, obwohl header leer bleibt', function () {
    [$zeilen, $gesamt] = stalwartOhneHeader($protokoll)
        ->search('INBOX', Criteria::fromArray(['message_id' => '<ziel@kunde.test>']), 5);

    expect($gesamt)->toBe(1)
        ->and($zeilen)->toHaveCount(1)
        ->and($zeilen[0]['uid'])->toBe('m255');
});

it('laedt beim Abgehen je Mail nur Kennung und Message-ID', function () {
    stalwartOhneHeader($protokoll)->search('INBOX', Criteria::fromArray(['message_id' => 'ziel@kunde.test']), 5);

    $abgang = array_values(array_filter(
        $protokoll,
        fn (array $aufrufe): bool => $aufrufe[0][0] === 'Email/query' && ! isset($aufrufe[0][1]['filter']['header']),
    ));

    expect($abgang)->toHaveCount(2)
        ->and($abgang[0][1][1]['properties'])->toBe(['id', 'messageId'])
        ->and($abgang[1][0][1]['position'])->toBe(250);
});

it('meldet nichts, wenn die Message-ID nur aehnlich ist', function () {
    [$zeilen, $gesamt] = stalwartOhneHeader($protokoll, gesucht: 'ZIEL@kunde.test')
        ->search('INBOX', Criteria::fromArray(['message_id' => 'ziel@kunde.test']), 5);

    expect($zeilen)->toBe([])->and($gesamt)->toBe(0);
});

it('hoert nach dem Deckel auf, statt ein ganzes Postfach abzugehen', function () {
    stalwartOhneHeader($protokoll, anzahl: 5000, an: 4500)
        ->search('INBOX', Criteria::fromArray(['message_id' => 'ziel@kunde.test']), 5);

    $abgang = array_filter(
        $protokoll,
        fn (array $aufrufe): bool => $aufrufe[0][0] === 'Email/query' && ! isset($aufrufe[0][1]['filter']['header']),
    );

    expect($abgang)->toHaveCount(8);
});

it('geht nicht ab, wenn header schon getroffen hat', function () {
    $protokoll = [];
    $konto = MailAccount::fromRemote([
        'id' => 7, 'email' => 'info@example.test', 'username' => null, 'password' => 'geheim',
        'protocol' => 'jmap', 'imap_host' => 'mail.example.test', 'auth_type' => 'password',
        'oauth_access_token' => null, 'oauth_token_expires_at' => null,
    ]);
    $klient = new JmapClient(account: $konto, sender: function (string $method, string $url, array $payload) use (&$protokoll): array {
        if ($method === 'GET') {
            return stalwartSitzung();
        }
        $protokoll[] = $payload['methodCalls'];

        return ['methodResponses' => $payload['methodCalls'][0][0] === 'Mailbox/get'
            ? [stalwartOrdner()]
            : [
                ['Email/query', ['ids' => ['m1'], 'total' => 1], 'q0'],
                ['Email/get', ['list' => [['id' => 'm1', 'messageId' => ['ziel@kunde.test'], 'attachments' => []]]], 'g0'],
            ]];
    });

    [$zeilen] = $klient->search('INBOX', Criteria::fromArray(['message_id' => 'ziel@kunde.test']), 5);

    $abfragen = array_filter($protokoll, fn (array $a): bool => $a[0][0] === 'Email/query');

    expect($zeilen)->toHaveCount(1)->and($abfragen)->toHaveCount(1);
});

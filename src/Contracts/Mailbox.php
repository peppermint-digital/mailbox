<?php

namespace Peppermint\Mailbox\Contracts;

use Peppermint\Mailbox\Folders\FolderNames;
use Peppermint\Mailbox\Search\Criteria;

/**
 * A mailbox, as a product uses one — independent of how it is reached.
 *
 * Everything above this interface already worked on plain rows: threading,
 * inline images, search merging, folder names, paging, the React views. Only
 * one class knew what IMAP is. Naming that seam makes a second way of reaching
 * a mailbox possible without touching anything above it.
 *
 * The second way is JMAP (RFC 8620/8621), which our own Stalwart speaks. It is
 * an addition, not a replacement: Office 365 and Google do not offer JMAP, so
 * IMAP stays the way most accounts are read.
 *
 * ## What every implementation owes the caller
 *
 * - **Folders are addressed by string.** Path or display name; the
 *   implementation resolves it. JMAP folders have ids — a product never sees
 *   them, or the product would have to know which transport it is talking to.
 * - **Rows come out in the shape the MessageFormatter produces.** That shape is
 *   the contract, not a byproduct of IMAP. Named here in prose on purpose: the
 *   contract must not import from the transport it describes.
 * - **A message that is gone is answered with `false` or `null`, not an
 *   exception.** A shared mailbox changes while someone is looking at it, and
 *   a colleague filing a mail must not turn into an error about a uid.
 *
 * ## Why the message handle is int|string
 *
 * IMAP identifies a message by a numeric uid, JMAP by an opaque string id
 * ("cqiaaaauc"). Forcing one into the other would mean inventing a mapping,
 * and an invented mapping is a thing that silently points at the wrong mail
 * after a rebuild. The handle travels: it comes out of a row and goes back in
 * unchanged. Products that route it through a URL must accept both.
 */
interface Mailbox
{
    /**
     * Runs several operations over one connection.
     *
     * Every single call connects and disconnects on its own — correct for a
     * web request, expensive for ten calls in a row. Work passed here shares
     * one connection; the callback is handed this same mailbox, never the
     * underlying driver object. Handing out the driver would tie the caller to
     * the transport, which is the thing this interface exists to prevent.
     *
     * Nesting is allowed and does not open a second connection.
     *
     * @template T
     *
     * @param  callable(self): T  $work
     * @return T
     */
    public function batch(callable $work): mixed;

    /**
     * The folders of this mailbox, as plain rows.
     *
     * @return list<array{name: string, path: string, flags: list<string>}>
     */
    public function folders(): array;

    /**
     * Creates the standard folders this mailbox is missing.
     *
     * Best effort: a server that refuses one is not a reason to skip the rest.
     *
     * @return list<string> the paths actually created
     */
    public function ensureStandardFolders(): array;

    public function createFolder(string $path): void;

    /**
     * Renames a folder, keeping it where it is.
     *
     * @return string the new path
     *
     * @throws \RuntimeException when the folder is gone or is a system folder
     */
    public function renameFolder(string $path, string $newName): string;

    /** @throws \RuntimeException when the folder is gone or is a system folder */
    public function deleteFolder(string $path): void;

    /**
     * One page of a folder's message list — sorted, deduplicated, formatted.
     *
     * This is the verb a mail browser needs, and it exists because all three
     * products were assembling it by hand out of four package calls: fetch,
     * sort, dedupe in the sent folder, slice. Four chances to differ, and they
     * did.
     *
     * The order is the point. A hundred rows are fetched WITHOUT bodies so the
     * sort has something to sort; only the rows that end up visible are
     * formatted. Formatting touches the body, and over IMAP a body that was
     * not loaded is fetched on the spot — formatting all hundred to show
     * twenty-five is seventy-five round trips nobody asked for.
     *
     * The total is the smaller of what the server reports and what was
     * fetched: reporting the server's count offers pages that come back empty,
     * reporting the fetched count alone hides that there is more.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function page(string $folder, int $page = 1, int $perPage = 25): array;

    /**
     * Header rows of a folder, plus how many there are in total.
     *
     * The low-level verb: everything the folder holds in one go, formatted.
     * For a list view take {@see page()} instead — over IMAP this one formats
     * every row it fetched, and formatting is what touches the body.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function headerRows(string $folder, int $limit = 100): array;

    /**
     * The newest header rows of a folder — without bodies, without formatting.
     *
     * The third of the trio with {@see newerThan()} and {@see olderThan()},
     * and the one for a first run: nothing is known yet, so there is no
     * message to count from.
     *
     * Not {@see page()}: that one formats, and formatting touches the body. An
     * index that walks seventy folders at two hundred rows each would pay that
     * fourteen thousand times for text it throws away.
     *
     * @return list<array<string, mixed>>
     */
    public function newest(string $folder, int $limit = 200): array;

    /**
     * Just the handles of everything in a folder — no headers, no bodies.
     *
     * The cheapest question a mailbox can answer, and the one an index needs
     * to find its own dead entries: everything it has stored for this folder
     * that is no longer there. One command, no content.
     *
     * An empty answer means an empty folder. It does NOT mean "delete
     * everything you know" — that distinction belongs to the caller, because
     * only the caller knows what it would be throwing away.
     *
     * @return list<int|string>
     */
    public function handles(string $folder): array;

    /**
     * The state of a folder — what an archive needs to prove it missed nothing.
     *
     * ## `uidvalidity` is the one that matters
     *
     * A UID is unique only WITHIN a folder AND only as long as the server says
     * so. When `uidvalidity` changes — after a migration, a restore, sometimes
     * for no visible reason — every UID of that folder becomes meaningless at
     * once. Not one reference, all of them.
     *
     * Whoever keeps UIDs and does not keep this number alongside will one day
     * read the wrong messages and never find out. The failure is silent by
     * construction: the UIDs still resolve, they just point somewhere else.
     *
     * ## `uidnext` answers „did I miss anything"
     *
     * It is the UID the next arriving message will get. An archive that stored
     * `uidnext` at the end of its last run knows exactly which range it has to
     * look at this time — and can state afterwards that nothing in between was
     * skipped. Without it, „complete" is a feeling.
     *
     * JMAP has neither; it tracks change with its own state strings. There the
     * values are null, and that is an answer, not a gap.
     *
     * @return array{uidvalidity: int|null, uidnext: int|null, messages: int|null}|null
     *                                                                                  null when the folder is gone
     */
    public function folderState(string $folder): ?array;

    /**
     * Header rows of messages that arrived AFTER this one.
     *
     * For anything that keeps its own copy and wants only the growth since
     * last time — an index, a poller. Fetching the newest hundred and
     * discarding the known ones works too, and wastes the mailbox\'s time
     * every single run.
     *
     * The handle is a message handle like any other, not a number: IMAP can
     * answer this from its uid ordering, JMAP from the arrival time of that
     * message. What both promise is the same sentence — what came after this.
     *
     * @return list<array<string, mixed>>
     */
    public function newerThan(string $folder, int|string $handle, int $limit = 200): array;

    /**
     * Header rows of messages that arrived BEFORE this one, newest first.
     *
     * The other direction, and the reason it exists: an index that starts in
     * the middle of a full mailbox has to work backwards as well, or the old
     * mail stays invisible forever.
     *
     * @return list<array<string, mixed>>
     */
    public function olderThan(string $folder, int|string $handle, int $limit = 200): array;

    /**
     * Search one folder.
     *
     * Rows in the same shape as {@see headerRows()}, newest first. The total
     * is what was found, not what the mailbox holds.
     *
     * An empty search is refused rather than answered: it would match every
     * message, and over IMAP that means dragging a whole folder across for a
     * search box someone tabbed through.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     *
     * @throws \InvalidArgumentException when the criteria are empty
     */
    public function search(string $folder, Criteria $criteria, int $limit = 50): array;

    /**
     * Search every folder worth searching.
     *
     * Trash, junk and drafts stay out — that is where things go that were
     * thrown away or never sent. Each row carries the `folder` it was found
     * in, because a hit without its folder cannot be opened.
     *
     * The third value is how many folders were actually searched. It is not
     * decoration: the mail browser shows it, and without it a search that
     * silently skipped half the mailbox looks like a complete one.
     *
     * The fourth value names the folders that were NOT searched — because they
     * refused, or because the caller's deadline ran out. Empty means the
     * search was complete.
     *
     * @return array{0: list<array<string, mixed>>, 1: int, 2: int, 3?: list<string>}
     *
     * @throws \InvalidArgumentException when the criteria are empty
     */
    public function searchAll(Criteria $criteria, int $limit = 50, int $perFolder = 10): array;

    /**
     * One page of conversations from a folder.
     *
     * Chains, not messages: paging over conversations is what a mail browser
     * shows, and paging over messages would tear a conversation across two
     * pages.
     *
     * `$ownReplies` is called once, with the thread keys of the rows that were
     * fetched, and answers with the product's own stored replies. A sent reply
     * lives in the product's database, not necessarily in the folder being
     * listed — and the package must not know that table. One query, not one
     * per chain.
     *
     * Put-aside chains are removed BEFORE paging, or the count says one thing
     * and the list shows another.
     *
     * @param  null|callable(list<string>): list<array<string, mixed>>  $ownReplies
     * @param  list<string>  $excludeThreadIds
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function threads(
        string $folder,
        int $page = 1,
        int $perPage = 25,
        ?callable $ownReplies = null,
        array $excludeThreadIds = [],
    ): array;

    /**
     * The path of a standard folder, or null when this mailbox has none.
     *
     * `$kind` is one of the keys of {@see FolderNames::STANDARD}
     * — `Sent`, `Drafts`, `Trash`, `Archive`. The name is not the answer, only
     * the last resort: a server that marks its folders says which is which, in
     * every language and every encoding.
     */
    public function specialFolder(string $kind): ?string;

    /**
     * How many messages in this folder are newer than a point in time.
     *
     * `$scan` caps how far back to look and is not a detail: over IMAP this
     * walks the newest messages, and without a cap a quiet folder with fifty
     * thousand mails would be walked in full to answer "anything new?".
     * A count that stops at the cap is the honest answer to a cheap question.
     */
    public function countNewSince(string $folder, \DateTimeInterface $since, int $scan = 50): int;

    /**
     * Moves several messages into the archive folder.
     *
     * Counted, not reported one by one: the caller asked about a selection,
     * not about each mail. A message already in the archive counts as
     * archived — it is where it should be, and calling that a failure would
     * make a second click look broken.
     *
     * @param  list<int|string>  $uids
     * @return array{archived: int, failed: int}
     */
    public function archive(string $folder, array $uids): array;

    /**
     * Finds messages whose Message-ID carries this token.
     *
     * For probes: a product that files a copy of its own and wants to find it
     * again puts a unique token in the Message-ID. Over IMAP the search runs
     * on the Message-ID header (a full-text search missed older mail on
     * Office 365); over JMAP it is a full-text one. Either way the server may
     * match more than asked — a header search matches substrings, a text
     * search matches a mail that merely quotes the token — so every hit is
     * checked against the Message-ID afterwards.
     *
     * @return list<int|string>
     */
    public function findByToken(string $folder, string $token, int $limit = 20): array;

    /**
     * Can this mailbox be reached with these settings?
     *
     * Deliberately not a boolean: "no" without a reason sends a person to the
     * wrong field. The message is what the server said, not an interpretation
     * of it.
     *
     * @return array{ok: bool, message: string}
     */
    public function probe(): array;

    /**
     * One message, in full. Null when it is not there any more.
     *
     * @return array<string, mixed>|null
     */
    public function message(string $folder, int|string $uid): ?array;

    /**
     * One attachment, with its bytes. Identified by position, not by name.
     *
     * The position counts EVERY part the message has, embedded images
     * included — the same arithmetic {@see message()} hands out, so that
     * attachment number two on screen is attachment number two here.
     *
     * Null for a part that belongs in the body: who asks for an attachment
     * does not mean the signature logo. What belongs in the body is decided
     * in one place, `MessageFormatter::isEmbeddedImage()`, and `null` here
     * MUST mean the row was not offered on screen either.
     *
     * @return array{filename: string, mime_type: string, contents: string}|null
     */
    public function attachment(string $folder, int|string $uid, int $index): ?array;

    /**
     * One message as it was sent — for keeping, not for showing.
     *
     * The difference to {@see message()} is the body. That one prepares a
     * message for a SCREEN: inline images are resolved into `body_html` as
     * data: URIs, so a view needs nothing else. Anything that STORES a message
     * needs the opposite — the body untouched with its `cid:` references
     * intact, and the images as separate bytes it can put somewhere and point
     * at. Handed the display form, an archive writes every signature logo into
     * its database once per mail.
     *
     * `files` carries every part that is a file, inline ones INCLUDED, each
     * with its content id and whether it was inline. Neither {@see attachment()}
     * (which answers the view's numbering) nor {@see attachments()} (which
     * collects what a forward needs) does that.
     *
     * @return array<string, mixed>|null null when the message is gone
     */
    public function verbatim(string $folder, int|string $uid): ?array;

    /**
     * The message exactly as it arrived — the bytes, not a reading of them.
     *
     * ## Why this is not `verbatim()`
     *
     * That one hands out the message taken APART: subject decoded, addresses
     * parsed, attachments as separate strings. Everything a product needs to
     * file a mail somewhere — and worthless as evidence.
     *
     * Nearly every business mail carries a DKIM signature. It proves
     * cryptographically that exactly these bytes left the sender's domain, and
     * it survives no transformation: no re-encoding, no reassembling, no
     * pretty-printing of a header. A mail put back together from parsed parts
     * looks identical to a human and fails verification.
     *
     * So whatever keeps mail for later — an archive, a legal hold — takes this
     * and not the other one.
     *
     * ## `complete` is not decoration
     *
     * IMAP hands the source out in two pieces (headers, body) and states the
     * size separately. Putting the pieces back together is almost always
     * exact — almost. `complete` says whether the bytes match the size the
     * server reported.
     *
     * Storing a copy as verbatim when it might not be is worse than storing
     * none: nobody checks a claim that was never doubted, and it fails at the
     * one moment it mattered.
     *
     * @return array{raw: string, size: int|null, complete: bool}|null
     *                                                                 null when the message is gone
     */
    public function raw(string $folder, int|string $uid): ?array;

    /**
     * Every attachment of a message, with its bytes.
     *
     * For forwarding: the original files have to be re-attached to the
     * outgoing mail, and asking for them one index at a time would fetch the
     * message once per file.
     *
     * Inline IMAGES stay out — they are part of the body and already embedded
     * in `body_html`. An inline PDF does not: it is a file someone attached,
     * whatever the disposition says, and a forward without it is incomplete.
     *
     * The SAME rule as {@see attachment()} and {@see message()}, down to the
     * one method that spells it: `MessageFormatter::isEmbeddedImage()`. This
     * place used to claim the rules were allowed to differ here, because one
     * is counting and the other collecting. They are not: a part the screen
     * listed but no download would hand out, or the other way round, is a
     * file someone can see and not take — or take and not see. Bug #1023.
     *
     * @return list<array{filename: string, mime_type: string|null, contents: string}>
     */
    public function attachments(string $folder, int|string $uid): array;

    /**
     * Puts a message into a folder, without sending it.
     *
     * The sent copy and the saved draft both need this: the mail exists as
     * text and has to end up in the mailbox, not on its way somewhere.
     *
     * Flags travel in IMAP spelling (`\Seen`, `\Draft`) because that is what
     * every caller already writes; a JMAP transport translates them into its
     * own keywords. Handing the caller two vocabularies for one thing would
     * put the transport back into the product.
     *
     * ## `$receivedAt` exists because of migrations
     *
     * Everything that files a mail it just produced — a sent copy, a saved
     * draft — wants the arrival time to be now, and that is the default.
     *
     * Everything that MOVES mail that already exists wants the opposite. A
     * mailbox copied from another server with 70.000 messages all stamped
     * "today" is not a migrated mailbox: sorting by date, "what came in this
     * week", every thread order — all of it is gone, while the bytes are
     * intact. The loss is invisible until someone looks for an old mail.
     *
     * JMAP names the field (`receivedAt`, RFC 8621 §4.8). IMAP's APPEND has
     * an optional date-time too (RFC 3501), but the library underneath this
     * transport does not expose it — neither `MessageQuery::append()` nor
     * `ImapConnection::append()` takes one.
     *
     * So an IMAP transport THROWS when a date is passed, rather than filing
     * the message with the wrong one. Dropping it quietly is the worse of the
     * two: a migration would report success and hand back a mailbox whose
     * dates are all the migration day, and nobody would re-check a claim that
     * was never doubted.
     *
     * @param  string  $raw  the complete message, headers and body
     * @param  list<string>  $flags
     * @param  \DateTimeInterface|null  $receivedAt  when the message arrived
     *                                               originally; null means now
     * @return int|string|null the new message's handle, when the server says
     *                         one — appending is worth doing even when it
     *                         does not
     *
     * @throws \RuntimeException when a date is given and this transport cannot
     *                           preserve it
     */
    public function append(string $folder, string $raw, array $flags = [], ?\DateTimeInterface $receivedAt = null): int|string|null;

    /** False when the message is gone. */
    public function setSeen(string $folder, int|string $uid, bool $seen): bool;

    /** False when the message is gone. */
    public function setFlagged(string $folder, int|string $uid, bool $flagged): bool;

    /** Moving into the folder it already sits in is answered with true. */
    public function move(string $from, int|string $uid, string $to): bool;

    /**
     * Deletes a message for good — no trash, no second chance.
     *
     * The narrow case, and it has to be asked for by name: a draft that was
     * just replaced, a probe that did its job. {@see delete()} puts things
     * where someone can get them back, which is what "delete" means in a mail
     * client — but a trash folder slowly filling with every intermediate
     * version of a draft is not what anyone asked for either.
     *
     * False when the message is not there any more.
     */
    public function purge(string $folder, int|string $uid): bool;

    /**
     * Deletes a message — into the trash where there is one.
     *
     * The aliases are how IMAP finds the trash, where nothing but the name
     * says which folder it is. A transport that knows the folder's role uses
     * that and keeps the aliases as a fallback.
     *
     * @param  list<string>  $trashNames  lowercase aliases of the trash folder
     */
    public function delete(string $folder, int|string $uid, array $trashNames = FolderNames::TRASH_ALIASES): bool;
}

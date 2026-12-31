<?php declare(strict_types=1);

use DG\Imap\Mailbox;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


test('parses mailbox specification', function () {
	$mailbox = new Mailbox('{imap.gmail.com:993/imap/ssl}', 'user', 'password');
	Assert::with($mailbox, function () {
		Assert::same('imap.gmail.com', $this->host);
		Assert::same(993, $this->port);
		Assert::true($this->ssl);
		Assert::same('INBOX', $this->folder);
	});

	$mailbox = new Mailbox('{example.com}Sent', 'user', 'password');
	Assert::with($mailbox, function () {
		Assert::same('example.com', $this->host);
		Assert::same(143, $this->port);
		Assert::false($this->ssl);
		Assert::same('Sent', $this->folder);
	});

	$mailbox = new Mailbox('{example.com/ssl}', 'user', 'password');
	Assert::with($mailbox, function () {
		Assert::same(993, $this->port);
		Assert::true($this->ssl);
	});

	$mailbox = new Mailbox('{example.com:0}', 'user', 'password');
	Assert::with($mailbox, function () {
		Assert::same(0, $this->port); // a given port is kept even when it is falsy
	});
});


test('rejects invalid mailbox specification', function () {
	Assert::exception(
		fn() => new Mailbox('imap.gmail.com', 'user', 'password'),
		DG\Imap\Exception::class,
		"Invalid mailbox specification 'imap.gmail.com'",
	);
});


test('getFolders decodes UTF-7 names and handles a name sent as a literal', function () {
	[$connection] = scriptedConnection(implode('', [
		"* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n",
		"* LIST (\\HasNoChildren \\Trash) \"/\" \"Ko&AWE-\"\r\n",
		"* LIST (\\Noselect) \"/\" {15}\r\nFolder \"quoted\"\r\n",
		"T1 OK done\r\n",
	]));
	$mailbox = new Mailbox('{example.com}', 'user', 'password');
	Assert::with($mailbox, function () use ($connection) {
		$this->connection = $connection;
	});

	$folders = $mailbox->getFolders();
	Assert::same(['\HasNoChildren'], $folders['INBOX']);
	Assert::same(['\HasNoChildren', '\Trash'], $folders['Koš']);
	Assert::same(['\Noselect'], $folders['Folder "quoted"']);
	Assert::same('Koš', $mailbox->getSpecialFolder('\Trash'));
});


test('a failed connect() leaves the previous session alone', function () {
	[$connection] = scriptedConnection("T1 OK NOOP completed\r\n");
	$mailbox = new Mailbox('{127.0.0.1:0}', 'user', 'password'); // port 0 fails without a network round trip
	Assert::with($mailbox, function () use ($connection) {
		$this->connection = $connection;
	});

	Assert::exception(
		fn() => $mailbox->connect(),
		DG\Imap\Exception::class,
		'Cannot connect to 127.0.0.1:0%a%',
	);
	Assert::same($connection, $mailbox->getConnection()); // the mailbox still holds it
	Assert::same([], $connection->command('NOOP')); // and it was not taken down
});


test('a failed folder listing is not cached as an empty one', function () {
	[$connection] = scriptedConnection(implode('', [
		"T1 NO LIST failed\r\n",
		"* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n",
		"T2 OK done\r\n",
	]));
	$mailbox = new Mailbox('{example.com}', 'user', 'password');
	Assert::with($mailbox, function () use ($connection) {
		$this->connection = $connection;
	});

	Assert::exception(
		fn() => $mailbox->getFolders(),
		DG\Imap\Exception::class,
		'Command failed: NO LIST failed',
	);
	Assert::same(['INBOX' => ['\HasNoChildren']], $mailbox->getFolders()); // retried, not served from a poisoned cache
});


test('getMessages() returns only messages after the given UID', function () {
	$headers = "Subject: Hello\r\n\r\n";
	[$connection, $server] = scriptedConnection(implode('', [
		'* 2 FETCH (UID 7 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {' . strlen($headers) . "}\r\n$headers)\r\n",
		'* 3 FETCH (UID 9 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {' . strlen($headers) . "}\r\n$headers)\r\n",
		"T1 OK done\r\n",
	]));
	$mailbox = new Mailbox('{example.com}', 'user', 'password');
	Assert::with($mailbox, function () use ($connection) {
		$this->connection = $connection;
	});

	$messages = $mailbox->getMessages(afterUid: 6);
	Assert::same([7, 9], array_map(fn($message) => $message->getUid(), $messages));
	Assert::same('Hello', $messages[0]->getSubject());

	stream_set_blocking($server, false);
	Assert::contains('T1 UID FETCH 7:* ', stream_get_contents($server));
});


test('getMessages() ignores the last message that n:* returns when n is above every UID', function () {
	$headers = "Subject: Old\r\n\r\n";
	[$connection] = scriptedConnection(implode('', [
		'* 3 FETCH (UID 9 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {' . strlen($headers) . "}\r\n$headers)\r\n",
		"T1 OK done\r\n",
	]));
	$mailbox = new Mailbox('{example.com}', 'user', 'password');
	Assert::with($mailbox, function () use ($connection) {
		$this->connection = $connection;
	});

	Assert::same([], $mailbox->getMessages(afterUid: 9));
});


test('an empty search needs no FETCH', function () {
	[$mailbox, $server] = scriptedMailbox("* 4 EXISTS\r\n* SEARCH\r\nT1 OK done\r\n");
	Assert::same([], $mailbox->getUnflaggedMessages());
	Assert::same(['T1 UID SEARCH UNFLAGGED'], sentCommands($server));
});


test('missing or malformed search results fail before any FETCH', function () {
	foreach (['* 0 EXISTS', '* SEARCH 1 0', '* SEARCH 01', '* SEARCH 7:*', '* SEARCH 4294967296', "* SEARCH\r\n* SEARCH 7"] as $line) {
		[$mailbox, $server] = scriptedMailbox("$line\r\nT1 OK done\r\n");
		Assert::exception(fn() => $mailbox->getUnflaggedMessages(), DG\Imap\Exception::class);
		Assert::same(['T1 UID SEARCH UNFLAGGED'], sentCommands($server));
	}
});


test('a failed search or later batch never returns partial results', function () {
	[$mailbox, $server] = scriptedMailbox("T1 BAD search failed\r\n");
	Assert::exception(fn() => $mailbox->getUnflaggedMessages(), DG\Imap\Exception::class, 'Command failed: BAD search failed');
	Assert::same(['T1 UID SEARCH UNFLAGGED'], sentCommands($server));

	[$mailbox] = scriptedMailbox(implode("\r\n", [
		'* SEARCH ' . implode(' ', range(1, 101)),
		'T1 OK SEARCH',
		"* 1 FETCH (UID 1 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {2}\r\n\r\n)",
		'T2 OK FETCH',
		'T3 NO fetch failed',
		'',
	]));
	Assert::exception(fn() => $mailbox->getUnflaggedMessages(), DG\Imap\Exception::class, 'Command failed: NO fetch failed');
});


test('unflagged messages include seen and deleted mail, skip vanished UIDs and fetch bodies lazily', function () {
	[$mailbox, $server] = scriptedMailbox(implode("\r\n", [
		'* search 7 11 20',
		'T1 OK SEARCH',
		'* 1 EXPUNGE',
		'* 2 FETCH (UID 8 FLAGS (\Seen))',
		'* 2 FETCH (UID 8 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {18}',
		"Subject: Other\r\n\r\n)",
		'* 1 FETCH (FLAGS (\Seen) BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {18}',
		"Subject: Hello\r\n\r\n UID 7) ",
		'* 3 FETCH (UID 20 FLAGS (\Deleted) BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {16}',
		"Subject: Bye\r\n\r\n)",
		'T2 OK FETCH',
		'* 1 FETCH (UID 7 BODY[] {22}',
		"Subject: Hello\r\n\r\nbody)",
		'T3 OK FETCH',
		'',
	]));

	$messages = $mailbox->getUnflaggedMessages();
	Assert::same([7, 20], array_map(fn($message) => $message->getUid(), $messages));
	Assert::same('Hello', $messages[0]->getSubject());
	Assert::same('Bye', $messages[1]->getSubject());
	Assert::same([
		'T1 UID SEARCH UNFLAGGED',
		'T2 UID FETCH 7,11,20 (UID BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE)])',
	], sentCommands($server));
	Assert::same('body', $messages[0]->getContents());
	Assert::same(['T3 UID FETCH 7 (BODY.PEEK[])'], sentCommands($server));
});


test('long UID lists are split into bounded batches', function () {
	$uids = range(1, 100);
	[$mailbox, $server] = scriptedMailbox(implode("\r\n", [
		'* SEARCH ' . implode(' ', $uids) . ' 4294967295',
		'T1 OK SEARCH',
		'* 1 FETCH (UID 100 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {2}',
		"\r\n)",
		'T2 OK FETCH',
		'* 2 FETCH (UID 4294967295 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {2}',
		"\r\n)",
		'T3 OK FETCH',
		'',
	]));

	$messages = $mailbox->getUnflaggedMessages();
	Assert::same([100, 4_294_967_295], array_map(fn($message) => $message->getUid(), $messages));
	Assert::same([
		'T1 UID SEARCH UNFLAGGED',
		'T2 UID FETCH ' . implode(',', $uids) . ' (UID BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE)])',
		'T3 UID FETCH 4294967295 (UID BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE)])',
	], sentCommands($server));
});


test('a later success does not hide an older message whose deletion flag was not confirmed', function () {
	$older = "* 1 FETCH (UID 7 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {2}\r\n\r\n)";
	[$mailbox, $server] = scriptedMailbox(implode("\r\n", [
		'* SEARCH 7 9',
		'T1 OK SEARCH',
		$older,
		"* 2 FETCH (UID 9 BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {2}\r\n\r\n)",
		'T2 OK FETCH',
		'T3 OK STORE',
		'* 1 FETCH (UID 7 FLAGS (\Seen))',
		'T4 OK FETCH',
		'T5 OK STORE',
		'* 2 FETCH (FLAGS (\deleted) UID 9)',
		'T6 OK FETCH',
		'T7 OK STORE',
		'* SEARCH 7',
		'T8 OK SEARCH',
		$older,
		'T9 OK FETCH',
		'',
	]));

	foreach ($mailbox->getUnflaggedMessages() as $message) {
		$message->addFlag('\Deleted');
		if (in_array('\Deleted', $message->getFlags(), true)) {
			$message->addFlag('\Flagged');
		}
	}

	$pending = $mailbox->getUnflaggedMessages();
	Assert::same([7], array_map(fn($message) => $message->getUid(), $pending));
	Assert::same([
		'T1 UID SEARCH UNFLAGGED',
		'T2 UID FETCH 7,9 (UID BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE)])',
		'T3 UID STORE 7 +FLAGS.SILENT (\Deleted)',
		'T4 UID FETCH 7 (UID FLAGS)',
		'T5 UID STORE 9 +FLAGS.SILENT (\Deleted)',
		'T6 UID FETCH 9 (UID FLAGS)',
		'T7 UID STORE 9 +FLAGS.SILENT (\Flagged)',
		'T8 UID SEARCH UNFLAGGED',
		'T9 UID FETCH 7 (UID BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE)])',
	], sentCommands($server));
});


test('SELECT gives the UIDVALIDITY of the folder', function () {
	[$connection] = scriptedConnection(implode('', [
		"* 3 EXISTS\r\n",
		"* OK [UIDVALIDITY 3857529045] UIDs valid\r\n",
		"* OK [UIDNEXT 10] Predicted next UID\r\n",
		"T1 OK [READ-WRITE] SELECT completed\r\n",
	]));
	$mailbox = new Mailbox('{example.com}', 'user', 'password');
	Assert::with($mailbox, function () use ($connection) {
		$this->connection = $connection;
		$this->uidValidity = $this->select($connection);
	});

	Assert::same(3_857_529_045, $mailbox->getUidValidity());
});


test('a missing UIDVALIDITY fails only when asked for', function () {
	[$connection] = scriptedConnection(implode('', [
		"* 0 EXISTS\r\n",
		"T1 OK [READ-WRITE] SELECT completed\r\n",
		"T2 OK done\r\n",
	]));
	$mailbox = new Mailbox('{example.com}', 'user', 'password');
	Assert::with($mailbox, function () use ($connection) {
		$this->connection = $connection;
		$this->uidValidity = $this->select($connection);
	});

	Assert::same([], $mailbox->getMessages());
	Assert::exception(
		fn() => $mailbox->getUidValidity(),
		DG\Imap\Exception::class,
		'The server did not send UIDVALIDITY',
	);
});


test('rejects STARTTLS instead of silently connecting in plaintext', function () {
	Assert::exception(
		fn() => new Mailbox('{example.com/tls}', 'user', 'password'),
		DG\Imap\Exception::class,
		'STARTTLS is not supported, use implicit TLS via /ssl',
	);
});

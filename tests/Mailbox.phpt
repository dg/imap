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

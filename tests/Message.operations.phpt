<?php declare(strict_types=1);

use DG\Imap\Message;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


// A mailbox with a single message talking to a scripted server. It returns the server end too,
// so the test can read what the client sent and check the exact wording of the commands.
function scriptedMessage(string $capabilities, string $script): array
{
	[$mailbox, $server] = scriptedMailbox("* CAPABILITY IMAP4rev1 $capabilities\r\nT1 OK CAPABILITY\r\n" . $script);

	// asks for the capabilities up front (command T1), so that the order of the following
	// commands does not depend on when the library asks for them
	$mailbox->getConnection()->hasCapability('IMAP4rev1');

	$message = new Message($mailbox, $mailbox->getGeneration(), 42, ['subject' => 'Test']);
	return [$message, $mailbox, $server];
}


test('flag changes are additive or subtractive and every read asks for the exact UID', function () {
	[$message, , $server] = scriptedMessage('UIDPLUS', implode("\r\n", [
		'* 7 FETCH (UID 42 FLAGS ())',
		'T2 OK FETCH',
		'* 7 FETCH (UID 42 FLAGS (\Seen))',
		'T3 OK STORE',
		'* 42 FETCH (UID 420 FLAGS (\Deleted))',
		'* 7 fetch (flags (\SEEN $Label1 \fLaGgEd) uid 42)',
		'* 5 FETCH (FLAGS (UID 42 \Deleted) UID 23)',
		'T4 OK FETCH',
		'T5 OK STORE',
		'T6 OK STORE',
		'* 7 FETCH (UID 42 FLAGS ($Label1 \Seen \Flagged))',
		'* 7 FETCH (UID 42 FLAGS ($Label1 \Seen \DELETED)) ',
		'T7 OK FETCH',
		'T8 OK STORE',
		'',
	]));

	Assert::same([], $message->getFlags());
	$message->addFlag('\FLAGGED');
	Assert::same(['\Seen', '$Label1', '\Flagged'], $message->getFlags());
	$message->removeFlag('\Flagged');
	$message->addFlag('\deleted');
	Assert::same(['$Label1', '\Seen', '\Deleted'], $message->getFlags());
	$message->removeFlag('\Deleted');
	Assert::same([
		'T1 CAPABILITY',
		'T2 UID FETCH 42 (UID FLAGS)',
		'T3 UID STORE 42 +FLAGS.SILENT (\Flagged)',
		'T4 UID FETCH 42 (UID FLAGS)',
		'T5 UID STORE 42 -FLAGS.SILENT (\Flagged)',
		'T6 UID STORE 42 +FLAGS.SILENT (\Deleted)',
		'T7 UID FETCH 42 (UID FLAGS)',
		'T8 UID STORE 42 -FLAGS.SILENT (\Deleted)',
	], sentCommands($server));
});


test('STORE can succeed even when the UID is gone', function () {
	[$message, , $server] = scriptedMessage('', "T2 OK STORE\r\n* 42 FETCH (UID 421 FLAGS (\\Deleted))\r\nT3 OK FETCH\r\n");
	$message->addFlag('\Deleted');
	Assert::exception(fn() => $message->getFlags(), DG\Imap\Exception::class, 'The server did not return UID 42');
	Assert::same(['T1 CAPABILITY', 'T2 UID STORE 42 +FLAGS.SILENT (\Deleted)', 'T3 UID FETCH 42 (UID FLAGS)'], sentCommands($server));
});


test('missing or malformed flags are not an empty flag list', function () {
	foreach (['', ' FLAGS NIL', ' FLAGS (\Seen *)', ' FLAGS (\)', ' FLAGS (\Deleted', ' FLAGS () FLAGS (\Deleted)'] as $attributes) {
		[$message] = scriptedMessage('', "* 1 FETCH (UID 42$attributes)\r\nT2 OK FETCH\r\n");
		Assert::exception(fn() => $message->getFlags(), DG\Imap\Exception::class, 'Invalid FLAGS response for UID 42');
	}
});


test('unsupported flags are rejected before I/O and server failures propagate', function () {
	[$message, , $server] = scriptedMessage('', "T2 NO read-only\r\nT3 BAD invalid\r\nT4 NO denied\r\n");
	foreach (['', '\Seen', 'Flagged', '\Flagged \Deleted', "\\Deleted)\r\nEXPUNGE"] as $flag) {
		Assert::exception(fn() => $message->addFlag($flag), ValueError::class);
		Assert::exception(fn() => $message->removeFlag($flag), ValueError::class);
	}

	Assert::exception(fn() => $message->addFlag('\Deleted'), DG\Imap\Exception::class, 'Command failed: NO read-only');
	Assert::exception(fn() => $message->removeFlag('\Flagged'), DG\Imap\Exception::class, 'Command failed: BAD invalid');
	Assert::exception(fn() => $message->getFlags(), DG\Imap\Exception::class, 'Command failed: NO denied');
	Assert::same([
		'T1 CAPABILITY',
		'T2 UID STORE 42 +FLAGS.SILENT (\Deleted)',
		'T3 UID STORE 42 -FLAGS.SILENT (\Flagged)',
		'T4 UID FETCH 42 (UID FLAGS)',
	], sentCommands($server));
});


test('flag operations require a live message from this session', function () {
	[$closed, $mailbox] = scriptedMessage('', "T2 OK LOGOUT\r\n");
	$mailbox->close();
	[$stale, $mailbox, $server] = scriptedMessage('', '');
	Assert::with($mailbox, function () {
		$this->generation++;
	});
	[$removed] = scriptedMessage('MOVE', "T2 OK MOVE\r\n");
	$removed->moveTo('Other');

	foreach ([
		fn($message) => $message->getFlags(),
		fn($message) => $message->addFlag('\Deleted'),
		fn($message) => $message->removeFlag('\Flagged'),
	] as $operation) {
		Assert::exception(fn() => $operation(Message::fromString('')), LogicException::class);
		Assert::exception(fn() => $operation($removed), LogicException::class);
		Assert::exception(fn() => $operation($closed), DG\Imap\Exception::class, 'The mailbox is closed');
		Assert::exception(fn() => $operation($stale), DG\Imap\Exception::class, 'Message comes from an earlier session%a%');
	}

	Assert::same(['T1 CAPABILITY'], sentCommands($server));
});


test('delete() removes this message alone and immediately when the server supports UIDPLUS', function () {
	[$message, , $server] = scriptedMessage('UIDPLUS', "T2 OK STORE\r\nT3 OK EXPUNGE\r\n");
	$message->delete();

	Assert::same(
		['T2 UID STORE 42 +FLAGS.SILENT (\Deleted)', 'T3 UID EXPUNGE 42'],
		array_slice(sentCommands($server), 1),
	);
});


test('without UIDPLUS only expunging the whole folder is left', function () {
	[$message, , $server] = scriptedMessage('MOVE', "T2 OK STORE\r\nT3 OK EXPUNGE\r\n");
	$message->delete();

	Assert::same(
		['T2 UID STORE 42 +FLAGS.SILENT (\Deleted)', 'T3 EXPUNGE'],
		array_slice(sentCommands($server), 1),
	);
});


test('moveTo() uses MOVE and converts the folder name to modified UTF-7', function () {
	[$message, , $server] = scriptedMessage('MOVE UIDPLUS', "T2 OK MOVE\r\n");
	$message->moveTo('[Gmail]/Koš');

	Assert::same(['T2 UID MOVE 42 "[Gmail]/Ko&AWE-"'], array_slice(sentCommands($server), 1));
});


test('without MOVE support the message travels via COPY and expunge', function () {
	[$message, , $server] = scriptedMessage('UIDPLUS', "T2 OK COPY\r\nT3 OK STORE\r\nT4 OK EXPUNGE\r\n");
	$message->moveTo('Archiv');

	Assert::same(
		['T2 UID COPY 42 "Archiv"', 'T3 UID STORE 42 +FLAGS.SILENT (\Deleted)', 'T4 UID EXPUNGE 42'],
		array_slice(sentCommands($server), 1),
	);
});


test('trash() finds the trash folder by the server attribute', function () {
	[$message, , $server] = scriptedMessage('MOVE UIDPLUS', implode("\r\n", [
		'* LIST (\HasNoChildren) "/" "INBOX"',
		'* LIST (\HasNoChildren \Trash) "/" "[Gmail]/Ko&AWE-"',
		'T2 OK LIST',
		'T3 OK MOVE',
		'',
	]));
	$message->trash();

	Assert::same(
		['T2 LIST "" "*"', 'T3 UID MOVE 42 "[Gmail]/Ko&AWE-"'],
		array_slice(sentCommands($server), 1),
	);
});


test('archive() prefers \Archive and falls back to \All', function () {
	[$message, , $server] = scriptedMessage('MOVE UIDPLUS', implode("\r\n", [
		'* LIST (\All) "/" "[Gmail]/V&AWE-echny zpr&AOE-vy"',
		'T2 OK LIST',
		'T3 OK MOVE',
		'',
	]));
	$message->archive();

	Assert::same('T3 UID MOVE 42 "[Gmail]/V&AWE-echny zpr&AOE-vy"', sentCommands($server)[2]);

	[$message, , $server] = scriptedMessage('MOVE UIDPLUS', implode("\r\n", [
		'* LIST (\Archive) "/" "Archiv&AOE-"',
		'* LIST (\All) "/" "Vsechno"',
		'T2 OK LIST',
		'T3 OK MOVE',
		'',
	]));
	$message->archive();
	Assert::same('T3 UID MOVE 42 "Archiv&AOE-"', sentCommands($server)[2]);
});


test('after the mailbox is closed the message is unusable and nothing reconnects on its own', function () {
	[$message, $mailbox] = scriptedMessage('MOVE UIDPLUS', "T2 OK LOGOUT\r\n");
	$mailbox->close();

	Assert::exception(
		fn() => $message->delete(),
		DG\Imap\Exception::class,
		'The mailbox is closed',
	);
});


test('a message from an earlier session is rejected, its UID may no longer be valid', function () {
	[$message, $mailbox] = scriptedMessage('MOVE UIDPLUS', '');
	Assert::with($mailbox, function () {
		$this->generation++; // as if a new connect() had happened
	});

	Assert::exception(
		fn() => $message->delete(),
		DG\Imap\Exception::class,
		'Message comes from an earlier session%a%',
	);
});


test('closing the mailbox drops the folder cache as well', function () {
	[, $mailbox] = scriptedMessage('MOVE UIDPLUS', implode("\r\n", [
		'* LIST (\HasNoChildren \Trash) "/" "Kos"',
		'T2 OK LIST',
		'T3 OK LOGOUT',
		'',
	]));
	Assert::same('Kos', $mailbox->getSpecialFolder('\Trash'));

	$mailbox->close();
	Assert::with($mailbox, function () {
		Assert::null($this->folders);
	});
});


test('with no folder advertised the operation fails loudly instead of guessing a name', function () {
	[$message] = scriptedMessage('MOVE UIDPLUS', "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\nT2 OK LIST\r\n");
	Assert::exception(
		fn() => $message->trash(),
		DG\Imap\Exception::class,
		'The server advertises no trash folder%a%',
	);

	[$message] = scriptedMessage('MOVE UIDPLUS', "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\nT2 OK LIST\r\n");
	Assert::exception(
		fn() => $message->archive(),
		DG\Imap\Exception::class,
		'The server advertises no archive folder%a%',
	);
});


test('a message that is no longer in the mailbox cannot be worked with', function () {
	[$message] = scriptedMessage('MOVE UIDPLUS', "T2 OK MOVE\r\n");
	$message->moveTo('Jinam');

	foreach ([fn() => $message->delete(), fn() => $message->trash(), fn() => $message->moveTo('X')] as $operation) {
		Assert::exception($operation, LogicException::class, 'Message is no longer in the mailbox');
	}
});


test('getUid() stays readable after the message was removed and the mailbox closed', function () {
	[$message, $mailbox] = scriptedMessage('MOVE UIDPLUS', "T2 OK MOVE\r\nT3 OK LOGOUT\r\n");
	$message->moveTo('Jinam');
	Assert::same(42, $message->getUid());

	$mailbox->close();
	Assert::same(42, $message->getUid());
});


test('a detached .eml message has no UID', function () {
	Assert::exception(
		fn() => Message::fromString("Subject: X\r\n\r\nbody")->getUid(),
		LogicException::class,
		'Message is not bound to a mailbox',
	);
});


test('a detached .eml message allows none of the operations', function () {
	$message = Message::fromString("Subject: X\r\n\r\nbody");
	foreach ([fn() => $message->delete(), fn() => $message->trash(), fn() => $message->archive()] as $operation) {
		Assert::exception($operation, LogicException::class, 'Message is not bound to a mailbox');
	}
});

<?php declare(strict_types=1);

/**
 * Test: DG\Imap\MimeParser and time linear to the length of input, even without JIT.
 * @phpIni pcre.jit=0
 */

use DG\Imap\MimeParser;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


test('run of spaces inside a folded header', function () {
	$spaces = str_repeat(' ', 100_000);
	$start = hrtime(true);
	[$headers] = MimeParser::parse("Subject: a{$spaces}b\r\n c\r\n\r\nbody");
	Assert::true((hrtime(true) - $start) / 1e9 < 2);
	Assert::same("a{$spaces}b c", $headers['subject']);
});


test('run of spaces after a fold longer than the PCRE limits', function () {
	[$headers] = MimeParser::parse("Subject: a\r\n" . str_repeat(' ', 2_000_000) . "b\r\n\r\nbody");
	Assert::same('a b', $headers['subject']);
});


test('boundary longer than the PCRE limits', function () {
	$boundary = str_repeat('x', 100_000);
	$parts = MimeParser::splitMultipart("--$boundary\r\nfirst\r\n--$boundary\r\nsecond\r\n--$boundary--", $boundary);
	Assert::same(['first', 'second'], $parts);
});

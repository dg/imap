<?php declare(strict_types=1);

namespace DG\Imap;

use function strlen;


/**
 * Minimal parser of RFC 5322 messages and MIME multipart bodies.
 * @internal
 */
final class MimeParser
{
	/**
	 * Splits a raw message or message part into unfolded headers and body.
	 * Header names are lowercased; for repeated headers the first occurrence wins.
	 * @return array{array<string, string>, string}
	 */
	public static function parse(string $raw): array
	{
		$split = preg_split('~\r?\n\r?\n~', $raw, 2) ?: [$raw];
		$headers = [];
		foreach (preg_split('~\r?\n(?![ \t])~', $split[0]) ?: [] as $field) {
			if (preg_match('~^([\w-]+):\s*(.*)$~sD', $field, $m)) {
				// (?<!\s) prevents quadratic time on a long run of spaces
				$headers[strtolower($m[1])] ??= trim(preg_replace('~(?<!\s)[^\S\n]*+\n\s*+~', ' ', $m[2]));
			}
		}

		return [$headers, $split[1] ?? ''];
	}


	/**
	 * Parses a structured header value like 'multipart/mixed; boundary="..."' into the lowercased
	 * value itself and its parameters with uppercased names.
	 * @return array{string, array<string, string>}
	 */
	public static function parseHeaderValue(string $header): array
	{
		$value = strtolower(trim(explode(';', $header, 2)[0]));
		$params = [];
		preg_match_all('~;\s*([\w-]+)\s*=\s*(?:"([^"]*)"|([^;\s]+))~', $header, $matches, PREG_SET_ORDER);
		foreach ($matches as $m) {
			$params[strtoupper($m[1])] ??= $m[3] ?? $m[2] ?? '';
		}

		return [$value, $params];
	}


	/**
	 * Splits a multipart body into raw top-level parts, each with its own headers and body.
	 * Nested multipart children are kept unexpanded as a single part.
	 * @return list<string>
	 */
	public static function splitMultipart(string $body, string $boundary): array
	{
		$body = "\n" . $body;
		$delimiter = "\n--" . $boundary; // may be too long for a regular expression
		$chunks = [];
		$start = $offset = 0;
		while (($pos = strpos($body, $delimiter, $offset)) !== false) {
			$offset = $pos + strlen($delimiter);
			if (preg_match('~--|[ \t]*\r?\n|\z~A', $body, offset: $offset)) {
				$chunks[] = preg_replace('~\r\z~', '', substr($body, $start, $pos - $start));
				$start = $offset;
			}
		}

		$chunks[] = substr($body, $start);
		array_shift($chunks); // preamble
		$parts = [];
		foreach ($chunks as $chunk) {
			if (str_starts_with($chunk, '--')) { // closing delimiter
				break;
			}
			$parts[] = preg_replace('~^[ \t]*\r?\n~', '', $chunk);
		}

		return $parts;
	}
}

<?php declare(strict_types=1);

namespace DG\Imap;


/**
 * Represents an IMAP mailbox and provides functionality to interact with it.
 */
final class Mailbox
{
	private const FetchBatchSize = 100;

	private ?Connection $connection = null;
	private readonly string $host;
	private readonly int $port;
	private readonly bool $ssl;
	private readonly string $folder;

	/** @var ?array<string, list<string>>  folder name in UTF-8 => its attributes */
	private ?array $folders = null;

	/** counts sessions, so a message cannot act on a UID from a previous one */
	private int $generation = 0;

	/** UIDVALIDITY of the selected folder in the current session */
	private ?int $uidValidity = null;


	/**
	 * The mailbox specification uses the traditional c-client syntax, e.g. '{imap.gmail.com:993/imap/ssl}'.
	 */
	public function __construct(
		string $mailbox,
		private readonly string $username,
		private readonly string $password,
	) {
		if (!preg_match('~^\{([^:/}]+)(?::(\d+))?((?:/[\w.-]+)*)\}(.*)$~D', $mailbox, $m)) {
			throw new Exception("Invalid mailbox specification '$mailbox'");
		}

		if (str_contains($m[3], '/tls')) {
			throw new Exception('STARTTLS is not supported, use implicit TLS via /ssl');
		}

		$this->host = $m[1];
		$this->ssl = str_contains($m[3], '/ssl');
		$this->port = $m[2] === '' ? ($this->ssl ? 993 : 143) : (int) $m[2]; // a port of 0 is falsy, but given
		$this->folder = $m[4] === '' ? 'INBOX' : $m[4];
	}


	/**
	 * Establishes a connection to the server and selects the folder.
	 * @throws Exception  Connection or authentication failed.
	 */
	public function connect(): void
	{
		$connection = Connection::connect($this->host, $this->port, $this->ssl);
		$connection->command('LOGIN ' . Connection::quote($this->username) . ' ' . Connection::quote($this->password));
		$uidValidity = $this->select($connection);
		$this->close(); // only once the new session stands, so a failure does not cost the old one
		$this->connection = $connection;
		$this->uidValidity = $uidValidity;
		$this->generation++;
	}


	/**
	 * Fetches the messages with a UID greater than $afterUid, all of them by default; bodies are downloaded lazily.
	 * A UID remembered from an earlier session is only usable while getUidValidity() stays the same.
	 * @return list<Message>
	 * @throws Exception
	 */
	public function getMessages(int $afterUid = 0): array
	{
		$this->connectIfNeeded();
		return $this->fetchMessages($afterUid);
	}


	/**
	 * Lists messages without \Flagged, including those already seen or marked for deletion.
	 * @return list<Message>
	 * @throws Exception
	 */
	public function getUnflaggedMessages(): array
	{
		$uids = null;
		foreach ($this->connectIfNeeded()->command('UID SEARCH UNFLAGGED') as $line) {
			if (!preg_match('~^\* SEARCH\b~i', $line)) {
				continue;
			}

			if ($uids !== null || !preg_match('~^\* SEARCH(?: (.+))?\r\n$~iD', $line, $m)) {
				throw new Exception('Invalid SEARCH response');
			}

			$uids = [];
			foreach (isset($m[1]) ? explode(' ', $m[1]) : [] as $uid) {
				$uids[self::parseUid($uid)] = true;
			}
		}

		if ($uids === null) {
			throw new Exception('The server did not send a SEARCH response');
		}

		$res = [];
		foreach (array_chunk($uids, self::FetchBatchSize, true) as $batch) {
			array_push($res, ...$this->fetchMessages(uids: $batch));
		}
		return $res;
	}


	/**
	 * Returns the UIDVALIDITY of the folder. UIDs only grow and are never reused, also across sessions,
	 * as long as this number stays the same; when it changes, all remembered UIDs are invalid.
	 * @throws Exception  The connection failed or the server did not send it.
	 */
	public function getUidValidity(): int
	{
		$this->connectIfNeeded();
		return $this->uidValidity ?? throw new Exception('The server did not send UIDVALIDITY');
	}


	/**
	 * Returns all folders on the server as name => attributes, with names in UTF-8.
	 * @return array<string, list<string>>
	 */
	public function getFolders(): array
	{
		if ($this->folders === null) {
			$quotedPattern = '~^\* LIST \(([^)]*)\) (?:"(?:[^"\\\]|\\\.)*"|NIL) (?:"((?:[^"\\\]|\\\.)*)"|(\S+))~';
			$folders = [];
			foreach ($this->connectIfNeeded()->command('LIST "" "*"') as $line) {
				$parsed = Connection::parseLiteral($line); // a name with special characters travels as a literal
				if ($parsed && preg_match('~^\* LIST \(([^)]*)\)~', $parsed[1], $m)) {
					$name = $parsed[0];
				} elseif (!$parsed && preg_match($quotedPattern, $line, $m)) {
					$name = stripslashes(($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
				} else {
					continue;
				}

				$folders[self::decodeName($name)] = preg_split('~\s+~', $m[1], -1, PREG_SPLIT_NO_EMPTY);
			}

			$this->folders = $folders; // cached only once the listing completed, so a failure can be retried
		}

		return $this->folders;
	}


	/**
	 * Returns the folder the server designates for the given purpose (RFC 6154), e.g. '\Trash'
	 * or '\Archive', or null when the server advertises none.
	 */
	public function getSpecialFolder(string $attribute): ?string
	{
		$attribute = strtolower($attribute);
		foreach ($this->getFolders() as $name => $attributes) {
			foreach ($attributes as $candidate) {
				if (strtolower($candidate) === $attribute) {
					return $name;
				}
			}
		}

		return null;
	}


	/**
	 * Closes the connection to the mailbox.
	 */
	public function close(): void
	{
		if ($this->connection) {
			try {
				$this->connection->command('LOGOUT');
			} catch (Exception) {
				// closing must not fail
			}
			$this->connection->disconnect();
			$this->connection = null;
			$this->uidValidity = null;
			$this->folders = null;
		}
	}


	/**
	 * Reads the current flags, even if a previous STORE succeeded.
	 * @return list<string>
	 * @internal
	 */
	public function getMessageFlags(int $uid): array
	{
		$flags = null;
		foreach ($this->getConnection()->command("UID FETCH $uid (UID FLAGS)") as $line) {
			if (self::fetchUid($line) !== $uid) {
				continue;
			}

			if (preg_match_all('~[ (]FLAGS \(([^()]*)\)(?= |\) *\r\n$)~iD', $line, $m) !== 1) {
				throw new Exception("Invalid FLAGS response for UID $uid");
			}

			$flags = $m[1][0] === '' ? [] : explode(' ', $m[1][0]);
			foreach ($flags as $i => $flag) {
				// A system flag is a backslash followed by an IMAP atom. Keywords are bare atoms.
				if (!preg_match('~^\\\\?[^\x00-\x20\x7f-\xff(){%*"\\\\\]]+$~D', $flag)) {
					throw new Exception("Invalid FLAGS response for UID $uid");
				}

				if (str_starts_with($flag, '\\')) {
					$flags[$i] = '\\' . ucfirst(strtolower(substr($flag, 1)));
				}
			}
		}

		return $flags ?? throw new Exception("The server did not return UID $uid");
	}


	/** @internal */
	public function setMessageFlag(int $uid, string $flag, bool $add): void
	{
		$flag = match (strtolower($flag)) {
			'\flagged' => '\Flagged',
			'\deleted' => '\Deleted',
			default => throw new \ValueError('Expected \Flagged or \Deleted'),
		};
		$sign = $add ? '+' : '-';
		$this->getConnection()->command("UID STORE $uid {$sign}FLAGS.SILENT ($flag)");
	}


	/**
	 * Permanently removes the message from the mailbox.
	 * @internal
	 */
	public function deleteMessage(int $uid): void
	{
		$this->setMessageFlag($uid, '\Deleted', add: true);
		$this->expunge($uid);
	}


	/**
	 * Moves the message to another folder, named in UTF-8.
	 * @internal
	 */
	public function moveMessage(int $uid, string $folder): void
	{
		$connection = $this->getConnection();
		$target = Connection::quote(self::encodeName($folder));
		if ($connection->hasCapability('MOVE')) {
			$connection->command("UID MOVE $uid $target");
		} else {
			$connection->command("UID COPY $uid $target");
			$this->deleteMessage($uid);
		}
	}


	/**
	 * Returns the current session number. UIDs are only guaranteed within one session,
	 * so a message from an older one must not be acted upon.
	 * @internal
	 */
	public function getGeneration(): int
	{
		return $this->generation;
	}


	/**
	 * Returns the open connection. Unlike the entry points on the mailbox itself it never
	 * reconnects: silently opening a new session would resurrect UIDs that may no longer mean
	 * the same, and this is what the destructive operations run on.
	 * @internal
	 */
	public function getConnection(): Connection
	{
		return $this->connection ?? throw new Exception('The mailbox is closed');
	}


	private function connectIfNeeded(): Connection
	{
		if (!$this->connection) {
			$this->connect();
		}

		return $this->connection ?? throw new \LogicException;
	}


	/**
	 * @param  ?array<int, true>  $uids  restrict the fetch to these search hits
	 * @return list<Message>
	 */
	private function fetchMessages(int $afterUid = 0, ?array $uids = null): array
	{
		$set = $uids === null ? ($afterUid + 1) . ':*' : implode(',', array_keys($uids));
		$res = [];
		foreach ($this->getConnection()->command("UID FETCH $set (UID BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE)])") as $line) {
			$parsed = Connection::parseLiteral($line);
			if (!$parsed || !str_contains(strtoupper($parsed[1]), 'BODY[HEADER.FIELDS ')) {
				continue;
			}

			$uid = self::fetchUid($parsed[1]);
			// n:* always includes the last message, even when n is above its UID
			if ($uid !== null && $uid > $afterUid && ($uids === null || isset($uids[$uid]))) {
				$res[$uid] = new Message($this, $this->generation, $uid, MimeParser::parse($parsed[0])[0]);
			}
		}

		return array_values($res);
	}


	/** Looks only at FETCH attributes, never at a sequence number or keywords inside FLAGS. */
	private static function fetchUid(string $line): ?int
	{
		if (!preg_match('~^\* [1-9]\d* FETCH \((.*)\) *\r\n$~iD', $line, $m)) {
			return null;
		}

		$attributes = preg_replace('~\([^()]*\)~', '', $m[1]);
		return preg_match('~(?:^| )UID (\d+)(?= |$)~i', $attributes, $m) ? self::parseUid($m[1]) : null;
	}


	private static function parseUid(string $value): int
	{
		if (!preg_match('~^[1-9]\d{0,9}$~D', $value) || $value > 4_294_967_295 || $value > PHP_INT_MAX) {
			throw new Exception('Invalid UID in server response');
		}

		return (int) $value;
	}


	/**
	 * Selects the folder and returns its UIDVALIDITY, or null when the server does not send it.
	 */
	private function select(Connection $connection): ?int
	{
		foreach ($connection->command('SELECT ' . Connection::quote(self::encodeName($this->folder))) as $line) {
			if (preg_match('~^\* OK \[UIDVALIDITY (\d+)]~i', $line, $m)) {
				return (int) $m[1];
			}
		}

		return null;
	}


	/**
	 * Removes messages flagged as deleted. Without the UIDPLUS extension the server can only
	 * expunge the whole folder, which also drops messages flagged by somebody else.
	 */
	private function expunge(int $uid): void
	{
		$connection = $this->getConnection();
		$connection->command($connection->hasCapability('UIDPLUS') ? "UID EXPUNGE $uid" : 'EXPUNGE');
	}


	/** Converts a folder name from UTF-8 to the modified UTF-7 used on the wire. */
	private static function encodeName(string $name): string
	{
		return mb_convert_encoding($name, 'UTF7-IMAP', 'UTF-8');
	}


	/** Converts a folder name from the modified UTF-7 used on the wire to UTF-8. */
	private static function decodeName(string $name): string
	{
		return mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');
	}
}

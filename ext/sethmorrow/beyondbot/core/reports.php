<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\core;

/**
 * Bug reports the bot saved, for the admins to act on later.
 *
 * One report per topic: a later post in the same topic updates it, so a
 * long bug thread is one report that grows, not twenty. A report whose
 * title is close to an earlier one's is marked as a possible duplicate,
 * never merged: a person decides. Nothing here sends anything anywhere;
 * github_url() only builds a link an admin opens and submits by hand.
 *
 * Every field comes from Claude reading member posts, so it is stored as
 * plain text, cut to length, and escaped wherever it is shown.
 */
class reports
{
	public const STATUSES = ['new', 'confirmed', 'filed', 'done', 'not_a_bug', 'duplicate'];

	/** Field => longest kept, in characters. */
	public const FIELDS = [
		'title' => 120,
		'component' => 64,
		'summary' => 4000,
		'steps' => 4000,
		'expected' => 1000,
		'actual' => 1000,
		'platform' => 100,
		'version' => 64,
	];

	/** How alike two titles must be (0..100, similar_text percent) to flag a duplicate. */
	public const DUPLICATE_PERCENT = 80;

	protected \phpbb\db\driver\driver_interface $db;
	protected string $table;

	public function __construct(\phpbb\db\driver\driver_interface $db, string $table_prefix)
	{
		$this->db = $db;
		$this->table = $table_prefix . 'beyondbot_reports';
	}

	/**
	 * Claude's tool input, made safe to store: known fields only, plain
	 * one-line text where a line is expected, control characters out,
	 * each cut to its length. Null when the title or summary is missing.
	 */
	public static function clean(array $input): ?array
	{
		$out = [];
		foreach (self::FIELDS as $field => $max)
		{
			$v = is_scalar($input[$field] ?? null) ? (string) $input[$field] : '';
			$v = str_replace(["\r\n", "\r"], "\n", $v);
			$v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
			if ($max <= 120)
			{
				$v = preg_replace('/\s+/u', ' ', $v) ?? $v;
			}
			$out[$field] = mb_substr(trim($v), 0, $max);
		}
		if (mb_strlen($out['title']) < 3 || $out['summary'] === '')
		{
			return null;
		}
		return $out;
	}

	/** Lower case, letters and digits only, single spaces: what a duplicate check compares. */
	public static function normal_title(string $title): string
	{
		$t = mb_strtolower($title);
		$t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t) ?? $t;
		return trim($t);
	}

	public static function alike(string $a, string $b): bool
	{
		$a = self::normal_title($a);
		$b = self::normal_title($b);
		if ($a === '' || $b === '')
		{
			return false;
		}
		if ($a === $b)
		{
			return true;
		}
		similar_text($a, $b, $percent);
		return $percent >= self::DUPLICATE_PERCENT;
	}

	/**
	 * Save a report for a topic, or update the topic's report.
	 *
	 * @param array $fields from clean()
	 * @param array $ctx    topic_id, post_id, forum_id, user_id, source
	 * @return array{id:int,updated:bool,dup_of:int}|array{error:string}
	 */
	public function save(array $fields, array $ctx, int $now, int $daily_cap): array
	{
		$topic_id = (int) $ctx['topic_id'];
		$existing = $this->for_topic($topic_id);
		if ($existing)
		{
			$id = (int) $existing['report_id'];
			$update = ['updated' => $now, 'post_id' => (int) $ctx['post_id']];
			foreach ($fields as $k => $v)
			{
				// A later post fills in what was missing; it never blanks a field.
				if ($v !== '')
				{
					$update[$k] = $v;
				}
			}
			$this->db->sql_query('UPDATE ' . $this->table . ' SET ' . $this->db->sql_build_array('UPDATE', $update) . ' WHERE report_id = ' . $id);
			return ['id' => $id, 'updated' => true, 'dup_of' => (int) $existing['dup_of']];
		}
		if ($this->count_since($now - 86400) >= $daily_cap)
		{
			return ['error' => 'daily report limit reached'];
		}
		$dup_of = $this->find_alike($fields['title'], $fields['component']);
		$this->db->sql_return_on_error(true);
		$this->db->sql_query('INSERT INTO ' . $this->table . ' ' . $this->db->sql_build_array('INSERT', $fields + [
			'topic_id' => $topic_id,
			'post_id' => (int) $ctx['post_id'],
			'forum_id' => (int) $ctx['forum_id'],
			'user_id' => (int) $ctx['user_id'],
			'source' => (string) $ctx['source'],
			'created' => $now,
			'updated' => $now,
			'status' => 'new',
			'note' => '',
			'dup_of' => $dup_of,
		]));
		$failed = $this->db->get_sql_error_triggered();
		$this->db->sql_return_on_error(false);
		if ($failed)
		{
			// Two jobs for one topic at once: the unique key let one in.
			$row = $this->for_topic($topic_id);
			return $row ? ['id' => (int) $row['report_id'], 'updated' => true, 'dup_of' => (int) $row['dup_of']] : ['error' => 'could not save'];
		}
		return ['id' => (int) $this->db->sql_nextid(), 'updated' => false, 'dup_of' => $dup_of];
	}

	public function for_topic(int $topic_id): ?array
	{
		$result = $this->db->sql_query_limit('SELECT * FROM ' . $this->table . ' WHERE topic_id = ' . $topic_id, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return $row ?: null;
	}

	public function get(int $id): ?array
	{
		$result = $this->db->sql_query_limit('SELECT * FROM ' . $this->table . ' WHERE report_id = ' . $id, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return $row ?: null;
	}

	public function count_since(int $since): int
	{
		$result = $this->db->sql_query('SELECT COUNT(report_id) AS n FROM ' . $this->table . ' WHERE created >= ' . $since);
		$n = (int) $this->db->sql_fetchfield('n');
		$this->db->sql_freeresult($result);
		return $n;
	}

	/** The newest open report with a title like this one (and the same component, when both name one), or 0. */
	protected function find_alike(string $title, string $component): int
	{
		$result = $this->db->sql_query_limit('SELECT report_id, title, component FROM ' . $this->table . "
			WHERE status <> 'not_a_bug' ORDER BY report_id DESC", 500);
		$found = 0;
		while ($row = $this->db->sql_fetchrow($result))
		{
			$same_part = $component === '' || $row['component'] === '' || mb_strtolower($component) === mb_strtolower($row['component']);
			if ($same_part && self::alike($title, $row['title']))
			{
				$found = (int) $row['report_id'];
				break;
			}
		}
		$this->db->sql_freeresult($result);
		return $found;
	}

	/** @return list<array> newest first, optionally one status only */
	public function list(string $status, int $limit, int $start = 0): array
	{
		$where = in_array($status, self::STATUSES, true) ? " WHERE status = '" . $this->db->sql_escape($status) . "'" : '';
		$result = $this->db->sql_query_limit('SELECT * FROM ' . $this->table . $where . ' ORDER BY report_id DESC', $limit, $start);
		$rows = $this->db->sql_fetchrowset($result);
		$this->db->sql_freeresult($result);
		return $rows ?: [];
	}

	public function total(string $status): int
	{
		$where = in_array($status, self::STATUSES, true) ? " WHERE status = '" . $this->db->sql_escape($status) . "'" : '';
		$result = $this->db->sql_query('SELECT COUNT(report_id) AS n FROM ' . $this->table . $where);
		$n = (int) $this->db->sql_fetchfield('n');
		$this->db->sql_freeresult($result);
		return $n;
	}

	public function set_status(int $id, string $status, string $note, int $now): bool
	{
		if (!in_array($status, self::STATUSES, true))
		{
			return false;
		}
		$this->db->sql_query('UPDATE ' . $this->table . ' SET ' . $this->db->sql_build_array('UPDATE', [
			'status' => $status,
			'note' => mb_substr($note, 0, 2000),
			'updated' => $now,
		]) . ' WHERE report_id = ' . $id);
		return (bool) $this->db->sql_affectedrows();
	}

	/**
	 * Remember the GitHub issue a report was filed as (1.2.0), and mark it
	 * filed. A report that is a duplicate of a filed one points at that
	 * one's issue instead, and is marked a duplicate.
	 */
	public function set_issue(int $id, string $repo, string $url, int $now, bool $duplicate = false): void
	{
		$this->db->sql_query('UPDATE ' . $this->table . ' SET ' . $this->db->sql_build_array('UPDATE', [
			'issue_repo' => mb_substr($repo, 0, 100),
			'issue_url' => mb_substr($url, 0, 255),
			'issue_state' => '',
			'status' => $duplicate ? 'duplicate' : 'filed',
			'updated' => $now,
		]) . ' WHERE report_id = ' . $id);
	}

	/** Most tries at filing one report, and the wait before each next one (after try n, WAITS[n]). */
	public const MAX_TRIES = 5;
	public const WAITS = [1 => 600, 2 => 3600, 3 => 6 * 3600, 4 => 24 * 3600];
	/** How long after it was saved a report is still filed by a retry, or followed by later posts. */
	public const RETRY_DAYS = 7;
	public const FOLLOW_DAYS = 30;
	/** Most later posts added to one issue without the bot being called. */
	public const MAX_FOLLOWUPS = 5;

	/**
	 * Note that a report is about to be sent to $repo (1.2.0): if no
	 * clear answer comes back, the next try looks there for it first.
	 */
	public function mark_attempt(int $id, string $repo, int $now): void
	{
		$this->db->sql_query('UPDATE ' . $this->table . ' SET ' . $this->db->sql_build_array('UPDATE', [
			'issue_repo' => mb_substr($repo, 0, 100),
			'issue_state' => 'pending',
			'issue_try_time' => $now,
		]) . ', issue_tries = issue_tries + 1 WHERE report_id = ' . $id);
	}

	/** A try ended without an issue: 'pending' when it may have made one, else 'failed'. */
	public function mark_failed(int $id, bool $unsure): void
	{
		$this->db->sql_query('UPDATE ' . $this->table . " SET issue_state = '" . ($unsure ? 'pending' : 'failed') . "' WHERE report_id = " . $id);
	}

	/** A report that will not be filed after all (its post is gone, its forum went private): no more tries. */
	public function give_up(int $id): void
	{
		$this->db->sql_query('UPDATE ' . $this->table . " SET issue_state = '' WHERE report_id = " . $id);
	}

	/**
	 * Reports told to the bot whose filing failed and whose next try is due.
	 *
	 * @return list<array>
	 */
	public function retry_due(int $now, int $limit): array
	{
		$result = $this->db->sql_query_limit('SELECT * FROM ' . $this->table . "
			WHERE issue_url = '' AND " . $this->db->sql_in_set('issue_state', ['pending', 'failed']) . "
				AND status = 'new' AND source = 'mention'
				AND issue_tries < " . self::MAX_TRIES . '
				AND created >= ' . ($now - self::RETRY_DAYS * 86400) . '
			ORDER BY issue_try_time ASC', 50);
		$out = [];
		while (($row = $this->db->sql_fetchrow($result)) && count($out) < $limit)
		{
			if (self::retry_is_due($row, $now))
			{
				$out[] = $row;
			}
		}
		$this->db->sql_freeresult($result);
		return $out;
	}

	/** When the next failed filing is due, or 0 when none is waiting. */
	public function next_retry(int $now): int
	{
		$result = $this->db->sql_query_limit('SELECT issue_tries, issue_try_time FROM ' . $this->table . "
			WHERE issue_url = '' AND " . $this->db->sql_in_set('issue_state', ['pending', 'failed']) . "
				AND status = 'new' AND source = 'mention'
				AND issue_tries < " . self::MAX_TRIES . '
				AND created >= ' . ($now - self::RETRY_DAYS * 86400), 200);
		$next = 0;
		while ($row = $this->db->sql_fetchrow($result))
		{
			// At least 1: 0 means nothing is waiting.
			$at = max(1, (int) $row['issue_try_time'] + (self::WAITS[(int) $row['issue_tries']] ?? 0));
			$next = $next === 0 ? $at : min($next, $at);
		}
		$this->db->sql_freeresult($result);
		return $next;
	}

	/**
	 * After the admin saves a new token (the usual fix for a refused one),
	 * reports it refused get their tries back and are due at once.
	 */
	public function retry_refused_now(int $now): void
	{
		$this->db->sql_query('UPDATE ' . $this->table . " SET issue_tries = 0, issue_try_time = 0
			WHERE issue_url = '' AND issue_state = 'failed' AND status = 'new' AND source = 'mention'
				AND created >= " . ($now - self::RETRY_DAYS * 86400));
	}

	public static function retry_is_due(array $row, int $now): bool
	{
		$tries = (int) $row['issue_tries'];
		return $tries < self::MAX_TRIES && $now >= (int) $row['issue_try_time'] + (self::WAITS[$tries] ?? 0);
	}

	/**
	 * The report a new post by $user_id in $topic_id adds to, without the
	 * bot being called: one the bot filed on GitHub for that member, still
	 * open, not too old, and not followed too often. Null otherwise. One
	 * indexed SELECT, so it is cheap enough for every reply.
	 */
	public function followup_target(int $topic_id, int $user_id, int $now): ?array
	{
		$row = $this->for_topic($topic_id);
		if (!$row || (int) $row['user_id'] !== $user_id || $user_id <= 1)
		{
			return null;
		}
		return self::followable($row, $now) ? $row : null;
	}

	public static function followable(array $row, int $now): bool
	{
		return (string) $row['status'] === 'filed'
			&& (string) ($row['issue_url'] ?? '') !== ''
			&& (int) ($row['followups'] ?? 0) < self::MAX_FOLLOWUPS
			&& (int) $row['created'] >= $now - self::FOLLOW_DAYS * 86400;
	}

	public function add_followup(int $id): void
	{
		$this->db->sql_query('UPDATE ' . $this->table . ' SET followups = followups + 1 WHERE report_id = ' . $id);
	}

	/**
	 * A board address without the default port (1.2.1). A board whose
	 * server settings name port 80 or 443 gets it in generate_board_url(),
	 * and openxtalk.org's first filed issue linked back to
	 * "http://openxtalk.org:80/forum/...". The port is dropped only where
	 * it is the scheme's own, so the address still goes where it went.
	 * Not used for issue_mark(): that hashes the board address as it was,
	 * so a retry still finds an issue an earlier try opened.
	 */
	public static function tidy_url(string $url): string
	{
		return (string) preg_replace(['#^(http://[^/:?\#]+):80(?=[/?\#]|$)#i', '#^(https://[^/:?\#]+):443(?=[/?\#]|$)#i'], '$1', $url);
	}

	/**
	 * The mark put in an issue's body that says which board and report it
	 * came from, so a retry can find an issue an earlier try opened.
	 */
	public static function issue_mark(string $board_url, int $id): string
	{
		return '<!-- beyondbot-report:' . substr(sha1(rtrim($board_url, '/')), 0, 12) . ':' . $id . ' -->';
	}

	/**
	 * Which repository a report goes in: the one Claude named, when it is
	 * one of the admin's; otherwise the admin's first.
	 *
	 * @param array<string,string> $repos owner/name => what belongs there
	 */
	public static function pick_repo(array $repos, $named): string
	{
		if (!$repos)
		{
			return '';
		}
		$named = is_string($named) ? trim($named) : '';
		foreach (array_keys($repos) as $repo)
		{
			if (strcasecmp($repo, $named) === 0)
			{
				return $repo;
			}
		}
		return (string) array_key_first($repos);
	}

	/**
	 * The parts of a report a later post changed (1.2.0): the fields of
	 * $after that are set and differ from $before, for a comment on the
	 * report's issue. The title is left out: the issue keeps its own.
	 *
	 * @return array<string,string>
	 */
	public static function changes(array $before, array $after): array
	{
		$out = [];
		foreach (array_keys(self::FIELDS) as $field)
		{
			$now = trim((string) ($after[$field] ?? ''));
			if ($field !== 'title' && $now !== '' && $now !== trim((string) ($before[$field] ?? '')))
			{
				$out[$field] = $now;
			}
		}
		return $out;
	}

	public function delete(int $id): void
	{
		$this->db->sql_query('DELETE FROM ' . $this->table . ' WHERE report_id = ' . $id);
	}

	/**
	 * GitHub's "new issue" page with the report filled in. The admin
	 * reads it there and presses Submit: the board holds no token.
	 * Kept under GitHub's URL length limit by cutting the longest fields.
	 */
	public static function github_url(string $repo, array $r, string $post_url): string
	{
		if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo))
		{
			return '';
		}
		$body = self::issue_body($r, $post_url, 4000);
		$url = 'https://github.com/' . $repo . '/issues/new?' . http_build_query(['title' => (string) $r['title'], 'body' => $body], '', '&', PHP_QUERY_RFC3986);
		foreach ([800, 200] as $max)
		{
			if (strlen($url) <= 7500)
			{
				break;
			}
			$body = self::issue_body($r, $post_url, $max);
			$url = 'https://github.com/' . $repo . '/issues/new?' . http_build_query(['title' => (string) $r['title'], 'body' => $body], '', '&', PHP_QUERY_RFC3986);
		}
		return $url;
	}

	public static function issue_body(array $r, string $post_url, int $max_section): string
	{
		$out = [];
		$sections = [
			'summary' => 'Summary',
			'steps' => 'Steps to reproduce',
			'expected' => 'Expected',
			'actual' => 'Actual',
		];
		foreach ($sections as $field => $heading)
		{
			$v = trim((string) ($r[$field] ?? ''));
			if ($v !== '')
			{
				if (mb_strlen($v) > $max_section)
				{
					$v = mb_substr($v, 0, $max_section) . ' [...]';
				}
				$out[] = '### ' . $heading . "\n\n" . $v;
			}
		}
		$facts = [];
		foreach (['component' => 'Component', 'platform' => 'Platform', 'version' => 'Version'] as $field => $label)
		{
			if (trim((string) ($r[$field] ?? '')) !== '')
			{
				$facts[] = '- ' . $label . ': ' . trim((string) $r[$field]);
			}
		}
		if ($facts)
		{
			$out[] = implode("\n", $facts);
		}
		$out[] = 'Reported on the forum: ' . $post_url . "\n\n_Summarised by Beyond Bot from the forum post; check it against the post before acting._";
		return implode("\n\n", $out);
	}
}

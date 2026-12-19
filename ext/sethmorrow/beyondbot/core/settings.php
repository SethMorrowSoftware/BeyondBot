<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\core;

/**
 * The admin panel's settings, read in one place.
 *
 * The API key is in config_text (never cached in the board's config
 * cache, never sent to a template); everything else is plain config.
 */
class settings
{
	protected \phpbb\config\config $config;
	protected \phpbb\config\db_text $config_text;

	public function __construct(\phpbb\config\config $config, \phpbb\config\db_text $config_text)
	{
		$this->config = $config;
		$this->config_text = $config_text;
	}

	public static function id_list(string $csv): array
	{
		$ids = [];
		foreach (preg_split('/[\s,]+/', $csv, -1, PREG_SPLIT_NO_EMPTY) as $id)
		{
			if (ctype_digit($id) && (int) $id > 0)
			{
				$ids[] = (int) $id;
			}
		}
		return array_values(array_unique($ids));
	}

	public function enabled(): bool
	{
		return (bool) $this->config['beyondbot_enabled'];
	}

	public function forum_ids(): array
	{
		return self::id_list((string) $this->config['beyondbot_forum_ids']);
	}

	public function bot_user_id(): int
	{
		return (int) $this->config['beyondbot_user_id'];
	}

	public function bot_name(): string
	{
		return (string) ($this->config['beyondbot_name'] ?: 'Beyond Bot');
	}

	public function api_key(): string
	{
		return trim((string) $this->config_text->get('beyondbot_api_key'));
	}

	public function model(): string
	{
		$custom = trim((string) $this->config['beyondbot_custom_model']);
		return $custom !== '' ? $custom : (string) $this->config['beyondbot_model'];
	}

	public function custom_prices(): ?array
	{
		$in = (float) $this->config['beyondbot_custom_price_in'];
		$out = (float) $this->config['beyondbot_custom_price_out'];
		return ($in > 0 && $out > 0) ? [$in, $out] : null;
	}

	public function system_prompt(array $board_tags = []): string
	{
		return prompt::system(
			(string) $this->config_text->get('beyondbot_primer'),
			(string) $this->config_text->get('beyondbot_extra'),
			$board_tags,
			$this->reports_enabled(),
			$this->issues_on() ? $this->issue_repos() : []
		);
	}

	/** Bug reports on (1.1.0). False before the 1.1.0 migration has run. */
	public function reports_enabled(): bool
	{
		return (bool) ($this->config['beyondbot_reports_enabled'] ?? false);
	}

	public function report_forum_ids(): array
	{
		return self::id_list((string) ($this->config['beyondbot_report_forum_ids'] ?? ''));
	}

	public function reports_daily(): int
	{
		return (int) ($this->config['beyondbot_reports_daily'] ?? 20);
	}

	public function report_model(): string
	{
		$m = (string) ($this->config['beyondbot_report_model'] ?? '');
		return $m !== '' ? $m : 'claude-haiku-5-5';
	}

	/** Where the 1.2.0 migration starts the repository list. One a line, "owner/name: what belongs there"; the first is where a report goes when Claude is unsure. */
	public const DEFAULT_ISSUE_REPOS = "SethMorrowSoftware/OpenXTalk-Beyond: OXT-Beyond itself: the IDE, the engine and script language, the dictionary and docs, standalone, Android and web builds\n"
		. "SethMorrowSoftware/xtalk-suite: an xTalk Suite extension or app (sodiumxt, curlxt, box2dxt, box3dxt, audioxt, pdfxt, xlsxt, any other ...xt extension, Riptide, No Cloud, Hold'em)\n"
		. "SethMorrowSoftware/beyond-experimental: something that happens only in OXT-Beyond Experimental, not in OXT-Beyond\n"
		. "SethMorrowSoftware/OXTB7: OXTB7, the classic xTalk environment on the LiveCode Community 7 engine (its IDE, engine or builds), not OXT-Beyond\n"
		. "SethMorrowSoftware/BeyondBot: Beyond Bot itself, the forum's AI helper";

	/**
	 * Bug reports filed on GitHub by the bot itself (1.2.0): switched on,
	 * a token saved and at least one repository listed. False before the
	 * 1.2.0 migration has run.
	 */
	public function issues_on(): bool
	{
		return $this->reports_enabled()
			&& (bool) ($this->config['beyondbot_issues_auto'] ?? false)
			&& $this->github_token() !== ''
			&& $this->issue_repos() !== [];
	}

	public function github_token(): string
	{
		return trim((string) $this->config_text->get('beyondbot_github_token'));
	}

	public function github_api(): string
	{
		return trim((string) ($this->config['beyondbot_github_api'] ?? ''));
	}

	/** @return string[] */
	public function issue_labels(): array
	{
		return array_values(array_filter(array_map('trim', explode(',', (string) ($this->config['beyondbot_issue_labels'] ?? '')))));
	}

	/**
	 * The repositories the bot may file in, with what each is for, in the
	 * admin's order; the first is where a report goes when Claude names
	 * none of them.
	 *
	 * @return array<string,string> owner/name => what belongs there
	 */
	public function issue_repos(): array
	{
		return self::parse_repos((string) $this->config_text->get('beyondbot_issue_repos'));
	}

	/**
	 * "owner/name: what belongs there", one a line. Lines that are not
	 * that shape are left out; a repository named twice keeps its first.
	 *
	 * @return array<string,string>
	 */
	public static function parse_repos(string $text): array
	{
		$out = [];
		foreach (preg_split('/\R/u', $text) as $line)
		{
			$line = trim($line);
			if ($line === '' || $line[0] === '#')
			{
				continue;
			}
			$parts = preg_split('/\s*[:=]\s*/u', $line, 2);
			$repo = trim($parts[0]);
			if (!github::valid_repo($repo) || isset($out[$repo]))
			{
				continue;
			}
			$out[$repo] = mb_substr(trim(preg_replace('/\s+/u', ' ', $parts[1] ?? '') ?? ''), 0, 300);
		}
		return $out;
	}

	/** When a failed filing is next due to be tried again (1.2.0), or 0. Read by the queue's cron task. */
	public function issue_retry_at(): int
	{
		return (int) ($this->config['beyondbot_issue_retry_at'] ?? 0);
	}

	public function set_issue_retry_at(int $at): void
	{
		if ($this->issue_retry_at() !== $at && isset($this->config['beyondbot_issue_retry_at']))
		{
			$this->config->set('beyondbot_issue_retry_at', $at, false);
		}
	}

	/** Whether the queue's cron task has a failed filing to try again (cheap: config only). */
	public function issue_retry_due(int $now): bool
	{
		$at = $this->issue_retry_at();
		return $at > 0 && $now >= $at && (bool) ($this->config['beyondbot_issues_auto'] ?? false);
	}

	/** Why the last GitHub filing failed, or '' (1.2.0). Shown in the status panel. */
	public function github_error(): string
	{
		return (string) ($this->config['beyondbot_github_error'] ?? '');
	}

	public function set_github_error(string $message): void
	{
		$this->config->set('beyondbot_github_error', mb_substr($message, 0, 255));
	}

	/**
	 * The second name members can call the bot by when they mean to
	 * report a bug ("@Bug Bot"). Only answers while issues are filed.
	 */
	public function bug_name(): string
	{
		return trim((string) ($this->config['beyondbot_bug_name'] ?? ''));
	}

	public function domains(): array
	{
		$list = preg_split('/[\s,]+/', (string) $this->config['beyondbot_domains'], -1, PREG_SPLIT_NO_EMPTY);
		return $list ?: output_filter::DEFAULT_DOMAINS;
	}

	/** How long a refused key (with no new key saved) waits before the bot tries it again. */
	public const ERROR_RETRY_SECONDS = 600;

	/** A short tag of the saved key, so a stored error can tell whether the key has changed since. */
	public function key_tag(): string
	{
		$key = $this->api_key();
		return $key === '' ? '' : substr(hash('sha256', $key), 0, 16);
	}

	/**
	 * Pause the bot after the API refused the key or the model. The key it
	 * refused and the time are kept beside the message, so the pause ends
	 * by itself: at once when a different key is saved, by any route, and
	 * otherwise every ERROR_RETRY_SECONDS, for one more try (a key whose
	 * credit was topped up, or a model that came back).
	 */
	public function set_error(string $message, ?int $now = null): void
	{
		$this->config->set('beyondbot_last_error', mb_substr($message, 0, 255));
		$this->config->set('beyondbot_error_key', $this->key_tag());
		$this->config->set('beyondbot_error_time', (int) ($now ?? time()));
	}

	public function clear_error(): void
	{
		$this->config->set('beyondbot_last_error', '');
	}

	public function has_error(): bool
	{
		return (string) $this->config['beyondbot_last_error'] !== '';
	}

	/**
	 * True when a stored error should no longer hold the bot: the key was
	 * changed since it was refused, or the retry wait is over. An error
	 * stored by an older version (no key tag, no time) is due at once.
	 */
	public function error_retry_due(int $now): bool
	{
		if (!$this->has_error() || $this->api_key() === '')
		{
			return false;
		}
		if ((string) $this->config['beyondbot_error_key'] !== $this->key_tag())
		{
			return true;
		}
		return $now - (int) $this->config['beyondbot_error_time'] >= self::ERROR_RETRY_SECONDS;
	}

	public function get(string $name)
	{
		return $this->config['beyondbot_' . $name];
	}

	/** The shape limits::decide() reads. */
	public function for_limits(): array
	{
		return [
			'enabled' => $this->enabled(),
			'has_key' => $this->api_key() !== '',
			'api_error' => (string) $this->config['beyondbot_last_error'] !== '',
			'has_knowledge' => (int) $this->config['beyondbot_kb_chunks'] > 0
				&& trim((string) $this->config_text->get('beyondbot_primer')) !== '',
			'forum_ids' => $this->forum_ids(),
			'group_ids' => self::id_list((string) $this->config['beyondbot_group_ids']),
			'min_posts' => (int) $this->config['beyondbot_min_posts'],
			'user_daily' => (int) $this->config['beyondbot_user_daily'],
			'topic_max' => (int) $this->config['beyondbot_topic_max'],
			'board_daily' => (int) $this->config['beyondbot_board_daily'],
			'month_cap_micro' => (int) round(((float) $this->config['beyondbot_month_cap']) * 1000000),
			'blocked_topics' => self::id_list((string) $this->config['beyondbot_blocked_topics']),
		];
	}
}

<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\core;

/**
 * Works the queue: one question at a time, every limit checked first.
 *
 * Run by the cron task. Nothing here runs while a member is posting.
 * A job ends in one of four states: done (answered), skipped (a limit or
 * a rule said no, or Claude declined), failed (errors three times), or
 * still pending (waiting for approval, the cap, or a working API key).
 * Every outcome that cost money or posted anything is written to the log.
 */
class worker
{
	public const MAX_ATTEMPTS = 3;

	protected settings $settings;
	protected store $store;
	protected forum $forum;
	protected knowledge $knowledge;
	protected \phpbb\language\language $language;
	protected ?\phpbb\log\log_interface $log;
	/** @var callable(string $api_key, string $base_url): gateway */
	protected $gateway_factory;
	/** @var callable(): int */
	protected $clock;
	protected ?reports $reports;
	/** @var callable(string $token, string $api): github */
	protected $github_factory;
	/** The GitHub issue the current answer's report went to: url and kind (new, known, tracked), or null. */
	protected ?array $issue = null;

	public function __construct(settings $settings, store $store, forum $forum, knowledge $knowledge,
		\phpbb\language\language $language, ?\phpbb\log\log_interface $log, callable $gateway_factory, ?callable $clock = null, ?reports $reports = null,
		?callable $github_factory = null)
	{
		$this->reports = $reports;
		$this->github_factory = $github_factory ?? static fn (string $token, string $api): github => new github($token, $api);
		$this->settings = $settings;
		$this->store = $store;
		$this->forum = $forum;
		$this->knowledge = $knowledge;
		$this->language = $language;
		$this->log = $log;
		$this->gateway_factory = $gateway_factory;
		$this->clock = $clock ?? 'time';
	}

	protected function now(): int
	{
		return (int) ($this->clock)();
	}

	/**
	 * @return array<string,int> how many jobs ended how
	 */
	/**
	 * @param callable|null $before_job called before each question, so the
	 *                                  cron task can show its lock is still alive
	 */
	public function run(int $limit, float $budget = 90.0, ?callable $before_job = null): array
	{
		$this->language->add_lang('common', 'sethmorrow/beyondbot');
		$deadline = microtime(true) + $budget;
		$tally = [];
		foreach ($this->store->due_jobs($limit, $this->now()) as $job)
		{
			if ($before_job)
			{
				$before_job();
			}
			$outcome = $this->process($job);
			$tally[$outcome] = ($tally[$outcome] ?? 0) + 1;
			if ($outcome === 'paused' || microtime(true) >= $deadline)
			{
				break;
			}
		}
		// Filings that failed earlier, a few a run, while there is time.
		if (microtime(true) < $deadline)
		{
			$filed = $this->retry_filings(3, $before_job);
			if ($filed)
			{
				$tally['issue_filed'] = $filed;
			}
		}
		$this->store->prune($this->now() - 90 * 86400);
		return $tally;
	}

	/**
	 * @return string answered|skipped|waiting|limit_note|retry|failed|paused
	 */
	public function process(array $job): string
	{
		$now = $this->now();
		$job_id = (int) $job['job_id'];
		$q = $this->forum->question((int) $job['post_id']);
		if (!$q)
		{
			$this->store->update_job($job_id, ['status' => store::SKIPPED, 'reason' => 'post gone']);
			return 'skipped';
		}
		if (($job['kind'] ?? '') === store::KIND_REPORT)
		{
			return $this->capture($job, $q);
		}
		if (($job['kind'] ?? '') === store::KIND_FOLLOWUP)
		{
			return $this->followup($job, $q);
		}

		$asker = (int) $q['poster_id'];
		$facts = [
			'forum_id' => (int) $q['forum_id'],
			'topic_id' => (int) $q['topic_id'],
			'topic_locked' => (int) $q['topic_status'] === ITEM_LOCKED,
			'asker_is_bot' => $asker === $this->settings->bot_user_id(),
			'asker_ignored' => $asker === ANONYMOUS
				|| in_array((int) $q['user_type'], [USER_IGNORE, USER_INACTIVE], true)
				|| $this->forum->is_banned($asker),
			'asker_group_ids' => $this->forum->groups($asker),
			'asker_posts' => (int) $q['user_posts'],
			'visibility' => self::visibility((int) $q['post_visibility']),
			'age_seconds' => $now - (int) $q['post_time'],
		];
		$counts = $this->store->counts($asker, (int) $q['topic_id'], $now);
		[$verdict, $reason] = limits::decide($this->settings->for_limits(), $facts, $counts);

		$base_log = ['job_id' => $job_id, 'post_id' => (int) $q['post_id'], 'topic_id' => (int) $q['topic_id'], 'user_id' => $asker, 'log_time' => $now];

		if ($verdict === limits::SKIP)
		{
			$this->store->update_job($job_id, ['status' => store::SKIPPED, 'reason' => $reason]);
			$this->store->log($base_log + ['outcome' => 'skipped', 'detail' => $reason]);
			return 'skipped';
		}
		if ($verdict === limits::WAIT)
		{
			$later = $reason === 'waiting for moderator approval' ? 600 : 3600;
			$this->store->update_job($job_id, ['next_try' => $now + $later, 'reason' => $reason]);
			return 'waiting';
		}
		if ($verdict === limits::USER_LIMIT)
		{
			$this->store->update_job($job_id, ['status' => store::SKIPPED, 'reason' => $reason]);
			if (!$this->store->limit_note_sent($asker, $now))
			{
				$note = $this->language->lang('BEYONDBOT_LIMIT_NOTE', (int) $this->settings->get('user_daily'));
				$reply_id = $this->forum->post_reply($this->settings->bot_user_id(), $q, $this->quote($q) . $note);
				$this->store->log($base_log + ['outcome' => store::LIMIT_NOTE, 'detail' => $reason, 'reply_post_id' => $reply_id]);
				return 'limit_note';
			}
			$this->store->log($base_log + ['outcome' => 'skipped', 'detail' => $reason]);
			return 'skipped';
		}

		return $this->answer($job, $q, $base_log);
	}

	protected function answer(array $job, array $q, array $base_log): string
	{
		$job_id = (int) $job['job_id'];
		$started = microtime(true);
		$board_tags = $this->forum->board_tags();
		$this->issue = null;
		$file = $this->reports !== null && $this->settings->issues_on();
		$responder = new responder(
			($this->gateway_factory)($this->settings->api_key(), (string) $this->settings->get('api_base')),
			$this->knowledge,
			[
				'model' => $this->settings->model(),
				'effort' => (string) ($this->settings->get('effort') ?: 'medium'),
				'max_tokens' => max(1024, (int) $this->settings->get('max_tokens')),
				'system' => $this->settings->system_prompt($board_tags),
				'reporter' => $this->reporter($q, 'mention', $file),
				'repos' => $file ? $this->settings->issue_repos() : [],
			]
		);
		$user_turn = prompt::user_turn(
			['title' => $q['topic_title'], 'forum_name' => $q['forum_name']],
			$this->forum->context((int) $q['topic_id'], (int) $q['topic_first_post_id'], (int) $q['post_id']),
			['post_id' => (int) $q['post_id'], 'author' => $q['username'], 'time' => (int) $q['post_time'], 'text' => $q['text']],
			$file && ($job['kind'] ?? '') === store::KIND_BUG
		);

		try
		{
			$r = $responder->answer($user_turn);
		}
		catch (gateway_error $e)
		{
			return $this->failed_call($job, $base_log + $this->usage_log($e->calls, $started), $e);
		}

		$log = $base_log + $this->usage_log($r['calls'], $started) + ['queries' => json_encode($r['queries'])];

		if ($r['stop_reason'] === 'refusal')
		{
			$this->store->update_job($job_id, ['status' => store::SKIPPED, 'reason' => 'Claude declined']);
			$this->store->log($log + ['outcome' => 'refused', 'detail' => 'Claude declined to answer']);
			return 'skipped';
		}
		$filter = new output_filter($this->settings->domains(), max(500, (int) $this->settings->get('max_chars')), $this->settings->bot_name(), $board_tags);
		$text = $filter->clean($r['text']);
		if ($text === null)
		{
			// The member asked and the calls were paid for: say so in the
			// topic rather than leave them waiting for a reply that never
			// comes. The note has no footer: it is not an answer.
			try
			{
				$reply_id = $this->forum->post_reply($this->settings->bot_user_id(), $q,
					$this->quote($q) . $this->language->lang('BEYONDBOT_NO_ANSWER') . $this->issue_line());
			}
			catch (\Throwable $e)
			{
				$reply_id = 0;
			}
			$this->store->update_job($job_id, ['status' => store::SKIPPED, 'reason' => 'empty answer', 'reply_post_id' => $reply_id]);
			$this->store->log($log + ['outcome' => 'empty', 'reply_post_id' => $reply_id, 'detail' => self::ending($r) . '; nothing to post after filtering; ' . ($reply_id ? 'a short note was posted' : 'the note could not be posted') . $this->issue_detail()]);
			return 'skipped';
		}

		try
		{
			$reply_id = $this->forum->post_reply($this->settings->bot_user_id(), $q,
				$this->quote($q) . $text . $this->issue_line() . "\n\n" . $this->language->lang('BEYONDBOT_FOOTER'));
		}
		catch (\Throwable $e)
		{
			$this->store->update_job($job_id, ['status' => store::FAILED, 'reason' => 'posting failed']);
			$this->store->log($log + ['outcome' => 'failed', 'detail' => 'posting failed: ' . $e->getMessage() . $this->issue_detail()]);
			return 'failed';
		}
		$this->store->update_job($job_id, ['status' => store::DONE, 'reason' => '', 'reply_post_id' => $reply_id]);
		$this->store->log($log + ['outcome' => store::ANSWERED, 'reply_post_id' => $reply_id, 'detail' => self::ending($r) . $this->issue_detail()]);
		return 'answered';
	}

	/**
	 * The callable that saves a report for this question's topic, or null
	 * when reports are off (then Claude never sees the tool).
	 */
	protected function reporter(array $q, string $source, bool $file = false): ?callable
	{
		if (!$this->reports || !$this->settings->reports_enabled())
		{
			return null;
		}
		return function (array $input) use ($q, $source, $file): string {
			$fields = reports::clean($input);
			if ($fields === null)
			{
				return 'Not saved: a report needs a title and a summary.';
			}
			// The topic's report as it was, to tell what this post adds to its issue.
			$before = $file ? $this->reports->for_topic((int) $q['topic_id']) : null;
			$r = $this->reports->save($fields, [
				'topic_id' => (int) $q['topic_id'],
				'post_id' => (int) $q['post_id'],
				'forum_id' => (int) $q['forum_id'],
				'user_id' => (int) $q['poster_id'],
				'source' => $source,
			], $this->now(), $this->settings->reports_daily());
			if (isset($r['error']))
			{
				return 'Not saved: ' . $r['error'] . '. Answer the member as usual.';
			}
			$said = ($r['updated'] ? 'Updated report #' : 'Saved as report #') . $r['id']
				. ($r['dup_of'] ? ' (it may repeat report #' . $r['dup_of'] . ')' : '');
			if (!$file)
			{
				return $said . '. The maintainers will see it. Now answer the member as usual, without mentioning the report.';
			}
			$issue = $this->file_issue((int) $r['id'], (int) $r['dup_of'], $input['repository'] ?? null, $q, $before);
			// A second call in one answer finds the issue the first one opened:
			// the member is still told it was just logged.
			if (!($issue !== null && $this->issue !== null && $this->issue['kind'] === 'new' && $issue['url'] === $this->issue['url']))
			{
				$this->issue = $issue;
			}
			if ($issue === null)
			{
				return $said . '. It could not be filed on GitHub just now; the maintainers will still see it. Now answer the member as usual, without mentioning GitHub or an issue.';
			}
			if ($issue['kind'] === 'private')
			{
				return $said . '. This forum is not open to guests, so it is not put on GitHub (issues there are public); the maintainers will still see it. Now answer the member as usual, without mentioning GitHub or an issue.';
			}
			return $said . ($issue['kind'] === 'new' ? ' and filed on GitHub' : ', which is already on GitHub')
				. '. The forum adds the issue\'s link under your answer. Now answer the member as usual, without writing a link to the issue.';
		};
	}

	/**
	 * Put a saved report on GitHub, once. A report already filed (a later
	 * post in its topic) keeps its issue, and what the post adds to the
	 * same bug goes on that issue as a comment. A report whose title is
	 * the same as one already filed in the same repository links that
	 * issue rather than opening a second; one only like it gets its own
	 * issue that names the other, because titles alike are often two bugs
	 * and a person decides. Nothing from a forum guests cannot read is
	 * put on GitHub. A failure leaves the report saved for the admin, logs
	 * why, and never stops the answer.
	 *
	 * @param array|null $before the topic's report before this post saved it
	 * @return array{url:string,kind:string}|null kind: new, known, tracked or private (url '')
	 */
	protected function file_issue(int $report_id, int $dup_of, $named_repo, array $q, ?array $before = null): ?array
	{
		$report = $this->reports->get($report_id);
		if (!$report)
		{
			return null;
		}
		$own_url = (string) ($report['issue_url'] ?? '');
		if ($own_url !== '')
		{
			if ($before && (string) $report['status'] === 'filed' && reports::alike((string) $before['title'], (string) $report['title']))
			{
				$this->comment_changes($report, $before, $q);
			}
			return ['url' => $own_url, 'kind' => 'tracked'];
		}
		if (in_array((string) $report['status'], ['not_a_bug', 'done', 'duplicate'], true))
		{
			// An admin already decided about this topic's report: a later post does not override them.
			return null;
		}
		if (!$this->forum->guests_can_read((int) $q['forum_id']))
		{
			if ((string) ($report['issue_state'] ?? '') !== '')
			{
				$this->reports->give_up($report_id);
			}
			return ['url' => '', 'kind' => 'private'];
		}
		$now = $this->now();
		$repos = $this->settings->issue_repos();
		$tried = (string) ($report['issue_repo'] ?? '');
		$state = (string) ($report['issue_state'] ?? '');
		$github = ($this->github_factory)($this->settings->github_token(), $this->settings->github_api());
		$mark = reports::issue_mark($this->forum->board_url(), $report_id);
		if ($state === 'pending' && $tried !== '')
		{
			// An earlier try got no clear answer, and GitHub may have opened
			// the issue all the same: look for it before sending it again.
			try
			{
				$found = $github->find_issue($tried, $mark, (int) ($report['issue_try_time'] ?? 0) - 120);
			}
			catch (\Throwable $e)
			{
				// Counted as a try, so GitHub being down does not make every run ask again.
				$this->reports->mark_attempt($report_id, $tried, $now);
				$this->settings->set_issue_retry_at($this->reports->next_retry($now));
				$this->github_failed('looking for report #' . $report_id . ' in ' . $tried, $e->getMessage());
				return null;
			}
			if ($found)
			{
				$this->reports->set_issue($report_id, $tried, $found['url'], $now);
				$this->github_worked();
				return ['url' => $found['url'], 'kind' => 'new'];
			}
		}
		// A retry keeps the repository the first try chose, while it is still on the list.
		$repo = $state !== '' && $tried !== '' && isset(array_change_key_case($repos)[strtolower($tried)]) ? reports::pick_repo($repos, $tried) : reports::pick_repo($repos, $named_repo);
		$earlier = $dup_of ? $this->reports->get($dup_of) : null;
		$earlier_url = $earlier && github::issue_ref((string) ($earlier['issue_url'] ?? '')) ? (string) $earlier['issue_url'] : '';
		if ($earlier_url !== '' && strcasecmp((string) $earlier['issue_repo'], $repo) === 0
			&& reports::normal_title((string) $earlier['title']) === reports::normal_title((string) $report['title']))
		{
			$this->reports->set_issue($report_id, (string) $earlier['issue_repo'], $earlier_url, $now, true);
			return ['url' => $earlier_url, 'kind' => 'known'];
		}
		$this->reports->mark_attempt($report_id, $repo, $now);
		try
		{
			$issue = $github->create_issue($repo, (string) $report['title'], reports::issue_body($report, $this->forum->post_url((int) $q['post_id']), 4000),
				$this->settings->issue_labels(), ($earlier_url !== '' ? 'Possibly the same bug as ' . $earlier_url . " (similar title).\n\n" : '') . $mark);
		}
		catch (\Throwable $e)
		{
			$this->reports->mark_failed($report_id, $e instanceof github_failure && $e->unsure());
			$this->settings->set_issue_retry_at($this->reports->next_retry($now));
			$this->github_failed('filing report #' . $report_id . ' in ' . $repo, $e->getMessage());
			return null;
		}
		$this->reports->set_issue($report_id, $repo, $issue['url'], $now);
		$this->github_worked();
		return ['url' => $issue['url'], 'kind' => 'new'];
	}

	/**
	 * What a later post added to a report the bot filed, as a comment on
	 * its issue, so a maintainer reading the issue sees the steps or the
	 * version the member was asked for. Nothing is sent when nothing changed.
	 */
	protected function comment_changes(array $report, array $before, array $q): bool
	{
		$ref = github::issue_ref((string) $report['issue_url']);
		$changed = reports::changes($before, $report);
		if (!$ref || !$changed || !$this->forum->guests_can_read((int) $q['forum_id']))
		{
			return false;
		}
		try
		{
			($this->github_factory)($this->settings->github_token(), $this->settings->github_api())
				->add_comment($ref['repo'], $ref['number'], "A later post in the forum topic added this.\n\n" . reports::issue_body($changed, $this->forum->post_url((int) $q['post_id']), 4000));
		}
		catch (\Throwable $e)
		{
			$this->github_failed('adding to ' . $ref['repo'] . ' #' . $ref['number'], $e->getMessage());
			return false;
		}
		$this->github_worked();
		return true;
	}

	/**
	 * Try again to file reports whose filing failed (1.2.0): a refused
	 * token the admin has since replaced, GitHub down, a timeout. Each
	 * waits longer than the last, up to reports::MAX_TRIES tries within
	 * reports::RETRY_DAYS; a try that got no clear answer first looks for
	 * the issue it may have opened. When one is filed, the bot says so in
	 * the topic with the link, since the member's answer went without it.
	 *
	 * @return int how many were filed
	 */
	public function retry_filings(int $limit, ?callable $before = null): int
	{
		if (!$this->reports || !$this->settings->issues_on())
		{
			return 0;
		}
		$this->language->add_lang('common', 'sethmorrow/beyondbot');
		$now = $this->now();
		$filed = 0;
		foreach ($this->reports->retry_due($now, $limit) as $row)
		{
			if ($before)
			{
				$before();
			}
			$id = (int) $row['report_id'];
			$q = $this->forum->question((int) $row['post_id']);
			if (!$q || self::visibility((int) $q['post_visibility']) !== 'approved')
			{
				$this->reports->give_up($id);
				continue;
			}
			$this->issue = null;
			$issue = $this->file_issue($id, (int) $row['dup_of'], null, $q);
			if ($issue === null || $issue['url'] === '')
			{
				continue;
			}
			$filed++;
			// A topic the bot read on its own never heard from it, so "earlier I could not" would make no sense there.
			$this->issue = ['url' => $issue['url'], 'kind' => $issue['kind'] === 'known' ? 'known' : ((string) ($row['source'] ?? '') === 'forum' ? 'monitor' : 'later')];
			$reply_id = 0;
			if ((int) $q['topic_status'] !== ITEM_LOCKED)
			{
				try
				{
					$reply_id = $this->forum->post_reply($this->settings->bot_user_id(), $q, ltrim($this->quote($q) . $this->issue_line())
						. ($this->issue['kind'] === 'monitor' ? "\n\n" . $this->language->lang('BEYONDBOT_MONITOR_FOOTER') : ''));
				}
				catch (\Throwable $e)
				{
					$reply_id = 0;
				}
			}
			$this->store->log(['job_id' => 0, 'post_id' => (int) $q['post_id'], 'topic_id' => (int) $q['topic_id'], 'user_id' => (int) $q['poster_id'], 'log_time' => $now,
				'outcome' => 'issue_filed', 'reply_post_id' => $reply_id,
				'detail' => 'report #' . $id . ' filed on a later try' . $this->issue_detail() . ($reply_id ? '; the link was posted in the topic' : '; the link could not be posted')]);
			$this->issue = null;
		}
		$this->settings->set_issue_retry_at($this->reports->next_retry($now));
		return $filed;
	}

	/**
	 * A later post by the member whose bug the bot filed, read for details
	 * to add to the issue (1.2.0), so they need not call the bot again
	 * after it asked for the steps or the version. Nothing is posted in
	 * the forum; a comment goes on the issue only when the post adds
	 * something. Uses the cheap report model and stops after
	 * reports::MAX_FOLLOWUPS posts per report.
	 */
	protected function followup(array $job, array $q): string
	{
		$job_id = (int) $job['job_id'];
		$now = $this->now();
		$skip = function (string $reason) use ($job_id): string {
			$this->store->update_job($job_id, ['status' => store::SKIPPED, 'reason' => $reason]);
			return 'skipped';
		};
		if (!$this->reports || !$this->settings->enabled() || !$this->settings->issues_on())
		{
			return $skip('filing on GitHub is off');
		}
		$report = $this->reports->for_topic((int) $q['topic_id']);
		if (!$report || (int) $report['user_id'] !== (int) $q['poster_id'] || !reports::followable($report, $now))
		{
			return $skip('no filed report of this member to add to');
		}
		$visibility = self::visibility((int) $q['post_visibility']);
		if ($visibility === 'deleted')
		{
			return $skip('post deleted');
		}
		if ($visibility === 'unapproved')
		{
			$this->store->update_job($job_id, ['next_try' => $now + 600, 'reason' => 'waiting for moderator approval']);
			return 'waiting';
		}
		$asker = (int) $q['poster_id'];
		if (in_array((int) $q['user_type'], [USER_IGNORE, USER_INACTIVE], true) || $this->forum->is_banned($asker)
			|| (int) $q['topic_status'] === ITEM_LOCKED || in_array((int) $q['topic_id'], $this->settings->for_limits()['blocked_topics'] ?? [], true))
		{
			return $skip('member or topic not answered');
		}
		if (!$this->forum->guests_can_read((int) $q['forum_id']))
		{
			return $skip('the forum is not open to guests');
		}
		if ($this->settings->api_key() === '' || (string) $this->settings->get('last_error') !== '')
		{
			$this->store->update_job($job_id, ['next_try' => $now + 3600, 'reason' => 'no working API key']);
			return 'waiting';
		}
		if ($this->store->month_spent($now) >= $this->settings->for_limits()['month_cap_micro'])
		{
			$this->store->update_job($job_id, ['next_try' => $now + 3600, 'reason' => 'monthly spend cap reached']);
			return 'waiting';
		}

		$started = microtime(true);
		$base_log = ['job_id' => $job_id, 'post_id' => (int) $q['post_id'], 'topic_id' => (int) $q['topic_id'], 'user_id' => (int) $q['poster_id'], 'log_time' => $now];
		$commented = false;
		$reporter = function (array $input) use ($report, $q, &$commented): string {
			// The issue keeps its title; anything else Claude gives is the report as it now reads.
			$input['title'] = (string) $report['title'];
			$fields = reports::clean($input);
			if ($fields === null)
			{
				return 'Not saved: a report needs a summary.';
			}
			$this->reports->save($fields, [
				'topic_id' => (int) $q['topic_id'],
				'post_id' => (int) $q['post_id'],
				'forum_id' => (int) $q['forum_id'],
				'user_id' => (int) $report['user_id'],
				'source' => (string) $report['source'],
			], $this->now(), $this->settings->reports_daily());
			$after = $this->reports->get((int) $report['report_id']);
			$commented = $after !== null && $this->comment_changes($after, $report, $q);
			return $commented ? 'Added to the issue.' : 'Nothing new to add.';
		};
		$responder = new responder(
			($this->gateway_factory)($this->settings->api_key(), (string) $this->settings->get('api_base')),
			$this->knowledge,
			[
				'model' => $this->settings->report_model(),
				'effort' => 'low',
				'max_tokens' => 2000,
				'system' => prompt::FOLLOWUP_SYSTEM,
				'reporter' => $reporter,
			]
		);
		try
		{
			$r = $responder->capture(prompt::followup_turn($report, ['post_id' => (int) $q['post_id'], 'author' => $q['username'], 'text' => $q['text']]));
		}
		catch (gateway_error $e)
		{
			return $this->failed_call($job, $base_log + $this->usage_log([], $started), $e);
		}
		$this->reports->add_followup((int) $report['report_id']);
		$log = $base_log + $this->usage_log($r['calls'], $started);
		$this->store->update_job($job_id, ['status' => $commented ? store::DONE : store::SKIPPED, 'reason' => $commented ? '' : 'nothing new for the issue']);
		$this->store->log($log + ['outcome' => $commented ? 'followup' : 'no_followup',
			'detail' => $commented ? 'added to ' . $report['issue_url'] : ($r['reported'] ? 'read; nothing changed, or GitHub refused' : 'read; nothing new about the bug')]);
		return $commented ? 'followup' : 'skipped';
	}

	/**
	 * Show a GitHub failure in the status panel, and put it in the admin
	 * log once: not again while the same reason repeats (retries of many
	 * reports with a refused token are one problem, not twenty).
	 */
	protected function github_failed(string $what, string $why): void
	{
		$old = $this->settings->github_error();
		if ($old === '' || !str_ends_with($old, ': ' . $why))
		{
			$this->log?->add('critical', $this->settings->bot_user_id(), '127.0.0.1', 'LOG_BEYONDBOT_GITHUB_ERROR', false, [$what . ': ' . $why]);
		}
		$this->settings->set_github_error($what . ': ' . $why);
	}

	protected function github_worked(): void
	{
		if ($this->settings->github_error() !== '')
		{
			$this->settings->set_github_error('');
		}
	}

	/** The line under an answer that links the GitHub issue its report went to, or nothing. */
	protected function issue_line(): string
	{
		if ($this->issue === null || $this->issue['url'] === '')
		{
			return '';
		}
		$key = ['new' => 'BEYONDBOT_ISSUE_FILED', 'known' => 'BEYONDBOT_ISSUE_KNOWN', 'tracked' => 'BEYONDBOT_ISSUE_TRACKED', 'later' => 'BEYONDBOT_ISSUE_LATER', 'monitor' => 'BEYONDBOT_ISSUE_MONITOR'][$this->issue['kind']];
		// "OpenXTalk-Beyond #12" reads better than a long address phpBB would shorten with "...".
		$ref = github::issue_ref($this->issue['url']);
		$label = $ref ? substr($ref['repo'], strpos($ref['repo'], '/') + 1) . ' #' . $ref['number'] : $this->issue['url'];
		return "\n\n" . $this->language->lang($key, '[url=' . $this->issue['url'] . ']' . $label . '[/url]');
	}

	protected function issue_detail(): string
	{
		if ($this->issue === null)
		{
			return '';
		}
		return $this->issue['kind'] === 'private' ? '; report not put on GitHub: the forum is not open to guests' : '; issue ' . $this->issue['kind'] . ' ' . $this->issue['url'];
	}

	/**
	 * A new topic in a bug forum, read once for a report. The member
	 * limits do not apply (nobody asked the bot), but the switch, the key,
	 * the spend cap and the daily report limit do. Nothing is posted,
	 * unless reports are filed on GitHub: then a bug found this way is
	 * filed too, in the repository it belongs in, and a short reply with
	 * the issue's link is posted so the member can follow it.
	 */
	protected function capture(array $job, array $q): string
	{
		$job_id = (int) $job['job_id'];
		$now = $this->now();
		$skip = function (string $reason) use ($job_id): string {
			$this->store->update_job($job_id, ['status' => store::SKIPPED, 'reason' => $reason]);
			return 'skipped';
		};
		if (!$this->reports || !$this->settings->reports_enabled() || !$this->settings->enabled())
		{
			return $skip('reports are off');
		}
		if (!in_array((int) $q['forum_id'], $this->settings->report_forum_ids(), true))
		{
			return $skip('not a report forum any more');
		}
		$visibility = self::visibility((int) $q['post_visibility']);
		if ($visibility === 'deleted')
		{
			return $skip('post deleted');
		}
		if ($visibility === 'unapproved')
		{
			$this->store->update_job($job_id, ['next_try' => $now + 600, 'reason' => 'waiting for moderator approval']);
			return 'waiting';
		}
		if ($this->settings->api_key() === '' || (string) $this->settings->get('last_error') !== '')
		{
			$this->store->update_job($job_id, ['next_try' => $now + 3600, 'reason' => 'no working API key']);
			return 'waiting';
		}
		$cap = $this->settings->for_limits()['month_cap_micro'];
		if ($this->store->month_spent($now) >= $cap)
		{
			$this->store->update_job($job_id, ['next_try' => $now + 3600, 'reason' => 'monthly spend cap reached']);
			return 'waiting';
		}
		if ($this->reports->for_topic((int) $q['topic_id']) === null && $this->reports->count_since($now - 86400) >= $this->settings->reports_daily())
		{
			return $skip('daily report limit reached');
		}

		$started = microtime(true);
		$base_log = ['job_id' => $job_id, 'post_id' => (int) $q['post_id'], 'topic_id' => (int) $q['topic_id'], 'user_id' => (int) $q['poster_id'], 'log_time' => $now];
		$this->issue = null;
		$file = $this->settings->issues_on();
		$repos = $file ? $this->settings->issue_repos() : [];
		$responder = new responder(
			($this->gateway_factory)($this->settings->api_key(), (string) $this->settings->get('api_base')),
			$this->knowledge,
			[
				'model' => $this->settings->report_model(),
				'effort' => 'low',
				'max_tokens' => 2000,
				'system' => prompt::capture_system($repos),
				'reporter' => $this->reporter($q, 'forum', $file),
				'repos' => $repos,
			]
		);
		$turn = prompt::capture_turn(
			['title' => $q['topic_title'], 'forum_name' => $q['forum_name']],
			['post_id' => (int) $q['post_id'], 'author' => $q['username'], 'text' => $q['text']]
		);
		try
		{
			$r = $responder->capture($turn);
		}
		catch (gateway_error $e)
		{
			return $this->failed_call($job, $base_log + $this->usage_log([], $started), $e);
		}
		$log = $base_log + $this->usage_log($r['calls'], $started);
		// Filed on GitHub: tell the member where to follow it, in a short
		// reply of its own (nobody called the bot, so there is no answer
		// to put the link under). A failed filing posts nothing now; the
		// retry posts the link once it goes through.
		$reply_id = 0;
		if ($r['reported'] && $this->issue !== null && $this->issue['url'] !== '' && (int) $q['topic_status'] !== ITEM_LOCKED)
		{
			$this->issue['kind'] = $this->issue['kind'] === 'known' ? 'known' : 'monitor';
			try
			{
				$reply_id = $this->forum->post_reply($this->settings->bot_user_id(), $q,
					ltrim($this->issue_line()) . "\n\n" . $this->language->lang('BEYONDBOT_MONITOR_FOOTER'));
			}
			catch (\Throwable $e)
			{
				$reply_id = 0;
			}
		}
		$this->store->update_job($job_id, ['status' => $r['reported'] ? store::DONE : store::SKIPPED, 'reason' => $r['reported'] ? '' : 'not a bug report', 'reply_post_id' => $reply_id]);
		$this->store->log($log + ['outcome' => $r['reported'] ? 'report' : 'no_report', 'reply_post_id' => $reply_id,
			'detail' => $r['reported'] ? $r['said'] . $this->issue_detail() . ($reply_id ? '; the link was posted in the topic' : '') : 'read; not a bug report']);
		$this->issue = null;
		return $r['reported'] ? 'reported' : 'skipped';
	}

	/** How the last call ended, for the log: "end_turn; thinking,text; 1520 chars", plus "after a retry". */
	protected static function ending(array $r): string
	{
		return (string) ($r['stop_reason'] ?? '') . '; ' . ($r['blocks'] ?? '') . '; ' . mb_strlen((string) ($r['text'] ?? '')) . ' chars'
			. (!empty($r['recovered']) ? '; after a retry' : '');
	}

	/**
	 * Tokens and cost of a list of calls (responder's {model, usage}),
	 * each priced on the model that answered it.
	 */
	protected function usage_log(array $calls, float $started): array
	{
		$row = ['model' => '', 'input_tokens' => 0, 'output_tokens' => 0, 'cache_write_tokens' => 0, 'cache_read_tokens' => 0, 'cost_micro' => 0];
		foreach ($calls as $call)
		{
			$row['model'] = (string) $call['model'];
			$row['input_tokens'] += (int) ($call['usage']['input'] ?? 0);
			$row['output_tokens'] += (int) ($call['usage']['output'] ?? 0);
			$row['cache_write_tokens'] += (int) ($call['usage']['cache_write'] ?? 0);
			$row['cache_read_tokens'] += (int) ($call['usage']['cache_read'] ?? 0);
			$row['cost_micro'] += pricing::cost_micro($call['model'], $call['usage'], $this->settings->custom_prices());
		}
		$row['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
		return $row;
	}

	/**
	 * $log carries the tokens and cost of the calls that succeeded before
	 * the failure: they are paid for, so every path logs them and the
	 * monthly cap counts them, even when the question will be tried again.
	 */
	protected function failed_call(array $job, array $log, gateway_error $e): string
	{
		$job_id = (int) $job['job_id'];
		$now = $this->now();
		$detail = mb_substr($e->getMessage(), 0, 255);
		if ($e->kind === gateway_error::AUTH)
		{
			// Every job would fail the same way: stop, keep the queue, tell
			// the admin once. The stored error holds the bot (limits and the
			// cron task check it) until the admin clears it or saves a new key.
			$this->store->update_job($job_id, ['next_try' => $now + 3600, 'reason' => 'API key or model refused']);
			$this->store->log($log + ['outcome' => 'paused', 'detail' => $detail]);
			// Written every time, so the retry clock and the refused key's
			// tag are fresh; the critical log only hears of a new message.
			$is_new = (string) $this->settings->get('last_error') !== $e->getMessage();
			$this->settings->set_error($e->getMessage(), $now);
			if ($is_new)
			{
				$this->log?->add('critical', $this->settings->bot_user_id(), '127.0.0.1', 'LOG_BEYONDBOT_API_ERROR', false, [$e->getMessage()]);
			}
			return 'paused';
		}
		$attempts = (int) $job['attempts'] + 1;
		if ($e->kind === gateway_error::RETRY && $attempts < self::MAX_ATTEMPTS)
		{
			$this->store->update_job($job_id, ['attempts' => $attempts, 'next_try' => $now + 60 * (2 ** $attempts), 'reason' => $detail]);
			$this->store->log($log + ['outcome' => 'retry', 'detail' => $detail]);
			return 'retry';
		}
		$this->store->update_job($job_id, ['attempts' => $attempts, 'status' => store::FAILED, 'reason' => $detail]);
		$this->store->log($log + ['outcome' => 'failed', 'detail' => $e->getMessage()]);
		return 'failed';
	}

	/**
	 * A short quote of the question, so readers see what the bot answers
	 * once the topic has moved on. When the question is still the last post,
	 * the reply sits right under it and a quote would only repeat it.
	 */
	protected function quote(array $q): string
	{
		if (!$this->forum->has_later_posts((int) $q['topic_id'], (int) $q['post_id']))
		{
			return '';
		}
		$words = trim(preg_replace('/\s+/u', ' ', (string) $q['own_words']) ?? '');
		if (mb_strlen($words) > 300)
		{
			$words = mb_substr($words, 0, 300) . '...';
		}
		$words = str_replace(['[', ']'], ['(', ')'], $words);
		$name = str_replace(['"', ']'], ['', ''], (string) $q['username']);
		return '[quote="' . $name . '" post_id=' . (int) $q['post_id'] . ' time=' . (int) $q['post_time'] . ' user_id=' . (int) $q['poster_id'] . ']'
			. $words . "[/quote]\n";
	}

	public static function visibility(int $v): string
	{
		switch ($v)
		{
			case 1:
				return 'approved';
			case 2:
				return 'deleted';
			default:
				return 'unapproved';
		}
	}
}

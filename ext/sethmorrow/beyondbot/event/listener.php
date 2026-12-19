<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\event;

use sethmorrow\beyondbot\core\mention;
use sethmorrow\beyondbot\core\settings;
use sethmorrow\beyondbot\core\reports;
use sethmorrow\beyondbot\core\store;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Notices "@Beyond Bot" (or "@Bug Bot", while reports are filed on
 * GitHub) in a new or edited post and queues it, and (with
 * bug reports on) queues each new topic in a report-capture forum.
 *
 * Cheap on purpose: no network, no Claude, one SELECT and at most one
 * INSERT, and only for posts in the allowed forums. Everything else
 * (approval, limits, the asker's standing) is checked by the worker,
 * from the database, when the job runs.
 */
class listener implements EventSubscriberInterface
{
	protected settings $settings;
	protected store $store;
	protected $utils;
	protected \phpbb\user $user;
	protected ?reports $reports;

	public function __construct(settings $settings, store $store, $text_formatter_utils, \phpbb\user $user, ?reports $reports = null)
	{
		$this->reports = $reports;
		$this->settings = $settings;
		$this->store = $store;
		$this->utils = $text_formatter_utils;
		$this->user = $user;
	}

	public static function getSubscribedEvents()
	{
		return [
			'core.submit_post_end' => 'post_submitted',
		];
	}

	public function post_submitted($event): void
	{
		if (!$this->settings->enabled())
		{
			return;
		}
		$data = $event['data'];
		$forum_id = (int) ($data['forum_id'] ?? 0);
		$answers_here = in_array($forum_id, $this->settings->forum_ids(), true);
		// A new topic (not a reply or an edit) in a forum ticked for bug
		// report capture is read once for a report, mention or not.
		$watched_here = $this->settings->reports_enabled()
			&& in_array($forum_id, $this->settings->report_forum_ids(), true);
		$capture_here = $watched_here && ($event['mode'] ?? '') === 'post';
		if (!$answers_here && !$watched_here)
		{
			return;
		}
		$poster = (int) ($data['poster_id'] ?? 0) ?: (int) ($this->user->data['user_id'] ?? 0);
		if ($poster === $this->settings->bot_user_id() || (int) ($this->user->data['user_id'] ?? 0) === $this->settings->bot_user_id())
		{
			return;
		}
		$xml = (string) ($data['message'] ?? '');
		if ($xml === '' || !str_starts_with(ltrim($xml), '<'))
		{
			return;
		}
		// A mention gets an answer (which can also save a report), so it
		// wins; the post's queue row is unique either way. While reports
		// are filed on GitHub, the bot also answers to its bug-report name
		// ("@Bug Bot"), and that answer leans to recording a report.
		if ($answers_here)
		{
			$words = mention::own_words($this->utils, $xml);
			$kind = null;
			if (mention::mentions($words, $this->settings->bot_name()))
			{
				$kind = store::KIND_ANSWER;
			}
			// issues_on() reads the token: only asked once the name is there.
			if ($this->settings->bug_name() !== '' && mention::mentions($words, $this->settings->bug_name()) && $this->settings->issues_on())
			{
				$kind = store::KIND_BUG;
			}
			if ($kind !== null)
			{
				$this->store->enqueue((int) $data['post_id'], (int) $data['topic_id'], $forum_id, $poster, time(), $kind);
				return;
			}
		}
		// A reply by the member whose bug the bot filed on GitHub, not
		// calling the bot: read later for details to add to the issue
		// (the steps or version the bot asked for). In the forums the bot
		// answers in and the ones it watches for bugs (where it may have
		// filed a topic nobody tagged it in). The switch is a config
		// value, so with filing off this costs nothing; with it on, one
		// indexed SELECT.
		if ($this->reports && in_array($event['mode'] ?? '', ['reply', 'quote'], true)
			&& (bool) $this->settings->get('issues_auto')
			&& $this->reports->followup_target((int) $data['topic_id'], $poster, time()) !== null)
		{
			$this->store->enqueue((int) $data['post_id'], (int) $data['topic_id'], $forum_id, $poster, time(), store::KIND_FOLLOWUP);
			return;
		}
		if ($capture_here)
		{
			$this->store->enqueue((int) $data['post_id'], (int) $data['topic_id'], $forum_id, $poster, time(), store::KIND_REPORT);
		}
	}
}

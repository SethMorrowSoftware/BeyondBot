<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\cron\task;

use sethmorrow\beyondbot\core\settings;
use sethmorrow\beyondbot\core\store;
use sethmorrow\beyondbot\core\worker;

/**
 * Answers queued questions.
 *
 * Best run by the server's own cron (php bin/phpbbcli.php cron:run, every
 * minute): a Claude call takes seconds to a minute, too long to hang on a
 * visitor's page view, which is how phpBB's built-in cron runs.
 * A database lock keeps two runs from answering the same question twice.
 *
 * The bot keeps itself working (1.1.2):
 *  - After the API refused the key it pauses, and tries again on its own:
 *    on the first run after a different key is saved, by any route, and
 *    otherwise every settings::ERROR_RETRY_SECONDS (see settings).
 *  - A run that dies (a web server cutting off a long request, a crash)
 *    used to keep phpBB's lock for an hour, so nothing was answered for
 *    that hour. The lock here is phpBB's own format ("time id" in the
 *    config row) but is stamped again before each question and is treated
 *    as abandoned once its stamp is LOCK_STALE_SECONDS old. A fatal error
 *    also releases it on the way out.
 */
class process_queue extends \phpbb\cron\task\base
{
	/** A lock not stamped for this long belongs to a run that died. */
	public const LOCK_STALE_SECONDS = 600;
	public const LOCK = 'beyondbot_queue_lock';

	protected \phpbb\config\config $config;
	protected \phpbb\db\driver\driver_interface $db;
	protected store $store;
	protected worker $worker;
	protected ?settings $settings;

	/** Our lock value while we hold it, or '' */
	protected string $held = '';

	public function __construct(\phpbb\config\config $config, \phpbb\db\driver\driver_interface $db, store $store, worker $worker, ?settings $settings = null)
	{
		$this->config = $config;
		$this->db = $db;
		$this->store = $store;
		$this->worker = $worker;
		$this->settings = $settings ?? null;
	}

	public function is_runnable()
	{
		if (!$this->config['beyondbot_enabled'] || (int) $this->config['beyondbot_user_id'] <= 0)
		{
			return false;
		}
		// Paused after an API error (bad key, no credit, model refused)
		// until the key changes, the retry wait is over, or the admin
		// clears it: see worker::failed_call() and settings::set_error().
		return (string) $this->config['beyondbot_last_error'] === ''
			|| ($this->settings && $this->settings->error_retry_due(time()));
	}

	public function should_run()
	{
		if (time() - (int) $this->config['beyondbot_queue_last_run'] < 50)
		{
			return false;
		}
		// Questions that waited out a pause are not due yet (the pause
		// pushes them an hour on), so a pause that is over counts as work.
		return $this->store->pending_count(time()) > 0
			|| ($this->settings && $this->settings->error_retry_due(time()))
			|| ($this->settings && $this->settings->issue_retry_due(time()));
	}

	public function run()
	{
		if (!$this->acquire())
		{
			return;
		}
		$released = false;
		// A fatal error (a time limit, memory) skips `finally`; this does not.
		register_shutdown_function(function () use (&$released) {
			if (!$released)
			{
				$this->release();
			}
		});
		try
		{
			$this->config->set('beyondbot_queue_last_run', time(), false);
			if ($this->settings && $this->settings->error_retry_due(time()))
			{
				// Try again: a new key, or the same one after the wait. If
				// it is still refused, the first question pauses the bot again.
				$this->settings->clear_error();
				$this->store->wake_waiting();
			}
			$budget = (float) max(20, (int) $this->config['beyondbot_run_budget']);
			// Room for the budget plus one slow call after it, where a time
			// limit applies at all (never adds one where there is none, as
			// on the command line) and the host lets it be raised.
			$limit = (int) ini_get('max_execution_time');
			if ($limit > 0 && $limit < (int) $budget + 300 && function_exists('set_time_limit'))
			{
				@set_time_limit((int) $budget + 300);
			}
			$this->worker->run(max(1, (int) $this->config['beyondbot_batch']), $budget, function () {
				$this->stamp();
			});
		}
		finally
		{
			$released = true;
			$this->release();
		}
	}

	/**
	 * Take the lock, or take over one whose run died. Same storage and
	 * format as \phpbb\lock\db, so an older version's lock is understood.
	 */
	protected function acquire(): bool
	{
		$current = (string) ($this->config[self::LOCK] ?? '0');
		if ($current !== '' && $current !== '0')
		{
			$stamp = (int) explode(' ', $current)[0];
			if ($stamp + self::LOCK_STALE_SECONDS > time())
			{
				return false;
			}
		}
		$mine = time() . ' ' . unique_id();
		if (!$this->config->set_atomic(self::LOCK, $current, $mine, false))
		{
			return false;   // another run got there first
		}
		$this->held = $mine;
		return true;
	}

	/** Show the lock is still in use (before each question). */
	protected function stamp(): void
	{
		if ($this->held === '')
		{
			return;
		}
		$id = explode(' ', $this->held, 2)[1] ?? unique_id();
		$fresh = time() . ' ' . $id;
		if ($this->config->set_atomic(self::LOCK, $this->held, $fresh, false))
		{
			$this->held = $fresh;
		}
	}

	protected function release(): void
	{
		if ($this->held !== '')
		{
			$this->config->set_atomic(self::LOCK, $this->held, '0', false);
			$this->held = '';
		}
	}
}

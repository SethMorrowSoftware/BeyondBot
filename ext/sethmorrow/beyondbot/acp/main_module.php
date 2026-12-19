<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\acp;

use sethmorrow\beyondbot\core\pricing;
use sethmorrow\beyondbot\core\reports;
use sethmorrow\beyondbot\core\settings;
use sethmorrow\beyondbot\core\store;

/**
 * The admin panel: settings, the bug reports and the answer log.
 *
 * The API key is write-only here: the page shows its last four
 * characters, never the key, and an empty box on save keeps the old one.
 */
class main_module
{
	public $u_action;
	public $tpl_name;
	public $page_title;

	public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

	public function main($id, $mode)
	{
		global $phpbb_container;

		$language = $phpbb_container->get('language');
		$language->add_lang('common', 'sethmorrow/beyondbot');
		$language->add_lang('acp', 'sethmorrow/beyondbot');

		if ($mode === 'log')
		{
			$this->log_page($phpbb_container, $language);
			return;
		}
		if ($mode === 'reports')
		{
			$this->reports_page($phpbb_container, $language);
			return;
		}
		$this->settings_page($phpbb_container, $language);
	}

	protected function settings_page($c, $language)
	{
		global $phpbb_root_path, $phpEx;

		$config = $c->get('config');
		$config_text = $c->get('config_text');
		$request = $c->get('request');
		$template = $c->get('template');
		$user = $c->get('user');
		$phpbb_log = $c->get('log');
		/** @var store $store */
		$store = $c->get('sethmorrow.beyondbot.store');

		$this->tpl_name = '@sethmorrow_beyondbot/acp_beyondbot_settings';
		$this->page_title = $language->lang('ACP_BEYONDBOT_SETTINGS');
		add_form_key('sethmorrow_beyondbot');
		$errors = [];

		if ($request->is_set_post('update_docs') || $request->is_set_post('clear_error') || $request->is_set_post('submit'))
		{
			if (!check_form_key('sethmorrow_beyondbot'))
			{
				trigger_error($language->lang('FORM_INVALID') . adm_back_link($this->u_action), E_USER_WARNING);
			}
		}
		if ($request->is_set_post('update_docs'))
		{
			$config->set('beyondbot_kb_force', 1);
			trigger_error($language->lang('ACP_BEYONDBOT_DOCS_QUEUED') . adm_back_link($this->u_action));
		}
		if ($request->is_set_post('clear_error'))
		{
			$config->set('beyondbot_last_error', '');
			$store->wake_waiting();
			trigger_error($language->lang('ACP_BEYONDBOT_ERROR_CLEARED') . adm_back_link($this->u_action));
		}

		if ($request->is_set_post('submit'))
		{
			$model = $request->variable('beyondbot_model', 'claude-sonnet-5-5');
			if (!isset(pricing::CHOICES[$model]))
			{
				$model = 'claude-sonnet-5-5';
			}
			$custom_model = trim($request->variable('beyondbot_custom_model', ''));
			if ($custom_model !== '' && !preg_match('/^[a-z0-9][a-z0-9._-]{2,63}$/', $custom_model))
			{
				$errors[] = $language->lang('ACP_BEYONDBOT_BAD_MODEL');
			}
			$effort = $request->variable('beyondbot_effort', 'medium');
			if (!in_array($effort, self::EFFORTS, true))
			{
				$effort = 'medium';
			}
			$kb_url = trim($request->variable('beyondbot_kb_url', ''));
			if ($kb_url !== '' && !preg_match('#^https://[^\s]+/manifest\.json$#', $kb_url))
			{
				$errors[] = $language->lang('ACP_BEYONDBOT_BAD_KB_URL');
			}
			$api_base = trim($request->variable('beyondbot_api_base', ''));
			if ($api_base !== '' && !preg_match('#^https?://[^\s]+$#', $api_base))
			{
				$errors[] = $language->lang('ACP_BEYONDBOT_BAD_API_BASE');
			}
			$forum_ids = array_map('intval', $request->variable('beyondbot_forum_ids', [0]));
			$group_ids = array_map('intval', $request->variable('beyondbot_group_ids', [0]));
			$enabled = $request->variable('beyondbot_enabled', 0);
			$report_forum_ids = array_map('intval', $request->variable('beyondbot_report_forum_ids', [0]));
			$report_model = $request->variable('beyondbot_report_model', 'claude-haiku-5-5');
			if (!isset(pricing::CHOICES[$report_model]))
			{
				$report_model = 'claude-haiku-5-5';
			}
			$report_repo = trim($request->variable('beyondbot_report_repo', ''));
			if ($report_repo !== '' && !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $report_repo))
			{
				$errors[] = $language->lang('ACP_BEYONDBOT_BAD_REPO');
			}
			$new_key = trim($request->variable('beyondbot_api_key', '', true));
			$new_token = trim($request->variable('beyondbot_github_token', '', true));
			if ($new_token !== '' && !preg_match('/^[A-Za-z0-9_]{20,255}$/', $new_token))
			{
				$errors[] = $language->lang('ACP_BEYONDBOT_BAD_TOKEN');
			}
			$issue_repos_text = str_replace("\r\n", "\n", trim($request->variable('beyondbot_issue_repos', '', true)));
			foreach (preg_split('/\n/', $issue_repos_text) as $line)
			{
				if (trim($line) !== '' && trim($line)[0] !== '#' && !settings::parse_repos($line))
				{
					$errors[] = $language->lang('ACP_BEYONDBOT_BAD_REPOS');
					break;
				}
			}
			$issue_labels = array_values(array_filter(array_map('trim', explode(',', $request->variable('beyondbot_issue_labels', '', true)))));
			foreach ($issue_labels as $label)
			{
				if (mb_strlen($label) > 50 || preg_match('/[\r\n]/', $label))
				{
					$errors[] = $language->lang('ACP_BEYONDBOT_BAD_LABELS');
					break;
				}
			}
			$bug_name = trim(preg_replace('/\s+/u', ' ', $request->variable('beyondbot_bug_name', '', true)) ?? '');
			if ($bug_name !== '' && !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} _-]{1,39}$/u', $bug_name))
			{
				$errors[] = $language->lang('ACP_BEYONDBOT_BAD_BOT_NAME');
			}
			elseif ($bug_name !== '')
			{
				// A member with that name would have every post that tags them
				// queued as a bug report, and could pass for the bot.
				$taken = $c->get('sethmorrow.beyondbot.forum')->name_taken($bug_name, (int) $config['beyondbot_user_id']);
				if ($taken)
				{
					$errors[] = $language->lang('ACP_BEYONDBOT_BUG_NAME_TAKEN', $bug_name);
				}
			}

			if ($new_key !== '' && !preg_match('/^[A-Za-z0-9_\-]{20,300}$/', $new_key))
			{
				$errors[] = $language->lang('ACP_BEYONDBOT_BAD_KEY');
			}

			if (!$errors)
			{
				$config->set('beyondbot_enabled', $enabled ? 1 : 0);
				$config->set('beyondbot_forum_ids', implode(',', array_filter(array_unique($forum_ids))));
				$config->set('beyondbot_group_ids', implode(',', array_filter(array_unique($group_ids))));
				$config->set('beyondbot_model', $model);
				$config->set('beyondbot_custom_model', $custom_model);
				$config->set('beyondbot_custom_price_in', (string) max(0, (float) $request->variable('beyondbot_custom_price_in', '0')));
				$config->set('beyondbot_custom_price_out', (string) max(0, (float) $request->variable('beyondbot_custom_price_out', '0')));
				$config->set('beyondbot_effort', $effort);
				$config->set('beyondbot_max_tokens', min(64000, max(1024, $request->variable('beyondbot_max_tokens', 8000))));
				$config->set('beyondbot_max_chars', min(60000, max(500, $request->variable('beyondbot_max_chars', 6000))));
				$config->set('beyondbot_min_posts', max(0, $request->variable('beyondbot_min_posts', 5)));
				$config->set('beyondbot_user_daily', max(0, $request->variable('beyondbot_user_daily', 5)));
				$config->set('beyondbot_topic_max', max(0, $request->variable('beyondbot_topic_max', 3)));
				$config->set('beyondbot_board_daily', max(0, $request->variable('beyondbot_board_daily', 100)));
				$config->set('beyondbot_month_cap', (string) max(0, (float) $request->variable('beyondbot_month_cap', '50')));
				$config->set('beyondbot_blocked_topics', implode(',', settings::id_list($request->variable('beyondbot_blocked_topics', ''))));
				$config->set('beyondbot_domains', implode(' ', array_filter(preg_split('/[\s,]+/', strtolower($request->variable('beyondbot_domains', ''))))));
				$config->set('beyondbot_kb_url', $kb_url);
				$config->set('beyondbot_api_base', $api_base);
				$config_text->set('beyondbot_extra', $request->variable('beyondbot_extra', '', true));
				$config->set('beyondbot_reports_enabled', $request->variable('beyondbot_reports_enabled', 0) ? 1 : 0);
				$config->set('beyondbot_reports_daily', max(0, $request->variable('beyondbot_reports_daily', 20)));
				$config->set('beyondbot_report_forum_ids', implode(',', array_filter(array_unique($report_forum_ids))));
				$config->set('beyondbot_report_model', $report_model);
				$config->set('beyondbot_report_repo', $report_repo);
				$config->set('beyondbot_issues_auto', $request->variable('beyondbot_issues_auto', 0) ? 1 : 0);
				$config_text->set('beyondbot_issue_repos', $issue_repos_text);
				$config->set('beyondbot_issue_labels', implode(', ', $issue_labels));
				$config->set('beyondbot_bug_name', $bug_name);
				if ($new_token !== '')
				{
					$config_text->set('beyondbot_github_token', $new_token);
					// A new token is the usual fix for a refused one: what it
					// refused is tried again at the queue's next run.
					$config->set('beyondbot_github_error', '');
					if (isset($config['beyondbot_issue_retry_at']))
					{
						$c->get('sethmorrow.beyondbot.reports')->retry_refused_now(time());
						$config->set('beyondbot_issue_retry_at', $c->get('sethmorrow.beyondbot.reports')->next_retry(time()), false);
					}
				}
				elseif ($request->variable('beyondbot_remove_github_token', 0))
				{
					$config_text->set('beyondbot_github_token', '');
				}
				if ($new_key !== '')
				{
					$config_text->set('beyondbot_api_key', $new_key);
					if ((string) $config['beyondbot_last_error'] !== '')
					{
						// A new key is the usual fix for a refused one.
						$config->set('beyondbot_last_error', '');
						$store->wake_waiting();
					}
				}
				if ($request->variable('beyondbot_remove_key', 0))
				{
					$config_text->set('beyondbot_api_key', '');
				}
				$phpbb_log->add('admin', $user->data['user_id'], $user->ip, 'LOG_BEYONDBOT_SETTINGS');
				trigger_error($language->lang('CONFIG_UPDATED') . adm_back_link($this->u_action));
			}
		}

		$key = trim((string) $config_text->get('beyondbot_api_key'));
		$token = trim((string) $config_text->get('beyondbot_github_token'));
		$forum_ids = settings::id_list((string) $config['beyondbot_forum_ids']);
		$group_ids = settings::id_list((string) $config['beyondbot_group_ids']);

		if (!function_exists('make_forum_select'))
		{
			include $phpbb_root_path . 'includes/functions_admin.' . $phpEx;
		}
		$models = '';
		foreach (pricing::CHOICES as $value => $label)
		{
			$models .= '<option value="' . $value . '"' . ($value === $config['beyondbot_model'] ? ' selected="selected"' : '') . '>' . htmlspecialchars($label) . '</option>';
		}
		$report_model = (string) $config['beyondbot_report_model'] ?: 'claude-haiku-5-5';
		$report_models = '';
		foreach (pricing::CHOICES as $value => $label)
		{
			$report_models .= '<option value="' . $value . '"' . ($value === $report_model ? ' selected="selected"' : '') . '>' . htmlspecialchars($label) . '</option>';
		}
		$report_forum_ids = settings::id_list((string) $config['beyondbot_report_forum_ids']);
		$efforts = '';
		foreach (self::EFFORTS as $e)
		{
			$efforts .= '<option value="' . $e . '"' . ($e === $config['beyondbot_effort'] ? ' selected="selected"' : '') . '>' . $language->lang('ACP_BEYONDBOT_EFFORT_' . strtoupper($e)) . '</option>';
		}

		$now = time();
		$spent = $store->month_spent($now);
		$bot_id = (int) $config['beyondbot_user_id'];
		$template->assign_vars([
			'ERRORS' => $errors ? implode('<br>', $errors) : '',
			'U_ACTION' => $this->u_action,
			'BEYONDBOT_ENABLED' => (bool) $config['beyondbot_enabled'],
			'BEYONDBOT_KEY_SET' => $key !== '',
			'BEYONDBOT_KEY_HINT' => $key !== '' ? '...' . substr($key, -4) : '',
			'S_FORUM_CHECKLIST' => checklist::render('beyondbot_forum_ids', checklist::forum_items(make_forum_select($forum_ids, false, false, true, true, false, true))),
			'S_GROUP_CHECKLIST' => checklist::render('beyondbot_group_ids', $this->group_items($c, $group_ids)),
			'S_MODEL_OPTIONS' => $models,
			'S_REPORT_FORUM_CHECKLIST' => checklist::render('beyondbot_report_forum_ids', checklist::forum_items(make_forum_select($report_forum_ids, false, false, true, true, false, true))),
			'S_REPORT_MODEL_OPTIONS' => $report_models,
			'BEYONDBOT_REPORTS_ENABLED' => (bool) $config['beyondbot_reports_enabled'],
			'BEYONDBOT_REPORTS_DAILY' => (int) $config['beyondbot_reports_daily'],
			'BEYONDBOT_REPORT_REPO' => (string) $config['beyondbot_report_repo'],
			'BEYONDBOT_ISSUES_AUTO' => (bool) $config['beyondbot_issues_auto'],
			'BEYONDBOT_ISSUES_READY' => $c->get('sethmorrow.beyondbot.settings')->issues_on(),
			'BEYONDBOT_TOKEN_SET' => $token !== '',
			'BEYONDBOT_TOKEN_HINT' => $token !== '' ? '...' . substr($token, -4) : '',
			'BEYONDBOT_ISSUE_REPOS' => (string) $config_text->get('beyondbot_issue_repos'),
			'BEYONDBOT_ISSUE_LABELS' => (string) $config['beyondbot_issue_labels'],
			'BEYONDBOT_BUG_NAME' => (string) $config['beyondbot_bug_name'],
			'STATUS_GITHUB_ERROR' => (string) $config['beyondbot_github_error'],
			'S_EFFORT_OPTIONS' => $efforts,
			'BEYONDBOT_CUSTOM_MODEL' => $config['beyondbot_custom_model'],
			'BEYONDBOT_CUSTOM_PRICE_IN' => $config['beyondbot_custom_price_in'],
			'BEYONDBOT_CUSTOM_PRICE_OUT' => $config['beyondbot_custom_price_out'],
			'BEYONDBOT_MAX_TOKENS' => (int) $config['beyondbot_max_tokens'],
			'BEYONDBOT_MAX_CHARS' => (int) $config['beyondbot_max_chars'],
			'BEYONDBOT_MIN_POSTS' => (int) $config['beyondbot_min_posts'],
			'BEYONDBOT_USER_DAILY' => (int) $config['beyondbot_user_daily'],
			'BEYONDBOT_TOPIC_MAX' => (int) $config['beyondbot_topic_max'],
			'BEYONDBOT_BOARD_DAILY' => (int) $config['beyondbot_board_daily'],
			'BEYONDBOT_MONTH_CAP' => $config['beyondbot_month_cap'],
			'BEYONDBOT_BLOCKED_TOPICS' => $config['beyondbot_blocked_topics'],
			'BEYONDBOT_DOMAINS' => $config['beyondbot_domains'],
			'BEYONDBOT_KB_URL' => $config['beyondbot_kb_url'],
			'BEYONDBOT_API_BASE' => $config['beyondbot_api_base'],
			'BEYONDBOT_EXTRA' => (string) $config_text->get('beyondbot_extra'),

			'STATUS_SPENT' => pricing::dollars($spent),
			'STATUS_CAP' => '$' . number_format((float) $config['beyondbot_month_cap'], 2),
			'STATUS_PENDING' => $store->pending_count($now + 86400),
			'STATUS_KB_CHUNKS' => (int) $config['beyondbot_kb_chunks'],
			'STATUS_KB_BUILT' => (string) $config['beyondbot_kb_built'],
			'STATUS_KB_RELEASE' => (string) $config['beyondbot_kb_release'],
			'STATUS_KB_STATE' => (string) (json_decode((string) $config_text->get('beyondbot_kb_state'), true)['phase'] ?? 'idle'),
			'STATUS_LAST_ERROR' => (string) $config['beyondbot_last_error'],
			'STATUS_BOT_NAME' => (string) $config['beyondbot_name'],
			'U_BOT_PROFILE' => $bot_id ? append_sid("{$phpbb_root_path}memberlist.$phpEx", 'mode=viewprofile&amp;u=' . $bot_id) : '',
			'STATUS_CRON_LAST' => (int) $config['beyondbot_queue_last_run'] ? $user->format_date((int) $config['beyondbot_queue_last_run']) : '',
		]);
	}

	protected function group_items($c, array $selected): array
	{
		$db = $c->get('dbal.conn');
		$language = $c->get('language');
		$result = $db->sql_query('SELECT group_id, group_name, group_type FROM ' . GROUPS_TABLE . ' ORDER BY group_type DESC, group_name ASC');
		$items = [];
		while ($row = $db->sql_fetchrow($result))
		{
			if ($row['group_name'] === 'GUESTS' || $row['group_name'] === 'BOTS')
			{
				continue;
			}
			$name = (int) $row['group_type'] === GROUP_SPECIAL ? $language->lang('G_' . $row['group_name']) : $row['group_name'];
			$items[] = [
				'id' => (int) $row['group_id'],
				'label' => htmlspecialchars($name, ENT_COMPAT, 'UTF-8'),
				'checked' => in_array((int) $row['group_id'], $selected, true),
			];
		}
		$db->sql_freeresult($result);
		return $items;
	}

	/**
	 * The saved bug reports. Every field was written by Claude from a
	 * member's post, so the template escapes all of it. Sending one to
	 * GitHub is a link to GitHub's own new-issue form: the admin reads it
	 * there and presses Submit, so the board never holds a GitHub token.
	 */
	protected function reports_page($c, $language)
	{
		global $phpbb_root_path, $phpEx;

		$config = $c->get('config');
		$request = $c->get('request');
		$template = $c->get('template');
		$user = $c->get('user');
		$pagination = $c->get('pagination');
		/** @var reports $reports */
		$reports = $c->get('sethmorrow.beyondbot.reports');

		$this->tpl_name = '@sethmorrow_beyondbot/acp_beyondbot_reports';
		$this->page_title = $language->lang('ACP_BEYONDBOT_REPORTS');
		add_form_key('sethmorrow_beyondbot_reports');

		$status = $request->variable('status', '');
		if ($status !== '' && !in_array($status, reports::STATUSES, true))
		{
			$status = '';
		}
		$back = $this->u_action . ($status !== '' ? '&amp;status=' . $status : '');

		if ($request->is_set_post('delete'))
		{
			// phpBB's confirm box carries its own one-time key, so it is the
			// CSRF check for a delete; the page's form key is not posted back.
			$id = $request->variable('report_id', 0);
			if (!confirm_box(true))
			{
				confirm_box(false, $language->lang('ACP_BEYONDBOT_REPORT_DELETE_CONFIRM'), build_hidden_fields([
					'report_id' => $id,
					'delete' => 1,
					'status' => $status,
				]));
				// Cancelled: show the list again.
			}
			else
			{
				$reports->delete($id);
				trigger_error($language->lang('ACP_BEYONDBOT_REPORT_DELETED') . adm_back_link($back));
			}
		}
		if ($request->is_set_post('save'))
		{
			if (!check_form_key('sethmorrow_beyondbot_reports'))
			{
				trigger_error($language->lang('FORM_INVALID') . adm_back_link($back), E_USER_WARNING);
			}
			$reports->set_status($request->variable('report_id', 0), $request->variable('report_status', 'new'), $request->variable('report_note', '', true), time());
			trigger_error($language->lang('ACP_BEYONDBOT_REPORT_SAVED') . adm_back_link($back));
		}

		$per_page = 25;
		$start = max(0, $request->variable('start', 0));
		$total = $reports->total($status);
		$rows = $reports->list($status, $per_page, $start);
		$names = [];
		$ids = array_unique(array_filter(array_map(static fn ($r) => (int) $r['user_id'], $rows)));
		if ($ids)
		{
			$db = $c->get('dbal.conn');
			$result = $db->sql_query('SELECT user_id, username FROM ' . USERS_TABLE . ' WHERE ' . $db->sql_in_set('user_id', $ids));
			while ($u = $db->sql_fetchrow($result))
			{
				$names[(int) $u['user_id']] = $u['username'];
			}
			$db->sql_freeresult($result);
		}
		$repo = (string) $config['beyondbot_report_repo'];
		$board = generate_board_url();
		foreach ($rows as $r)
		{
			$post_id = (int) $r['post_id'];
			$public = $board . '/viewtopic.' . $phpEx . '?p=' . $post_id . '#p' . $post_id;
			$template->assign_block_vars('report', [
				'ID' => (int) $r['report_id'],
				'TITLE' => (string) $r['title'],
				'COMPONENT' => (string) $r['component'],
				'SUMMARY' => (string) $r['summary'],
				'STEPS' => (string) $r['steps'],
				'EXPECTED' => (string) $r['expected'],
				'ACTUAL' => (string) $r['actual'],
				'PLATFORM' => (string) $r['platform'],
				'VERSION' => (string) $r['version'],
				'NOTE' => (string) $r['note'],
				'STATUS' => (string) $r['status'],
				'SOURCE' => (string) $r['source'],
				'REPORTER' => $names[(int) $r['user_id']] ?? '',
				'CREATED' => $user->format_date((int) $r['created']),
				'UPDATED' => (int) $r['updated'] !== (int) $r['created'] ? $user->format_date((int) $r['updated']) : '',
				'DUP_OF' => (int) $r['dup_of'],
				'U_POST' => $post_id ? append_sid("{$phpbb_root_path}viewtopic.$phpEx", 'p=' . $post_id) . '#p' . $post_id : '',
				'U_GITHUB' => $repo !== '' ? reports::github_url($repo, $r, $public) : '',
				'U_ISSUE' => (string) ($r['issue_url'] ?? ''),
				'ISSUE_REPO' => (string) ($r['issue_repo'] ?? ''),
				'ISSUE_STATE' => (string) ($r['issue_url'] ?? '') === '' ? (string) ($r['issue_state'] ?? '') : '',
				'ISSUE_TRIES' => (int) ($r['issue_tries'] ?? 0),
			]);
			foreach (reports::STATUSES as $s)
			{
				$template->assign_block_vars('report.status', [
					'VALUE' => $s,
					'LABEL' => $language->lang('ACP_BEYONDBOT_REPORT_STATUS_' . strtoupper($s)),
					'SELECTED' => $s === $r['status'],
				]);
			}
		}
		foreach (array_merge([''], reports::STATUSES) as $s)
		{
			$template->assign_block_vars('filter', [
				'VALUE' => $s,
				'LABEL' => $language->lang($s === '' ? 'ACP_BEYONDBOT_REPORT_ALL' : 'ACP_BEYONDBOT_REPORT_STATUS_' . strtoupper($s)),
				'COUNT' => $reports->total($s),
				'U_FILTER' => $this->u_action . ($s !== '' ? '&amp;status=' . $s : ''),
				'ACTIVE' => $s === $status,
			]);
		}
		$pagination->generate_template_pagination($back, 'pagination', 'start', $total, $per_page, $start);
		$template->assign_vars([
			'U_ACTION' => $back,
			'TOTAL' => $total,
			'REPORT_REPO' => $repo,
			'S_REPORTS_ON' => (bool) $config['beyondbot_reports_enabled'],
		]);
	}

	protected function log_page($c, $language)
	{
		global $phpbb_root_path, $phpEx;

		$request = $c->get('request');
		$template = $c->get('template');
		$user = $c->get('user');
		$pagination = $c->get('pagination');
		/** @var store $store */
		$store = $c->get('sethmorrow.beyondbot.store');

		$this->tpl_name = '@sethmorrow_beyondbot/acp_beyondbot_log';
		$this->page_title = $language->lang('ACP_BEYONDBOT_LOG');

		$per_page = 50;
		$start = max(0, $request->variable('start', 0));
		$total = $store->log_total();
		$names = [];
		$rows = $store->recent_log($per_page, $start);
		$ids = array_unique(array_filter(array_map(static fn ($r) => (int) $r['user_id'], $rows)));
		if ($ids)
		{
			$db = $c->get('dbal.conn');
			$result = $db->sql_query('SELECT user_id, username FROM ' . USERS_TABLE . ' WHERE ' . $db->sql_in_set('user_id', $ids));
			while ($u = $db->sql_fetchrow($result))
			{
				$names[(int) $u['user_id']] = $u['username'];
			}
			$db->sql_freeresult($result);
		}
		foreach ($rows as $r)
		{
			$queries = json_decode((string) $r['queries'], true);
			$template->assign_block_vars('log', [
				'TIME' => $user->format_date((int) $r['log_time']),
				'ASKER' => $names[(int) $r['user_id']] ?? '',
				'U_POST' => $r['post_id'] ? append_sid("{$phpbb_root_path}viewtopic.$phpEx", 'p=' . (int) $r['post_id']) . '#p' . (int) $r['post_id'] : '',
				'U_REPLY' => $r['reply_post_id'] ? append_sid("{$phpbb_root_path}viewtopic.$phpEx", 'p=' . (int) $r['reply_post_id']) . '#p' . (int) $r['reply_post_id'] : '',
				'OUTCOME' => $r['outcome'],
				'DETAIL' => $r['detail'],
				'MODEL' => $r['model'],
				'TOKENS' => $r['model'] ? sprintf('%d in, %d cached, %d written to cache, %d out', $r['input_tokens'], $r['cache_read_tokens'], $r['cache_write_tokens'], $r['output_tokens']) : '',
				'COST' => $r['model'] ? pricing::dollars((int) $r['cost_micro']) : '',
				'SECONDS' => $r['duration_ms'] ? number_format($r['duration_ms'] / 1000, 1) : '',
				'QUERIES' => is_array($queries) ? implode(' | ', $queries) : '',
			]);
		}
		$pagination->generate_template_pagination($this->u_action, 'pagination', 'start', $total, $per_page, $start);
		$template->assign_vars([
			'TOTAL' => $total,
			'MONTH_SPENT' => pricing::dollars($store->month_spent(time())),
		]);
	}
}

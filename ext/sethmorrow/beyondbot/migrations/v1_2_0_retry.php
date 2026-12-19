<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\migrations;

/**
 * 1.2.0, second step: filing on GitHub that survives a failure.
 *
 * Where a report's filing stands (issue_state: '' settled, 'pending' sent
 * with no clear answer, 'failed' refused), how many tries it has had and
 * when the last was, so a lost answer is looked up before anything is
 * sent again and a refused filing is tried later; and how many later
 * posts were added to its issue; and when the next retry is due, so the
 * cron task knows to run. Kept apart from v1_2_0 so a board that
 * already ran that one gets these columns too. Nothing existing changes.
 */
class v1_2_0_retry extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return ['\sethmorrow\beyondbot\migrations\v1_2_0'];
	}

	public function effectively_installed()
	{
		return $this->db_tools->sql_column_exists($this->table_prefix . 'beyondbot_reports', 'issue_state');
	}

	public function update_schema()
	{
		return [
			'add_columns' => [
				$this->table_prefix . 'beyondbot_reports' => [
					'issue_state' => ['VCHAR:16', ''],
					'issue_tries' => ['USINT', 0],
					'issue_try_time' => ['TIMESTAMP', 0],
					'followups' => ['USINT', 0],
				],
			],
		];
	}

	public function update_data()
	{
		return [
			['config.add', ['beyondbot_issue_retry_at', 0, true]],
		];
	}

	public function revert_schema()
	{
		return [
			'drop_columns' => [
				$this->table_prefix . 'beyondbot_reports' => ['issue_state', 'issue_tries', 'issue_try_time', 'followups'],
			],
		];
	}
}

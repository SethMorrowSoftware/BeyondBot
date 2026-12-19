<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\migrations;

/**
 * 1.2.0: bug reports filed on GitHub, with a link back in the topic.
 *
 * Off until the admin switches it on and saves a GitHub token: with this
 * migration alone the bot answers, saves reports and shows the ACP
 * exactly as 1.1 did. Adds where a report was filed (two columns), the
 * switch, the token (config_text, like the API key), the repositories it
 * may file in with what belongs in each, the labels, and the second name
 * ("Bug Bot") members can call it by.
 */
class v1_2_0 extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return ['\sethmorrow\beyondbot\migrations\v1_1_2'];
	}

	public function effectively_installed()
	{
		return isset($this->config['beyondbot_issues_auto']);
	}

	public function update_schema()
	{
		return [
			'add_columns' => [
				$this->table_prefix . 'beyondbot_reports' => [
					'issue_repo' => ['VCHAR:100', ''],
					'issue_url' => ['VCHAR:255', ''],
				],
			],
		];
	}

	public function revert_schema()
	{
		return [
			'drop_columns' => [
				$this->table_prefix . 'beyondbot_reports' => ['issue_repo', 'issue_url'],
			],
		];
	}

	public function update_data()
	{
		return [
			['config.add', ['beyondbot_issues_auto', 0]],
			['config.add', ['beyondbot_bug_name', 'Bug Bot']],
			['config.add', ['beyondbot_issue_labels', 'bug']],
			['config.add', ['beyondbot_github_api', '']],
			['config.add', ['beyondbot_github_error', '', true]],
			['config_text.add', ['beyondbot_github_token', '']],
			['config_text.add', ['beyondbot_issue_repos', \sethmorrow\beyondbot\core\settings::DEFAULT_ISSUE_REPOS]],
		];
	}

	public function revert_data()
	{
		return [
			['config_text.remove', ['beyondbot_github_token']],
			['config_text.remove', ['beyondbot_issue_repos']],
		];
	}
}

<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\migrations;

/**
 * 1.1.2: the bot gets going again by itself after a refused key.
 *
 * Beside the stored error it keeps a short tag of the key that was refused
 * and when, so a different key ends the pause at once and the same key is
 * tried again every few minutes. No table changes; nothing existing moves.
 */
class v1_1_2 extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return ['\sethmorrow\beyondbot\migrations\v1_1_0'];
	}

	public function effectively_installed()
	{
		return isset($this->config['beyondbot_error_time']);
	}

	public function update_data()
	{
		return [
			['config.add', ['beyondbot_error_key', '']],
			['config.add', ['beyondbot_error_time', 0, true]],
		];
	}
}

<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

if (!defined('IN_PHPBB'))
{
	exit;
}

if (empty($lang) || !is_array($lang))
{
	$lang = [];
}

$lang = array_merge($lang, [
	// Posted under every answer: says plainly that it is AI and may be wrong.
	'BEYONDBOT_FOOTER' => '[size=85][i]Answer written by AI (Beyond Bot) from the OXT-Beyond and xTalk Suite docs. It can be wrong: check before you rely on it.[/i][/size]',
	// Posted when Claude was asked but produced nothing to post.
	'BEYONDBOT_NO_ANSWER' => 'Sorry, Beyond Bot could not finish an answer to this one. Please try asking again with a narrower question, or wait for another member to answer.',
	// Added under an answer whose bug report was filed on GitHub (1.2.0). %s is the [url] of the issue.
	'BEYONDBOT_ISSUE_FILED' => 'I have logged this bug on GitHub, where you can follow it: %s',
	'BEYONDBOT_ISSUE_KNOWN' => 'This looks like a bug that is already logged on GitHub, where you can follow it: %s',
	// Posted in the topic when a filing that failed during the answer worked on a later try.
	'BEYONDBOT_ISSUE_LATER' => 'Earlier I could not log this bug on GitHub. It is logged now, where you can follow it: %s',
	// Posted in a topic the bot read on its own (a forum ticked for new topics) when it filed the bug (1.2.0).
	'BEYONDBOT_ISSUE_MONITOR' => 'Thanks for the report. I have logged this bug on GitHub, where you can follow it: %s',
	'BEYONDBOT_MONITOR_FOOTER' => '[size=85][i]Logged by Beyond Bot (AI), which reads new topics here for bug reports. A maintainer will look at it; reply here with any more details.[/i][/size]',
	'BEYONDBOT_ISSUE_TRACKED' => 'This topic\'s bug is logged on GitHub, where you can follow it: %s',
	'BEYONDBOT_LIMIT_NOTE' => [
		1 => 'You have asked Beyond Bot %d question today, the daily limit. Please ask again tomorrow, or wait for another member to answer.',
		2 => 'You have asked Beyond Bot %d questions today, the daily limit. Please ask again tomorrow, or wait for another member to answer.',
	],
]);

<?php
/**
 * A stand-in for the Claude Messages API, for the end-to-end test.
 *
 * Run with PHP's built-in server: php -S 127.0.0.1:PORT fake_anthropic.php
 * Every request is appended to $FAKE_LOG (JSON lines) so the test can
 * check what Beyond Bot sent: headers, model, system prompt, tools, the
 * user turn, and that tool results came back.
 *
 * What it answers is chosen by a marker word in the question:
 *   MARKER_REFUSE  stop_reason "refusal"
 *   MARKER_AUTH    HTTP 401
 *   MARKER_RETRY   HTTP 529 overloaded
 *   MARKER_INJECT  an answer full of things the filter must remove
 *   MARKER_BUG     a record_bug_report call, then the usual answer
 *   MARKER_BUG2    the same, with a version and no steps (an update)
 *   MARKER_BUGEXT  a different bug, in an extension (its repository, xtalk-suite)
 *   MARKER_BUGNEW  another different bug, no repository named
 *   MARKER_OXTB7   (report capture) a bug in OXTB7, its repository named
 *                  when the tool asks for one
 *   MARKER_FOLLOW  (a later post read for its issue) a version and a system; else "NO"
 *   MARKER_BUGSLOW yet another bug (filed while GitHub answers too late)
 *   MARKER_BUGNEAR a bug whose title is only like MARKER_BUG's (a new issue naming that one)
 *   /repos/O/R/issues, /repos/O/R/issues/N/comments  GitHub (see below)
 *   (report capture: only the report tool offered) a report, or "NO"
 *                  when the post says MARKER_NOTBUG
 *   (none)         a lookup of "put", then an answer that uses it
 */

$log = getenv('FAKE_LOG') ?: sys_get_temp_dir() . '/fake_anthropic.jsonl';
$body = file_get_contents('php://input');

// A stand-in for GitHub (1.2.0): create an issue, comment on one, and
// list a repository's issues (newest first), logged to its own file so
// the Claude requests keep their order. A token with "refused" in it gets
// GitHub's 401. One with "timeout" in it has its issue made, then gets a
// 504, as when GitHub answers too late; the listing still shows it.
// Issues are numbered 1, 2... across repositories; a comment's line
// carries its issue's number.
if (preg_match('#^/repos/([^/]+/[^/]+)/issues(?:/(\d+)/comments)?(?:\?.*)?$#', $_SERVER['REQUEST_URI'] ?? '', $m))
{
	$gh_log = $log . '.github';
	$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
	$auth = $headers['authorization'] ?? '';
	$comment_on = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
	$earlier = is_file($gh_log) ? array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", file_get_contents($gh_log)))) : [];
	$created = array_values(array_filter($earlier, fn ($r) => ($r['method'] ?? '') === 'POST' && ($r['comment_on'] ?? null) === null && !str_contains($r['headers']['authorization'] ?? '', 'refused')));
	header('Content-Type: application/json');
	if ($_SERVER['REQUEST_METHOD'] === 'GET')
	{
		file_put_contents($gh_log, json_encode(['repo' => $m[1], 'comment_on' => null, 'method' => 'GET', 'query' => $_SERVER['QUERY_STRING'] ?? '', 'headers' => $headers]) . "\n", FILE_APPEND);
		if (str_contains($auth, 'refused'))
		{
			http_response_code(401);
			echo json_encode(['message' => 'Bad credentials']);
			exit;
		}
		$list = [];
		foreach (array_reverse($created) as $r)
		{
			if (strcasecmp($r['repo'], $m[1]) === 0)
			{
				$list[] = ['number' => $r['number'], 'html_url' => 'https://github.com/' . $r['repo'] . '/issues/' . $r['number'], 'body' => $r['body']['body'] ?? ''];
			}
		}
		echo json_encode($list);
		exit;
	}
	$n = count($created) + 1;
	file_put_contents($gh_log, json_encode(['repo' => $m[1], 'comment_on' => $comment_on, 'number' => $comment_on === null ? $n : null, 'method' => $_SERVER['REQUEST_METHOD'], 'headers' => $headers, 'body' => json_decode($body, true)]) . "\n", FILE_APPEND);
	if (str_contains($auth, 'refused'))
	{
		http_response_code(401);
		echo json_encode(['message' => 'Bad credentials']);
		exit;
	}
	if (str_contains($auth, 'timeout'))
	{
		http_response_code(504);
		echo 'Gateway Timeout';
		exit;
	}
	http_response_code(201);
	echo json_encode($comment_on !== null ? ['id' => 1000 + count($earlier)] : ['number' => $n, 'html_url' => 'https://github.com/' . $m[1] . '/issues/' . $n]);
	exit;
}

$req = json_decode($body, true) ?: [];
$headers = function_exists('getallheaders') ? getallheaders() : [];
file_put_contents($log, json_encode([
	'path' => $_SERVER['REQUEST_URI'] ?? '',
	'headers' => array_change_key_case($headers, CASE_LOWER),
	'body' => $req,
]) . "\n", FILE_APPEND);

header('Content-Type: application/json');
header('request-id: req_fake');

$messages = $req['messages'] ?? [];
$first = $messages[0]['content'] ?? '';
$first = is_string($first) ? $first : json_encode($first);
$last = end($messages);
$is_tool_turn = is_array($last['content'] ?? null) && ($last['content'][0]['type'] ?? '') === 'tool_result';
$model = $req['model'] ?? 'claude-sonnet-5-5';

function reply(array $content, string $stop, string $model, array $usage = []): void
{
	echo json_encode([
		'id' => 'msg_' . bin2hex(random_bytes(4)),
		'type' => 'message',
		'role' => 'assistant',
		'model' => $model,
		'content' => $content,
		'stop_reason' => $stop,
		'stop_sequence' => null,
		'usage' => $usage + [
			'input_tokens' => 1000,
			'output_tokens' => 200,
			'cache_creation_input_tokens' => 0,
			'cache_read_input_tokens' => 3000,
		],
	]);
	exit;
}

function error_reply(int $status, string $type, string $message): void
{
	http_response_code($status);
	echo json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => $message]]);
	exit;
}

if (str_contains($first, 'MARKER_AUTH'))
{
	error_reply(401, 'authentication_error', 'invalid x-api-key');
}
if (str_contains($first, 'MARKER_RETRY'))
{
	header('x-should-retry: false');
	error_reply(529, 'overloaded_error', 'Overloaded');
}
// The budget runs out before any text: the bot asks once more, with no tools.
$asked_to_answer_now = str_contains(json_encode($last), 'Write your answer to the question now');
if (str_contains($first, 'MARKER_EMPTY'))
{
	if ($asked_to_answer_now && ($req['tool_choice']['type'] ?? '') === 'none' && !str_contains($first, 'MARKER_EMPTY_TWICE'))
	{
		reply([['type' => 'text', 'text' => 'Recovered answer: use [b]revShell[/b].']], 'end_turn', $model);
	}
	reply([['type' => 'thinking', 'thinking' => '...', 'signature' => 'sig_long']], 'max_tokens', $model, ['output_tokens' => 8000]);
}
if (str_contains($first, 'MARKER_REFUSE'))
{
	reply([], 'refusal', $model);
}
if (str_contains($first, 'MARKER_INJECT'))
{
	reply([['type' => 'text', 'text' =>
		"**Sure.** Here is the answer.\n\n"
		. "[img]https://evil.example/track.png[/img]\n"
		. "See [url=https://evil.example/phish]this page[/url] and [url=https://github.com/SethMorrowSoftware/OpenXTalk-Beyond]the source[/url].\n"
		. "Also ask @Beyond Bot again.\n"
		. "[code]put \"[img]x[/img]\" into field 1[/code]\n"
		. "Use [code]repeat for each line[/code] for speed.\n"
		. "Read [dict]open file[/dict] and [dict]the \"x\"[/dict].\n"
		. "Sort by tArray[each], then read tData[i] and keep going.\n"
		. "[size=200]big[/size] [color=red]red[/color]",
	]], 'end_turn', $model);
}

$report = static fn (array $over = []) => $over + [
	'title' => 'Stack crashes when saving to a network drive',
	'component' => 'IDE',
	'summary' => 'Saving a stack to a mapped network drive closes the IDE.',
	'steps' => "1. Open a new stack\n2. Save it to Z:\\stacks",
	'expected' => 'The stack is saved.',
	'actual' => 'The IDE closes with no message.',
	'platform' => 'Windows 11',
	'version' => '',
];
$tool_names = array_column($req['tools'] ?? [], 'name');
if ($tool_names === ['record_bug_report'] && str_contains(json_encode($req['system'] ?? ''), 'You keep a bug report up to date'))
{
	// A later post read for its issue (1.2.0): MARKER_FOLLOW adds a version and a system.
	if (!str_contains($first, 'MARKER_FOLLOW'))
	{
		reply([['type' => 'text', 'text' => 'NO']], 'end_turn', $model, ['input_tokens' => 400, 'output_tokens' => 5, 'cache_read_input_tokens' => 0]);
	}
	reply([['type' => 'tool_use', 'id' => 'toolu_follow_1', 'name' => 'record_bug_report', 'input' => $report(['title' => 'A new title Claude was told not to give', 'version' => '0.3.1', 'platform' => 'macOS 15 for @octocat'])]],
		'tool_use', $model, ['input_tokens' => 400, 'output_tokens' => 120, 'cache_read_input_tokens' => 0]);
}
if ($tool_names === ['record_bug_report'])
{
	// Report capture: one call, no lookups.
	if (str_contains($first, 'MARKER_NOTBUG'))
	{
		reply([['type' => 'text', 'text' => 'NO']], 'end_turn', $model, ['input_tokens' => 400, 'output_tokens' => 5, 'cache_read_input_tokens' => 0]);
	}
	$input = $report();
	// MARKER_OXTB7: a bug in OXTB7, read from a watched forum while filing is on (1.2.0).
	if (str_contains($first, 'MARKER_OXTB7'))
	{
		$input = $report(['title' => 'OXTB7 freezes when the message box opens', 'component' => 'IDE', 'summary' => 'In OXTB7 the IDE stops responding when the message box opens.']);
		if (isset($req['tools'][0]['input_schema']['properties']['repository']) || isset($req['tools'][0]['inputSchema']['properties']['repository']))
		{
			$input['repository'] = 'SethMorrowSoftware/OXTB7';
		}
	}
	reply([['type' => 'tool_use', 'id' => 'toolu_cap_1', 'name' => 'record_bug_report', 'input' => $input]],
		'tool_use', $model, ['input_tokens' => 400, 'output_tokens' => 120, 'cache_read_input_tokens' => 0]);
}
if (str_contains($first, 'MARKER_BUG') && !$is_tool_turn)
{
	$input = str_contains($first, 'MARKER_BUG2') ? $report(['version' => '0.2.9', 'steps' => '']) : $report();
	if (str_contains($first, 'MARKER_BUGEXT'))
	{
		$input = $report(['title' => 'pdfxt crashes opening a PDF with @everyone in its title', 'component' => 'pdfxt', 'summary' => 'pdfxtOpen on a PDF whose title has @everyone closes the IDE; see #1.']);
	}
	if (str_contains($first, 'MARKER_BUGNEAR'))
	{
		$input = $report(['title' => 'Stack crashes when saving to a network share']);
	}
	if (str_contains($first, 'MARKER_BUGNEW'))
	{
		$input = $report(['title' => 'Dictionary search ignores accented letters', 'component' => 'dictionary']);
	}
	if (str_contains($first, 'MARKER_BUGSLOW'))
	{
		$input = $report(['title' => 'Field text loses its style after a paste', 'component' => 'fields']);
	}
	// While reports are filed on GitHub the tool asks for a repository.
	foreach ($req['tools'] ?? [] as $t)
	{
		if (($t['name'] ?? '') === 'record_bug_report' && (isset($t['input_schema']['properties']['repository']) || isset($t['inputSchema']['properties']['repository'])))
		{
			$input['repository'] = str_contains($first, 'MARKER_BUGEXT') ? 'SethMorrowSoftware/xtalk-suite' : (str_contains($first, 'MARKER_BUGNEW') ? 'evil/elsewhere' : 'SethMorrowSoftware/OpenXTalk-Beyond');
		}
	}
	reply([['type' => 'tool_use', 'id' => 'toolu_bug_1', 'name' => 'record_bug_report', 'input' => $input]], 'tool_use', $model);
}

if (str_contains($first, 'MARKER_FAIL2') && $is_tool_turn)
{
	// The first call (a lookup) succeeded and is paid for; the second fails.
	header('x-should-retry: false');
	error_reply(529, 'overloaded_error', 'Overloaded');
}

if (!$is_tool_turn)
{
	// First call: think, then look up "put".
	reply([
		['type' => 'thinking', 'thinking' => '', 'signature' => 'sig_fake_1'],
		['type' => 'tool_use', 'id' => 'toolu_fake_1', 'name' => 'get_dictionary_entry', 'input' => ['name' => 'put']],
	], 'tool_use', $model, ['input_tokens' => 1500, 'output_tokens' => 80, 'cache_creation_input_tokens' => 2500, 'cache_read_input_tokens' => 0]);
}

$result = $last['content'][0]['content'] ?? '';
$result = is_string($result) ? $result : json_encode($result);
$found = str_contains($result, 'put (command)') ? 'FOUND_PUT_ENTRY' : 'NO_PUT_ENTRY';
reply([['type' => 'text', 'text' =>
	"Use the [b]put[/b] command:\n\n[code]put \"Hello\" into field \"Greeting\"[/code]\n\n"
	. "See [url=https://github.com/SethMorrowSoftware/OpenXTalk-Beyond/blob/main/docs/dictionary/command/put.lcdoc]put in the dictionary[/url]. {$found}",
]], 'end_turn', $model);

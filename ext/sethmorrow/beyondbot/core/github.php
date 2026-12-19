<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\core;

/**
 * Files a bug report as a GitHub issue (1.2.0).
 *
 * The one thing on the board that writes outside it, so it is kept
 * small: one call (create an issue) on one API, with a token the admin
 * made for that alone (a fine-grained token with Issues: read and write
 * on the chosen repositories). Every word in an issue came from Claude
 * reading member posts, so mentions and issue references are defused
 * before it is sent: a post can never make the bot ping a GitHub user or
 * write into another issue's timeline.
 */
class github
{
	public const DEFAULT_API = 'https://api.github.com';
	public const TIMEOUT = 20;

	protected string $token;
	protected string $api;
	/** @var callable(string $method, string $url, array $headers, string $body): array{status:int,body:string} */
	protected $transport;

	public function __construct(string $token, string $api = '', ?callable $transport = null)
	{
		$this->token = trim($token);
		$this->api = rtrim($api !== '' ? $api : self::DEFAULT_API, '/');
		$this->transport = $transport ?? [self::class, 'curl'];
	}

	public static function valid_repo(string $repo): bool
	{
		return (bool) preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) && !str_contains($repo, '..');
	}

	/**
	 * Open an issue.
	 *
	 * @param string[] $labels
	 * @return array{number:int,url:string}
	 * @throws \RuntimeException with a short reason the admin can read
	 */
	public function create_issue(string $repo, string $title, string $body, array $labels = [], string $own_note = ''): array
	{
		$this->check($repo);
		// $own_note is the bot's own words (a link to a possible duplicate),
		// so it is added after defusing: that link is meant to cross-reference.
		$payload = ['title' => self::defuse(mb_substr($title, 0, 250)), 'body' => self::defuse($body) . ($own_note !== '' ? "\n\n" . $own_note : '')];
		$labels = array_values(array_filter(array_map('trim', $labels), static fn ($l) => $l !== ''));
		if ($labels)
		{
			$payload['labels'] = $labels;
		}
		[$status, $data] = $this->send('/repos/' . $repo . '/issues', $payload);
		if ($status === 422 && $labels)
		{
			// A label the repository does not have (or one the token may not
			// set) must not cost the member their issue: file it bare.
			unset($payload['labels']);
			[$status, $data] = $this->send('/repos/' . $repo . '/issues', $payload);
		}
		if ($status === 201 && is_array($data) && isset($data['html_url'], $data['number']))
		{
			$url = (string) $data['html_url'];
			// Only ever a link to an issue page on GitHub: it is posted on the forum.
			if (!preg_match('#^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/\d+$#', $url))
			{
				throw new \RuntimeException('GitHub answered with an unexpected issue address');
			}
			return ['number' => (int) $data['number'], 'url' => $url];
		}
		throw new \RuntimeException(self::reason($status, is_array($data) ? (string) ($data['message'] ?? '') : ''));
	}

	/**
	 * Add a comment to an issue the bot filed: what a later post in the
	 * topic added to the report (1.2.0). Defused like an issue.
	 *
	 * @throws \RuntimeException with a short reason the admin can read
	 */
	public function add_comment(string $repo, int $number, string $body): void
	{
		$this->check($repo);
		if ($number < 1)
		{
			throw new \RuntimeException('not an issue number');
		}
		[$status, $data] = $this->send('/repos/' . $repo . '/issues/' . $number . '/comments', ['body' => self::defuse($body)]);
		if ($status !== 201)
		{
			throw new \RuntimeException(self::reason($status, is_array($data) ? (string) ($data['message'] ?? '') : ''));
		}
	}

	/** Refuse before anything is sent: no token, a bad name, or a token that would cross the network in the clear. */
	protected function check(string $repo): void
	{
		if ($this->token === '')
		{
			throw new \RuntimeException('no GitHub token saved');
		}
		if (!self::valid_repo($repo))
		{
			throw new \RuntimeException('not a repository name: ' . $repo);
		}
		// The API address is not in the ACP, but a token is never sent over
		// plain HTTP except to this machine (the end-to-end test's stand-in).
		if (!str_starts_with($this->api, 'https://') && !preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?(/|$)#', $this->api))
		{
			throw new \RuntimeException('the GitHub API address must start with https://');
		}
	}

	/** @return array{0:int,1:mixed} the HTTP status and the decoded answer */
	protected function send(string $path, array $payload): array
	{
		$json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		$r = ($this->transport)('POST', $this->api . $path, [
			'Accept: application/vnd.github+json',
			'Authorization: Bearer ' . $this->token,
			'X-GitHub-Api-Version: 2022-11-28',
			'User-Agent: BeyondBot',
			'Content-Type: application/json',
		], (string) $json);
		return [(int) ($r['status'] ?? 0), json_decode((string) ($r['body'] ?? ''), true)];
	}

	/** The repository and number of an issue address this class returned, or null. */
	public static function issue_ref(string $url): ?array
	{
		return preg_match('#^https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/issues/(\d+)$#', $url, $m) ? ['repo' => $m[1], 'number' => (int) $m[2]] : null;
	}

	/** What went wrong, in words an admin can act on. Never includes the token. */
	public static function reason(int $status, string $message): string
	{
		$message = mb_substr(trim(preg_replace('/\s+/u', ' ', $message) ?? ''), 0, 120);
		switch (true)
		{
			case $status === 0:
				$why = 'could not reach GitHub';
				break;
			case $status === 401:
				$why = 'GitHub refused the token (expired or revoked?)';
				break;
			case $status === 429 || ($status === 403 && stripos($message, 'rate limit') !== false):
				$why = 'GitHub asked the bot to slow down (rate limit)';
				break;
			case $status === 403:
				$why = 'the token may not open issues there (it needs Issues: read and write on that repository)';
				break;
			case $status === 404:
				$why = 'repository not found, or the token cannot see it';
				break;
			case $status === 410:
				$why = 'issues are switched off on that repository';
				break;
			case $status === 422:
				$why = 'GitHub refused the issue as invalid';
				break;
			default:
				$why = 'GitHub answered HTTP ' . $status;
		}
		return $why . ($message !== '' ? ': ' . $message : '');
	}

	/**
	 * Text from a member post, made inert for GitHub: "@name" would ping
	 * that GitHub user and "#12", "owner/repo#12", "GH-12" or a link to an
	 * issue or pull request would put a backlink in that issue. A
	 * zero-width space keeps the text readable and stops all of them.
	 * The same goes for the HTML spellings of @ and # (GitHub reads
	 * "&#64;name" as "@name"), and for "<!--", which would hide what
	 * follows from people while anything reading the raw issue (a script,
	 * an AI agent) still saw it.
	 */
	public static function defuse(string $text): string
	{
		$text = preg_replace('/&(?:#0*64|#x0*40|commat);?/iu', '@', $text) ?? '';
		$text = preg_replace('/&(?:#0*35|#x0*23|num);?/iu', '#', $text) ?? '';
		$text = preg_replace('/@(?=[A-Za-z0-9_-])/u', "@\u{200B}", $text) ?? '';
		$text = preg_replace('/#(?=\d)/u', "#\u{200B}", $text) ?? '';
		$text = preg_replace('/\b(GH)-(?=\d)/iu', "\$1-\u{200B}", $text) ?? '';
		$text = preg_replace('#\b((?:www\.)?github)\.com(?=/)#iu', "\$1\u{200B}.com", $text) ?? '';
		return str_replace('<!--', "<\u{200B}!--", $text);
	}

	/** The default transport: PHP's curl, which the extension already needs. */
	public static function curl(string $method, string $url, array $headers, string $body): array
	{
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_POSTFIELDS => $body,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
		]);
		$out = curl_exec($ch);
		$status = $out === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return ['status' => $status, 'body' => $out === false ? '' : (string) $out];
	}
}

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
	public function create_issue(string $repo, string $title, string $body, array $labels = []): array
	{
		if ($this->token === '')
		{
			throw new \RuntimeException('no GitHub token saved');
		}
		if (!self::valid_repo($repo))
		{
			throw new \RuntimeException('not a repository name: ' . $repo);
		}
		$payload = ['title' => self::defuse(mb_substr($title, 0, 250)), 'body' => self::defuse($body)];
		$labels = array_values(array_filter(array_map('trim', $labels), static fn ($l) => $l !== ''));
		if ($labels)
		{
			$payload['labels'] = $labels;
		}
		$r = ($this->transport)('POST', $this->api . '/repos/' . $repo . '/issues', [
			'Accept: application/vnd.github+json',
			'Authorization: Bearer ' . $this->token,
			'X-GitHub-Api-Version: 2022-11-28',
			'User-Agent: BeyondBot',
			'Content-Type: application/json',
		], json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

		$status = (int) ($r['status'] ?? 0);
		$data = json_decode((string) ($r['body'] ?? ''), true);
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
				$why = 'GitHub refused the issue (a label that does not exist?)';
				break;
			default:
				$why = 'GitHub answered HTTP ' . $status;
		}
		return $why . ($message !== '' ? ': ' . $message : '');
	}

	/**
	 * Text from a member post, made inert for GitHub: "@name" would ping
	 * that GitHub user and "#12" or "owner/repo#12" would put a backlink
	 * in that issue. A zero-width space after the @ or # keeps the text
	 * readable and stops both.
	 */
	public static function defuse(string $text): string
	{
		$text = preg_replace('/@(?=[A-Za-z0-9_-])/u', "@\u{200B}", $text) ?? '';
		return preg_replace('/#(?=\d)/u', "#\u{200B}", $text) ?? '';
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

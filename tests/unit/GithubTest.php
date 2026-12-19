<?php
use PHPUnit\Framework\TestCase;
use sethmorrow\beyondbot\core\github;
use sethmorrow\beyondbot\core\reports;
use sethmorrow\beyondbot\core\settings;

final class GithubTest extends TestCase
{
	/** A transport that records each request and answers with $status and $body. */
	private static function transport(array &$seen, int $status, $body): callable
	{
		return function (string $method, string $url, array $headers, string $payload) use (&$seen, $status, $body): array {
			$seen[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => json_decode($payload, true)];
			return ['status' => $status, 'body' => is_string($body) ? $body : json_encode($body)];
		};
	}

	public function testCreateIssue(): void
	{
		$seen = [];
		$g = new github('github_pat_secret', 'https://api.example', self::transport($seen, 201, ['number' => 42, 'html_url' => 'https://github.com/o/r/issues/42']));
		$i = $g->create_issue('o/r', 'Crash on save', 'Body', ['bug', ' ', 'forum']);
		$this->assertSame(['number' => 42, 'url' => 'https://github.com/o/r/issues/42'], $i);
		$this->assertSame('POST', $seen[0]['method']);
		$this->assertSame('https://api.example/repos/o/r/issues', $seen[0]['url']);
		$this->assertContains('Authorization: Bearer github_pat_secret', $seen[0]['headers']);
		$this->assertContains('User-Agent: BeyondBot', $seen[0]['headers']);
		$this->assertSame(['title' => 'Crash on save', 'body' => 'Body', 'labels' => ['bug', 'forum']], $seen[0]['body']);
	}

	public function testDefaultApiAndNoLabels(): void
	{
		$seen = [];
		(new github('t', '', self::transport($seen, 201, ['number' => 1, 'html_url' => 'https://github.com/o/r/issues/1'])))->create_issue('o/r', 'T', 'B');
		$this->assertSame('https://api.github.com/repos/o/r/issues', $seen[0]['url']);
		$this->assertArrayNotHasKey('labels', $seen[0]['body']);
	}

	public function testMentionsAndReferencesAreDefused(): void
	{
		$seen = [];
		(new github('t', '', self::transport($seen, 201, ['number' => 1, 'html_url' => 'https://github.com/o/r/issues/1'])))
			->create_issue('o/r', 'Ping @octocat about #12', "cc @someone, see other/repo#3 and https://board/viewtopic.php?p=7#p7, mail x@example.org");
		$body = $seen[0]['body']['body'];
		$this->assertStringNotContainsString('@octocat', $seen[0]['body']['title']);
		$this->assertStringNotContainsString(' #12', $seen[0]['body']['title']);
		$this->assertStringNotContainsString('@someone', $body);
		$this->assertStringNotContainsString('repo#3', $body);
		$this->assertStringContainsString('viewtopic.php?p=7#p7', $body, 'a link to a post stays a working link');
		$this->assertSame("cc @\u{200B}someone", mb_substr($body, 0, 12), 'the words stay readable');
	}

	/** @return list<array{int,string,string}> */
	public static function failures(): array
	{
		return [
			[0, '', 'could not reach GitHub'],
			[401, '{"message":"Bad credentials"}', 'refused the token'],
			[403, '{"message":"Resource not accessible by personal access token"}', 'Issues: read and write'],
			[404, '{"message":"Not Found"}', 'repository not found'],
			[410, '{"message":"Issues are disabled for this repo"}', 'issues are switched off'],
			[422, '{"message":"Validation Failed"}', 'label'],
			[500, 'oops', 'HTTP 500'],
			[201, '{"number":1,"html_url":"https://evil.example/x"}', 'unexpected issue address'],
		];
	}

	/** @dataProvider failures */
	public function testFailuresSayWhyWithoutTheToken(int $status, string $body, string $expect): void
	{
		$seen = [];
		try
		{
			(new github('github_pat_secret', '', self::transport($seen, $status, $body)))->create_issue('o/r', 'T', 'B');
			$this->fail('no exception');
		}
		catch (\RuntimeException $e)
		{
			$this->assertStringContainsString($expect, $e->getMessage());
			$this->assertStringNotContainsString('secret', $e->getMessage());
		}
	}

	public function testRefusesWithoutATokenOrWithABadRepository(): void
	{
		$seen = [];
		foreach ([['', 'o/r'], ['t', 'o/r/../x'], ['t', 'nobody'], ['t', 'a b/c'], ['t', 'o/r?x=1']] as [$token, $repo])
		{
			try
			{
				(new github($token, '', self::transport($seen, 201, [])))->create_issue($repo, 'T', 'B');
				$this->fail("accepted $token $repo");
			}
			catch (\RuntimeException $e)
			{
				$this->assertNotSame('', $e->getMessage());
			}
		}
		$this->assertSame([], $seen, 'nothing is sent');
	}

	public function testParseRepos(): void
	{
		$repos = settings::parse_repos("o/one: the IDE and engine\r\n\n# a comment\nnot a repo line\no/two = extensions,  pdfxt\no/one: again\nx/y");
		$this->assertSame(['o/one' => 'the IDE and engine', 'o/two' => 'extensions, pdfxt', 'x/y' => ''], $repos);
		$this->assertSame([], settings::parse_repos(''));
	}

	public function testDefaultReposParse(): void
	{
		$repos = settings::parse_repos(settings::DEFAULT_ISSUE_REPOS);
		$this->assertSame(['SethMorrowSoftware/OpenXTalk-Beyond', 'SethMorrowSoftware/xtalk-suite', 'SethMorrowSoftware/beyond-experimental', 'SethMorrowSoftware/BeyondBot'], array_keys($repos));
		foreach ($repos as $what)
		{
			$this->assertNotSame('', $what);
		}
	}

	public function testPickRepo(): void
	{
		$repos = ['o/main' => 'a', 'o/ext' => 'b'];
		$this->assertSame('o/ext', reports::pick_repo($repos, 'o/ext'));
		$this->assertSame('o/ext', reports::pick_repo($repos, 'O/EXT'), 'case does not matter; the admin\'s spelling is kept');
		$this->assertSame('o/main', reports::pick_repo($repos, 'evil/repo'), 'a repository not on the list is never used');
		$this->assertSame('o/main', reports::pick_repo($repos, null));
		$this->assertSame('o/main', reports::pick_repo($repos, ['o/ext']));
		$this->assertSame('', reports::pick_repo([], 'o/ext'));
	}
}

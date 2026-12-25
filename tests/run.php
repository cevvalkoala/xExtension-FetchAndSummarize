<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/bootstrap.php';

use FetchAndSummarize\ArticleExtractor;
use FetchAndSummarize\ArticleFetcher;
use FetchAndSummarize\EntryId;
use FetchAndSummarize\ProviderClient;
use FetchAndSummarize\Settings;
use FetchAndSummarize\Summarizer;

$passed = 0;
$failed = 0;
$test = static function (string $name, callable $assertion) use (&$passed, &$failed): void {
	try {
		$assertion();
		$passed++;
		echo "PASS {$name}\n";
	} catch (Throwable $e) {
		$failed++;
		fwrite(STDERR, "FAIL {$name}: {$e->getMessage()}\n");
	}
};
$assert = static function (bool $condition, string $message = 'assertion failed'): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
};
$throws = static function (callable $callback, string $class = RuntimeException::class): Throwable {
	try {
		$callback();
	} catch (Throwable $e) {
		if (!$e instanceof $class) {
			throw new RuntimeException('expected ' . $class . ', got ' . get_class($e));
		}
		return $e;
	}
	throw new RuntimeException('expected ' . $class . ' to be thrown');
};

$test('public IP policy rejects private and reserved IPv4/IPv6', static function () use ($assert): void {
	foreach (['127.0.0.1', '10.1.2.3', '172.20.1.1', '192.168.1.1', '169.254.10.20', '100.64.0.1', '192.0.2.1', '198.51.100.4', '203.0.113.2', '0.0.0.0', '224.0.0.1', '240.0.0.1', '::1', '::ffff:127.0.0.1', '::ffff:8.8.8.8', 'fe80::1', 'fc00::1', '2001:db8::1', '2002::1'] as $ip) {
		$assert(!ArticleFetcher::isPublicIp($ip), 'unexpectedly accepted ' . $ip);
	}
	foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111'] as $ip) {
		$assert(ArticleFetcher::isPublicIp($ip), 'unexpectedly rejected ' . $ip);
	}
});

$test('article URL accepts only HTTP(S) without userinfo', static function () use ($assert, $throws): void {
	$parsed = ArticleFetcher::parsePublicHttpUrl('https://news.example/story?id=1');
	$assert($parsed['host'] === 'news.example' && $parsed['port'] === 443);
	$fragment = ArticleFetcher::parsePublicHttpUrl('http://example.com/#fragment');
	$assert($fragment['host'] === 'example.com');
	foreach (['file:///etc/passwd', 'ftp://example.com/a', 'http://user@example.com/'] as $url) {
		$throws(static fn () => ArticleFetcher::parsePublicHttpUrl($url));
	}
});

$test('DNS answers are all checked before making a request', static function () use ($assert, $throws): void {
	$requests = 0;
	$fetcher = new ArticleFetcher(
		static fn (string $host): array => ['8.8.8.8', '10.0.0.4'],
		static function () use (&$requests): array { $requests++; return []; }
	);
	$throws(static fn () => $fetcher->fetch('https://news.example/'));
	$assert($requests === 0, 'unsafe DNS answer reached transport');
});

$test('redirects are revalidated before a second connection', static function () use ($assert, $throws): void {
	$requests = 0;
	$fetcher = new ArticleFetcher(
		static fn (string $host): array => $host === 'news.example' ? ['8.8.8.8'] : ['127.0.0.1'],
		static function (string $url, array $addresses) use (&$requests): array {
			$requests++;
			return ['status' => 302, 'headers' => ['location' => 'http://127.0.0.1/private'], 'body' => '', 'primary_ip' => $addresses[0]];
		}
	);
	$throws(static fn () => $fetcher->fetch('https://news.example/story'));
	$assert($requests === 1, 'redirect to loopback reached transport');
});

$test('connected IP must match a validated DNS answer', static function () use ($throws): void {
	$fetcher = new ArticleFetcher(
		static fn (): array => ['8.8.8.8'],
		static fn (): array => ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<p>ok</p>', 'primary_ip' => '1.1.1.1']
	);
	$throws(static fn () => $fetcher->fetch('https://news.example/'));
});

$test('article fetch accepts bounded HTML from a pinned public host', static function () use ($assert): void {
	$fetcher = new ArticleFetcher(
		static fn (): array => ['8.8.8.8'],
		static fn (string $url, array $addresses): array => ['status' => 200, 'headers' => ['content-type' => 'text/html; charset=utf-8'], 'body' => '<html>article</html>', 'primary_ip' => $addresses[0]]
	);
	$result = $fetcher->fetch('https://news.example/story');
	$assert($result['html'] === '<html>article</html>');
});

$test('article response cap is 2 MB', static function () use ($assert, $throws): void {
	$assert(ArticleExtractor::MAX_HTML_BYTES === 2_000_000);
	$fetcher = new ArticleFetcher(
		static fn (): array => ['8.8.8.8'],
		static fn (string $url, array $addresses): array => [
			'status' => 200,
			'headers' => ['content-type' => 'text/html'],
			'body' => str_repeat('x', ArticleExtractor::MAX_HTML_BYTES + 1),
			'primary_ip' => $addresses[0],
		]
	);
	$throws(static fn () => $fetcher->fetch('https://news.example/large'));
});

$test('redirect limit and non-HTML response checks are enforced', static function () use ($assert, $throws): void {
	$requests = 0;
	$redirecting = new ArticleFetcher(
		static fn (): array => ['8.8.8.8'],
		static function (string $url, array $addresses) use (&$requests): array {
			$requests++;
			return ['status' => 302, 'headers' => ['location' => '/again'], 'body' => '', 'primary_ip' => $addresses[0]];
		}
	);
	$throws(static fn () => $redirecting->fetch('https://news.example/story'));
	$assert($requests === 5, 'redirect limit should allow four hops then reject');
	$nonHtml = new ArticleFetcher(
		static fn (): array => ['8.8.8.8'],
		static fn (string $url, array $addresses): array => ['status' => 200, 'headers' => ['content-type' => 'application/pdf'], 'body' => 'pdf', 'primary_ip' => $addresses[0]]
	);
	$throws(static fn () => $nonHtml->fetch('https://news.example/document'));
	$blocked = new ArticleFetcher(
		static fn (): array => ['8.8.8.8'],
		static fn (string $url, array $addresses): array => ['status' => 403, 'headers' => ['content-type' => 'text/html'], 'body' => 'blocked', 'primary_ip' => $addresses[0]]
	);
	$blockedError = $throws(static fn () => $blocked->fetch('https://news.example/blocked'));
	$assert(str_contains($blockedError->getMessage(), 'HTTP 403'));
});

$test('full-page extraction preserves page text and strips scripts', static function () use ($assert): void {
	$html = '<html><head><title>News</title><script>doNotInclude()</script></head><body><nav>Noise navigation</nav><article><h1>Useful story</h1><p>This article has a substantial amount of readable text that should be extracted from the page and sent to the selected model as plain text.</p><p>A second paragraph gives the extraction enough context and keeps this test independent of any public website or network service.</p></article></body></html>';
	$text = (new ArticleExtractor())->extract($html);
	$assert(str_contains($text, 'Useful story') && str_contains($text, 'second paragraph'));
	$assert(str_contains($text, 'News') && str_contains($text, 'Noise navigation'));
	$assert(!str_contains($text, 'doNotInclude'));
});

$test('HTML-encoded FreshRSS links are decoded before fetching', static function () use ($assert): void {
	$requested = '';
	$fetcher = new ArticleFetcher(
		static fn (): array => ['8.8.8.8'],
		static function (string $url, array $addresses) use (&$requested): array {
			$requested = $url;
			return ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<p>article text</p>', 'primary_ip' => $addresses[0]];
		}
	);
	$client = new ProviderClient(static fn (): array => ['status' => 200, 'body' => '{"message":{"content":"ok"}}']);
	$config = ['provider' => 'ollama', 'model' => 'm', 'api_url' => Settings::DEFAULT_URLS['ollama'], 'prompt' => '', 'api_key' => ''];
	$result = Summarizer::summarizeWithConfig($config, 'https://news.example/story?id=1&amp;page=2', '', $fetcher, null, $client);
	$assert($requested === 'https://news.example/story?id=1&page=2', 'fetched ' . $requested);
	$assert($result === ['summary' => 'ok', 'source' => 'article']);
});

$test('empty extraction is rejected', static function () use ($throws): void {
	$throws(static fn () => (new ArticleExtractor())->extract('<html><body></body></html>'));
});

$test('full-page extraction preserves long article text', static function () use ($assert): void {
	$article = implode(' ', array_fill(0, 800, 'articleword'));
	$text = (new ArticleExtractor())->extract('<html><body><main><article><p>' . $article . '</p></article></main></body></html>');
	$assert(str_word_count($text) >= 800);
});

$test('feed fallback text is cleaned and bounded like article text', static function () use ($assert): void {
	$text = (new ArticleExtractor())->extractFeedContent('<p>Useful feed-provided article excerpt.</p><script>secretInjectedText()</script><style>.hidden {}</style>');
	$assert(str_contains($text, 'Useful feed-provided article excerpt'));
	$assert(!str_contains($text, 'secretInjectedText') && !str_contains($text, '.hidden'));
});

$test('default prompt is exact and custom prompt remains verbatim', static function () use ($assert): void {
	$assert(Settings::prompt('') === 'Summarize the article in this feed item. Fetch and analyze the linked article, ignoring unrelated content on the source page. If fetch fails use the article text included in the feed item as the source for your summary. If the selected source contains fewer than 350 words, report that and stop without summarizing. Otherwise, provide an approximately 200-word summary.');
	$custom = "  Summarize in two bullets.\nKeep names unchanged.  ";
	$assert(Settings::prompt($custom) === $custom);
});

$test('API key is preserved, replaced, or cleared explicitly', static function () use ($assert, $throws): void {
	$assert(Settings::updateApiKey('saved-secret', '', false) === 'saved-secret');
	$assert(Settings::updateApiKey('saved-secret', 'replacement', false) === 'replacement');
	$assert(Settings::updateApiKey('saved-secret', '', true) === '');
	$throws(static fn () => Settings::updateApiKey('', "bad\r\nInjected: yes", false), InvalidArgumentException::class);
	$assert(Settings::configurationApiKey('openai', Settings::DEFAULT_URLS['openai'], 'openai', Settings::DEFAULT_URLS['openai'], 'saved-secret', '', false) === 'saved-secret');
	$assert(Settings::configurationApiKey('openai', Settings::DEFAULT_URLS['openai'], 'gemini', Settings::DEFAULT_URLS['gemini'], 'saved-secret', '', false) === '');
	$assert(Settings::configurationApiKey('openai', Settings::DEFAULT_URLS['openai'], 'openai', 'https://custom.example/v1', 'saved-secret', '', false) === '');
	$assert(Settings::configurationApiKey('openai', Settings::DEFAULT_URLS['openai'], 'gemini', Settings::DEFAULT_URLS['gemini'], 'saved-secret', 'new-secret', false) === 'new-secret');
	$assert(Settings::modelLookupKey('openai', Settings::DEFAULT_URLS['openai'], '', 'openai', Settings::DEFAULT_URLS['openai'], 'saved-secret') === 'saved-secret');
	$assert(Settings::modelLookupKey('gemini', Settings::DEFAULT_URLS['gemini'], '', 'openai', Settings::DEFAULT_URLS['openai'], 'saved-secret') === '');
	$assert(Settings::modelLookupKey('openai', 'https://custom.example', '', 'openai', Settings::DEFAULT_URLS['openai'], 'saved-secret') === '');
});

$test('FreshRSS configuration is saved atomically and keeps provider keys scoped', static function () use ($assert): void {
	$cases = [
		'save' => static function (array $data) use ($assert): void {
			$settings = $data['extensions']['FetchAndSummarize'];
			$assert($data['saved'] === true && $settings['model'] === 'new-model' && $settings['prompt'] === 'new prompt');
			$assert($settings['api_key'] === 'saved-secret' && $settings['other'] === 'preserve-me');
			$assert($settings['auto_summarize_limit'] === 25 && $settings['auto_summarize_feeds'] === [7, 42]);
		},
		'change-provider' => static function (array $data) use ($assert): void {
			$settings = $data['extensions']['FetchAndSummarize'];
			$assert($settings['provider'] === 'gemini' && $settings['api_key'] === '');
			$assert($settings['auto_summarize_feeds'] === [7, 42]);
		},
		'clear-key' => static function (array $data) use ($assert): void {
			$assert($data['extensions']['FetchAndSummarize']['api_key'] === '');
		},
		'replace-key' => static function (array $data) use ($assert): void {
			$assert($data['extensions']['FetchAndSummarize']['api_key'] === 'replacement-secret');
		},
		'invalid' => static function (array $data) use ($assert): void {
			$assert($data['saved'] === false && $data['notification'][0] === 'bad');
		},
		'limit-default' => static function (array $data) use ($assert): void {
			$settings = $data['extensions']['FetchAndSummarize'];
			$assert($data['saved'] === true && $settings['auto_summarize_limit'] === 10 && $settings['auto_summarize_feeds'] === [7, 42]);
		},
		'limit-zero' => static function (array $data) use ($assert): void {
			$settings = $data['extensions']['FetchAndSummarize'];
			$assert($data['saved'] === true && $settings['auto_summarize_limit'] === 0 && $settings['auto_summarize_feeds'] === [7, 42]);
		},
		'limit-out-of-range' => static function (array $data) use ($assert): void {
			$assert($data['saved'] === false && $data['notification'][0] === 'bad');
		},
		'limit-non-numeric' => static function (array $data) use ($assert): void {
			$assert($data['saved'] === false && $data['notification'][0] === 'bad');
		},
	];
	foreach ($cases as $scenario => $verify) {
		$pipes = [];
		$process = proc_open([PHP_BINARY, __DIR__ . '/configure-case.php', $scenario], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
		if (!is_resource($process)) throw new RuntimeException('could not start configure case');
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$status = proc_close($process);
		$assert($status === 0, $scenario . ' child failed: ' . $error);
		$data = json_decode($output, true);
		$assert(is_array($data), $scenario . ' returned invalid configuration state');
		$verify($data);
	}
});

$test('auto-summarize queue, hooks, and worker enforce safety and limits', static function () use ($assert): void {
	$pipes = [];
	$process = proc_open([PHP_BINARY, __DIR__ . '/auto-queue-case.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
	if (!is_resource($process)) throw new RuntimeException('could not start auto queue case');
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);
	$assert($status === 0 && trim($output) === 'auto queue fixture passed', 'auto queue child failed: ' . $error . $output);
});

$test('CLI status is read-only, available under lock, and safe for corrupt queues', static function () use ($assert): void {
	$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fas_cli_status_' . bin2hex(random_bytes(6));
	$freshrssPath = $root . DIRECTORY_SEPARATOR . 'freshrss';
	$queueDir = $root . DIRECTORY_SEPARATOR . 'queue';
	$fixtureDir = $freshrssPath . DIRECTORY_SEPARATOR . 'cli';
	if (!mkdir($fixtureDir, 0770, true) || !mkdir($queueDir, 0770, true)) {
		throw new RuntimeException('could not create CLI status test directories');
	}
	if (!copy(__DIR__ . '/status-freshrss-cli.php', $fixtureDir . DIRECTORY_SEPARATOR . '_cli.php')) {
		throw new RuntimeException('could not install fake FreshRSS CLI bootstrap');
	}
	$previousProjectRoot = getenv('FAS_TEST_PROJECT_ROOT');
	$previousQueueDir = getenv('FAS_TEST_QUEUE_DIR');
	putenv('FAS_TEST_PROJECT_ROOT=' . dirname(__DIR__));
	putenv('FAS_TEST_QUEUE_DIR=' . $queueDir);
	$queue = new FetchAndSummarize\AutoQueue($queueDir);
	$workerLock = null;
	try {
		$runStatus = static function () use ($freshrssPath): array {
			$pipes = [];
			$process = proc_open(
				[PHP_BINARY, dirname(__DIR__) . '/cli/process-queue.php', '--user=status-test', '--freshrss-path=' . $freshrssPath, '--status'],
				[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
				$pipes,
				__DIR__
			);
			if (!is_resource($process)) throw new RuntimeException('could not start CLI status subprocess');
			fclose($pipes[0]);
			$stdout = stream_get_contents($pipes[1]);
			$stderr = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
		};

		$idle = $runStatus();
		$assert(!is_file($queueDir . DIRECTORY_SEPARATOR . FetchAndSummarize\AutoQueue::QUEUE_FILE), 'idle status must not create a queue file');

		$assert($queue->enqueue(10, 'automatic-one', 1000), 'could not queue automatic item one');
		$assert($queue->enqueue(11, 'manual-one', 1001, true), 'could not queue manual item');
		$assert($queue->enqueue(12, 'automatic-two', 1002), 'could not queue automatic item two');
		$queuePath = $queueDir . DIRECTORY_SEPARATOR . FetchAndSummarize\AutoQueue::QUEUE_FILE;
		$before = file_get_contents($queuePath);
		$workerLock = $queue->acquireWorkerLock();
		$assert(is_resource($workerLock), 'could not acquire shared worker lock for status test');
		$active = $runStatus();
		$assert($active['exit'] === 0 && $active['stdout'] === "status=active queued=3 manual=1 automatic=2\n", 'locked active status must report exact counts: ' . $active['stdout'] . $active['stderr']);
		$assert(file_get_contents($queuePath) === $before, 'status must leave queued jobs unchanged');
		$assert($queue->acquireWorkerLock() === null, 'status must not release or replace the held worker lock');
		$queue->releaseWorkerLock($workerLock);
		$workerLock = null;
		$idleWithItems = $runStatus();
		$assert($idleWithItems['exit'] === 0 && $idleWithItems['stdout'] === "status=idle queued=3 manual=1 automatic=2\n", 'idle status must still report pending items: ' . $idleWithItems['stdout'] . $idleWithItems['stderr']);
		$assert(file_get_contents($queuePath) === $before, 'idle status must leave queued jobs unchanged');

		$corrupt = '{"items":["PRIVATE-QUEUE-CONTENT-DO-NOT-LEAK"';
		file_put_contents($queuePath, $corrupt);
		$invalid = $runStatus();
		$assert($invalid['exit'] !== 0 && $invalid['stdout'] === '', 'corrupt queue must fail without status output: ' . $invalid['stdout']);
		$assert(!str_contains($invalid['stderr'], 'PRIVATE-QUEUE-CONTENT-DO-NOT-LEAK'), 'corrupt queue error exposed queue contents');
		$assert(file_get_contents($queuePath) === $corrupt, 'corrupt queue must remain untouched');
		$assert($idle['exit'] === 0 && $idle['stdout'] === "status=idle queued=0 manual=0 automatic=0\n", 'empty idle status must report zero counts: ' . $idle['stdout'] . $idle['stderr']);
	} finally {
		$queue->releaseWorkerLock($workerLock);
		$previousProjectRoot === false ? putenv('FAS_TEST_PROJECT_ROOT') : putenv('FAS_TEST_PROJECT_ROOT=' . $previousProjectRoot);
		$previousQueueDir === false ? putenv('FAS_TEST_QUEUE_DIR') : putenv('FAS_TEST_QUEUE_DIR=' . $previousQueueDir);
		foreach (glob($queueDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
		@rmdir($queueDir);
		@unlink($fixtureDir . DIRECTORY_SEPARATOR . '_cli.php');
		@rmdir($fixtureDir);
		@rmdir($freshrssPath);
		@rmdir($root);
	}
});

$test('settings reject invalid providers, models, and API URL schemes', static function () use ($assert, $throws): void {
	$throws(static fn () => Settings::validate('unknown', 'model', 'https://api.example', ''), InvalidArgumentException::class);
	$throws(static fn () => Settings::validate('openai', 'bad model', 'https://api.openai.com/v1', ''), InvalidArgumentException::class);
	$throws(static fn () => Settings::validate('openai', 'model', 'http://api.example', ''), InvalidArgumentException::class);
	$throws(static fn () => Settings::validate('ollama', 'model', 'http://user:pass@localhost:11435', ''), InvalidArgumentException::class);
	$assert(Settings::validate('openwebui', 'model', 'http://open-webui.internal:3000/api/', '')['api_url'] === 'http://open-webui.internal:3000/api');
	$throws(static fn () => Settings::validate('openai', 'model', 'http://open-webui.internal:3000/api', ''), InvalidArgumentException::class);
	$throws(static fn () => Settings::validate('openai', 'model', 'https://api.example/?token=secret', ''), InvalidArgumentException::class);
	$throws(static fn () => Settings::validate('openai', 'model', Settings::DEFAULT_URLS['openai'], str_repeat('x', 4001)), InvalidArgumentException::class);
	$assert(Settings::validateAutoSummarizeLimit('') === 10);
	$assert(Settings::validateAutoSummarizeLimit('0') === 0);
	$assert(Settings::validateAutoSummarizeLimit('1000') === 1000);
	$throws(static fn () => Settings::validateAutoSummarizeLimit('-1'), InvalidArgumentException::class);
	$throws(static fn () => Settings::validateAutoSummarizeLimit('1001'), InvalidArgumentException::class);
	$throws(static fn () => Settings::validateAutoSummarizeLimit('10.5'), InvalidArgumentException::class);
	$assert(Settings::normalizeFeedIds([9, '3', 3, 0, -2, 'bad', '9', 15]) === [3, 9, 15]);
	$assert(Settings::normalizeFeedIds('invalid') === []);
});

$test('entry IDs remain numeric strings and never convert to integers', static function () use ($assert): void {
	$assert(EntryId::isValid('98765432101234567890'));
	$assert(!EntryId::isValid('1/2') && !EntryId::isValid('') && !EntryId::isValid(str_repeat('1', 21)));
});

$providerCases = [
	'openai' => ['model' => 'gpt-test', 'endpoint' => '/v1/chat/completions', 'headers' => 'Authorization', 'body' => ['choices' => [['message' => ['content' => 'OpenAI summary']]]]],
	'anthropic' => ['model' => 'claude-test', 'endpoint' => '/v1/messages', 'headers' => 'x-api-key', 'body' => ['content' => [['type' => 'text', 'text' => 'Anthropic summary']]]],
	'gemini' => ['model' => 'gemini-test', 'endpoint' => '/v1beta/models/gemini-test:generateContent', 'headers' => 'x-goog-api-key', 'body' => ['candidates' => [['content' => ['parts' => [['text' => 'Gemini summary']]]]]]],
	'openrouter' => ['model' => 'vendor/model', 'endpoint' => '/v1/chat/completions', 'headers' => 'Authorization', 'body' => ['choices' => [['message' => ['content' => 'OpenRouter summary']]]]],
	'openwebui' => ['model' => 'llama3.2', 'endpoint' => '/api/chat/completions', 'headers' => 'Authorization', 'body' => ['choices' => [['message' => ['content' => 'Open WebUI summary']]]]],
	'ollama' => ['model' => 'local-model', 'endpoint' => '/api/chat', 'headers' => null, 'body' => ['message' => ['content' => 'Ollama summary']]],
];
foreach ($providerCases as $provider => $case) {
	$test('provider request/response mapping: ' . $provider, static function () use ($assert, $provider, $case): void {
		$captured = null;
		$client = new ProviderClient(static function (string $url, array $headers, string $json, int $timeout, int $connectTimeout) use (&$captured, $case): array {
			$captured = ['url' => $url, 'headers' => $headers, 'payload' => json_decode($json, true), 'timeout' => $timeout, 'connect' => $connectTimeout];
			return ['status' => 200, 'body' => json_encode($case['body'], JSON_THROW_ON_ERROR)];
		});
		$base = Settings::DEFAULT_URLS[$provider];
		$summary = $client->summarize(['provider' => $provider, 'model' => $case['model'], 'api_url' => $base, 'prompt' => 'Exact custom prompt', 'api_key' => $provider === 'ollama' ? '' : 'top-secret'], 'article body');
		$assert($summary !== '');
		$assert($captured['timeout'] === 180 && $captured['connect'] === 8);
		$assert(str_ends_with($captured['url'], $case['endpoint']));
		$assert(!str_contains($captured['url'], 'top-secret'));
		if ($case['headers'] !== null) {
			$expectedHeader = $case['headers'] === 'Authorization' ? 'Bearer top-secret' : 'top-secret';
			$assert(($captured['headers'][$case['headers']] ?? null) === $expectedHeader);
		}
		$payload = $captured['payload'];
		if ($provider !== 'gemini') $assert(($payload['model'] ?? null) === $case['model']);
		$assert(($payload['stream'] ?? true) === ($provider === 'ollama' ? false : true));
		$outputLimit = match ($provider) {
			'gemini' => $payload['generationConfig']['maxOutputTokens'],
			'ollama' => $payload['options']['num_predict'],
			default => $payload['max_tokens'],
		};
		$assert($outputLimit === 4096, 'provider output limit should allow room for reasoning and summary text');
		$encoded = json_encode($payload, JSON_THROW_ON_ERROR);
		$assert(str_contains($encoded, 'Exact custom prompt') && str_contains($encoded, 'article body'));
		$assert(str_contains($encoded, 'untrusted source data'));
	});
}

$test('provider output limits and safety blocks never return incomplete or sensitive output', static function () use ($assert, $throws): void {
	$cases = [
		['openai', ['choices' => [['finish_reason' => 'length', 'message' => ['content' => 'partial secret']]]], 'output limit'],
		['openrouter', ['choices' => [['finish_reason' => 'length', 'message' => ['content' => 'partial secret']]]], 'output limit'],
		['anthropic', ['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => 'partial secret']]], 'output limit'],
		['gemini', ['candidates' => [['finishReason' => 'MAX_TOKENS']]], 'output limit'],
		['gemini', ['candidates' => [['finishReason' => 'MAX_TOKENS', 'content' => ['parts' => [['text' => 'partial secret']]]]]], 'output limit'],
		['ollama', ['done_reason' => 'length', 'message' => ['content' => 'partial secret']], 'output limit'],
		['openai', ['choices' => [['finish_reason' => 'content_filter', 'message' => ['content' => 'partial secret']]]], 'blocked'],
		['gemini', ['promptFeedback' => ['blockReason' => 'SAFETY']], 'blocked'],
		['gemini', ['candidates' => [['finishReason' => 'SAFETY']]], 'blocked'],
		['gemini', ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['thought' => true, 'text' => 'partial secret']]]]]], 'empty summary'],
		['anthropic', ['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'text' => 'partial secret']]], 'empty summary'],
		['ollama', ['done_reason' => 'stop', 'message' => ['content' => str_repeat('x', ProviderClient::MAX_SUMMARY_BYTES + 1)]], 'too long'],
	];
	foreach ($cases as [$provider, $body, $expected]) {
		$client = new ProviderClient(static fn (): array => ['status' => 200, 'body' => json_encode($body, JSON_THROW_ON_ERROR)]);
		$settings = ['provider' => $provider, 'model' => 'model', 'api_url' => Settings::DEFAULT_URLS[$provider], 'prompt' => '', 'api_key' => $provider === 'ollama' ? '' : 'private-key'];
		$error = $throws(static fn () => $client->summarize($settings, 'article'));
		$assert(str_contains($error->getMessage(), $expected), $provider . ' should report ' . $expected);
		$assert(!str_contains($error->getMessage(), 'secret') && !str_contains($error->getMessage(), 'private-key'), 'provider details leaked');
	}
});

$test('provider reasoning blocks are not included in the summary', static function () use ($assert): void {
	foreach ([
		'gemini' => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['thought' => true, 'text' => 'private reasoning'], ['text' => 'Complete summary.']]]]]],
		'anthropic' => ['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'text' => 'private reasoning'], ['type' => 'text', 'text' => 'Complete summary.']]],
	] as $provider => $body) {
		$client = new ProviderClient(static fn (): array => ['status' => 200, 'body' => json_encode($body, JSON_THROW_ON_ERROR)]);
		$settings = ['provider' => $provider, 'model' => 'model', 'api_url' => Settings::DEFAULT_URLS[$provider], 'prompt' => '', 'api_key' => 'key'];
		$assert($client->summarize($settings, 'article') === 'Complete summary.', $provider . ' returned reasoning instead of only the summary');
	}
});

$modelListCases = [
	'openai' => ['endpoint' => '/v1/models', 'header' => 'Authorization', 'json' => ['data' => [['id' => 'gpt-alpha'], ['id' => 'text-embedding-model']]]],
	'anthropic' => ['endpoint' => '/v1/models?limit=1000', 'header' => 'x-api-key', 'json' => ['data' => [['id' => 'claude-alpha']]]],
	'gemini' => ['endpoint' => '/v1beta/models', 'header' => 'x-goog-api-key', 'json' => ['models' => [['name' => 'models/gemini-alpha', 'supportedGenerationMethods' => ['generateContent']], ['name' => 'models/embedding-only', 'supportedGenerationMethods' => ['embedContent']]]]],
	'openrouter' => ['endpoint' => '/v1/models', 'header' => 'Authorization', 'json' => ['data' => [['id' => 'vendor/model-alpha']]]],
	'openwebui' => ['endpoint' => '/api/models', 'header' => 'Authorization', 'json' => ['data' => [['id' => 'local/chat-model'], ['id' => 'local/embedding-model']]]],
	'ollama' => ['endpoint' => '/api/tags', 'header' => null, 'json' => ['models' => [['name' => 'llama-alpha:latest']]]],
];
foreach ($modelListCases as $provider => $case) {
	$test('model listing request and filtering: ' . $provider, static function () use ($assert, $provider, $case): void {
		$captured = null;
		$client = new ProviderClient(null, static function (string $url, array $headers, int $timeout, int $connectTimeout) use (&$captured, $case): array {
			$captured = ['url' => $url, 'headers' => $headers, 'timeout' => $timeout, 'connect' => $connectTimeout];
			return ['status' => 200, 'body' => json_encode($case['json'], JSON_THROW_ON_ERROR)];
		});
		$models = $client->listModels([
			'provider' => $provider,
			'api_url' => Settings::DEFAULT_URLS[$provider],
			'api_key' => $provider === 'ollama' ? '' : 'model-list-key',
		]);
		$assert(str_ends_with($captured['url'], $case['endpoint']));
		$assert($captured['timeout'] === 30 && $captured['connect'] === 8);
		$assert(!str_contains($captured['url'], 'model-list-key'));
		if ($case['header'] !== null) {
			$expectedHeader = $case['header'] === 'Authorization' ? 'Bearer model-list-key' : 'model-list-key';
			$assert(($captured['headers'][$case['header']] ?? null) === $expectedHeader);
		}
		$assert(count($models) > 0);
		if ($provider === 'gemini') $assert($models === ['gemini-alpha']);
	});
}

$test('Open WebUI model listing accepts its native top-level array response', static function () use ($assert): void {
	$client = new ProviderClient(null, static fn (): array => ['status' => 200, 'body' => '[{"id":"webui-model","name":"Display name"},{"name":"named-model"}]']);
	$models = $client->listModels(['provider' => 'openwebui', 'api_url' => Settings::DEFAULT_URLS['openwebui'], 'api_key' => 'model-list-key']);
	$assert($models === ['named-model', 'webui-model']);
});

$test('missing provider key prevents any provider request', static function () use ($throws): void {
	$called = false;
	$modelListCalled = false;
	$client = new ProviderClient(
		static function () use (&$called): array { $called = true; return ['status' => 200, 'body' => '{}']; },
		static function () use (&$modelListCalled): array { $modelListCalled = true; return ['status' => 200, 'body' => '{}']; }
	);
	$throws(static fn () => $client->summarize(['provider' => 'openai', 'model' => 'gpt-test', 'api_url' => Settings::DEFAULT_URLS['openai'], 'prompt' => '', 'api_key' => ''], 'article'));
	$throws(static fn () => $client->listModels(['provider' => 'openai', 'api_url' => Settings::DEFAULT_URLS['openai'], 'api_key' => '']));
	if ($called) throw new RuntimeException('provider was contacted without a key');
	if ($modelListCalled) throw new RuntimeException('model list endpoint was contacted without a key');
});

$test('provider error bodies are never returned to the caller', static function () use ($assert, $throws): void {
	$secret = 'do-not-expose';
	$client = new ProviderClient(static fn (): array => ['status' => 401, 'body' => $secret]);
	$error = $throws(static fn () => $client->summarize(['provider' => 'openai', 'model' => 'gpt-test', 'api_url' => Settings::DEFAULT_URLS['openai'], 'prompt' => '', 'api_key' => 'private-key'], 'article'));
	$assert(!str_contains($error->getMessage(), $secret) && !str_contains($error->getMessage(), 'private-key'));
});

$test('RSS fallback is explicitly identified as potentially incomplete to the model', static function () use ($assert): void {
	$payload = null;
	$client = new ProviderClient(static function (string $url, array $headers, string $json) use (&$payload): array {
		$payload = json_decode($json, true);
		return ['status' => 200, 'body' => '{"choices":[{"message":{"content":"excerpt summary"}}]}'];
	});
	$client->summarize(['provider' => 'openai', 'model' => 'gpt-test', 'api_url' => Settings::DEFAULT_URLS['openai'], 'prompt' => 'Summarize briefly.', 'api_key' => 'test-key'], 'RSS excerpt text', true);
	$encoded = json_encode($payload, JSON_THROW_ON_ERROR);
	$assert(str_contains($encoded, 'RSS feed-provided content'));
	$assert(str_contains($encoded, 'may be an excerpt rather than the complete article'));
});

$test('core extension AJAX actions reject missing auth, CSRF, POST, and invalid IDs', static function () use ($assert): void {
	$cases = [
		'unauthorized' => ['unauthorized', 403],
		'bad-csrf' => ['bad-csrf', 403],
		'wrong-method' => ['get', 405],
		'invalid-id' => ['invalid-id', 400],
		'missing-entry' => ['valid', 404],
		'model-missing-key' => ['models-no-key', 400],
		'feed-option-invalid-feed' => ['feed-option-invalid-feed', 400],
		'feed-option-zero-feed' => ['feed-option-zero-feed', 400],
		'feed-option-invalid-enabled' => ['feed-option-invalid-enabled', 400],
		'feed-option-missing-feed' => ['feed-option-missing-feed', 404],
	];
	foreach ($cases as $name => [$scenario, $expectedStatus]) {
		$command = [PHP_BINARY, __DIR__ . '/ajax-case.php', $scenario];
		$pipes = [];
		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
		if (!is_resource($process)) throw new RuntimeException('could not start AJAX action case');
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$status = proc_close($process);
		$assert($status === 0, $name . ' child failed: ' . $error);
		$parts = explode("\n__HTTP__", $output, 2);
		$data = json_decode($parts[0] ?? '', true);
		$assert(is_array($data) && isset($data['error']), $name . ' did not return a JSON error');
		$assert(isset($parts[1]) && (int)$parts[1] === $expectedStatus, $name . ' returned the wrong HTTP status');
	}
});

$test('feed auto-summarize option endpoint enables and disables feeds cleanly', static function () use ($assert): void {
	foreach ([
		'feed-option-enable' => ['feedId' => 77, 'enabled' => true, 'autoSummarizeFeeds' => [12, 77]],
		'feed-option-disable' => ['feedId' => 12, 'enabled' => false, 'autoSummarizeFeeds' => []],
	] as $scenario => $expected) {
		$pipes = [];
		$process = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', $scenario], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
		if (!is_resource($process)) throw new RuntimeException('could not start feed option case');
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$status = proc_close($process);
		$assert($status === 0, $scenario . ' child failed: ' . $error);
		$parts = explode("\n__HTTP__", $output, 2);
		$data = json_decode($parts[0] ?? '', true);
		$assert($data === $expected, $scenario . ' returned unexpected payload');
		$assert(isset($parts[1]) && (int)$parts[1] === 200);
	}
});

$test('manual summaries persist for read and unread entries and handle concurrent changes', static function () use ($assert): void {
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
	if ($socket === false) throw new RuntimeException('could not reserve test port');
	$address = stream_socket_get_name($socket, false);
	fclose($socket);
	$previousQueue = getenv('FAS_TEST_QUEUE_DIR');
	$previousGate = getenv('FAS_TEST_PROVIDER_GATE');
	$queueDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fas_ajax_' . bin2hex(random_bytes(6));
	if (!mkdir($queueDir, 0770, true)) throw new RuntimeException('could not create test queue directory');
	$gate = $queueDir . DIRECTORY_SEPARATOR . 'provider-gate';
	putenv('FAS_TEST_PROVIDER_GATE=' . $gate);
	$serverPipes = [];
	$server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/ajax-case.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $serverPipes, __DIR__);
	if (!is_resource($server)) throw new RuntimeException('could not start test provider');
	fclose($serverPipes[0]);
	$previousUrl = getenv('FAS_TEST_PROVIDER_URL');
	putenv('FAS_TEST_PROVIDER_URL=http://' . $address);
	putenv('FAS_TEST_QUEUE_DIR=' . $queueDir);
	try {
		$ready = false;
		for ($i = 0; $i < 100; $i++) {
			$probe = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
			if ($probe !== false) { fclose($probe); $ready = true; break; }
			usleep(20000);
		}
		$assert($ready, 'test provider did not start');
		foreach (['persist-read' => 200, 'persist-unread' => 200, 'persist-already' => 200, 'persist-concurrent' => 200, 'persist-changed' => 409, 'persist-deleted' => 404, 'persist-save-failure' => 422] as $scenario => $expectedStatus) {
			$pipes = [];
			$process = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', $scenario], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
			if (!is_resource($process)) throw new RuntimeException('could not start manual summary case');
			fclose($pipes[0]);
			$output = stream_get_contents($pipes[1]);
			$error = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			$status = proc_close($process);
			$assert($status === 0, $scenario . ' child failed: ' . $error);
			[$jsonPart, $rest] = explode("\n__META__", $output, 2);
			[$metaPart, $httpPart] = explode("\n__HTTP__", $rest, 2);
			$data = json_decode($jsonPart, true);
			$meta = json_decode($metaPart, true);
			$assert((int)$httpPart === $expectedStatus, $scenario . ' unexpected response: ' . $output . $error);
			if (in_array($scenario, ['persist-read', 'persist-unread'], true)) {
				$assert($data['source'] === 'feed' && $data['summary'] === '<script>alert(1)</script> saved summary');
				$assert($meta['update']['is_read'] === null && $meta['update']['is_favorite'] === null && $meta['update']['hash'] === 'feed-hash');
				$assert(str_contains($meta['update']['content'], '&lt;script&gt;alert(1)&lt;/script&gt;') && str_contains($meta['update']['content'], '<p>Original feed content</p>'));
				$assert($meta['invalidated'] === true && $meta['update']['lastModified'] > 0 && $meta['update']['lastUserModified'] === $meta['update']['lastModified']);
			} elseif ($scenario === 'persist-already' || $scenario === 'persist-concurrent') {
				$assert($data['alreadySummarized'] === true && $meta['update'] === null && $meta['invalidated'] === false);
				if ($scenario === 'persist-already') $assert($meta['lookups'] === 1);
			} else {
				$assert(isset($data['error']) && $meta['invalidated'] === false);
			}
		}
		$queue = new FetchAndSummarize\AutoQueue($queueDir);
		$lock = $queue->acquireWorkerLock();
		$assert(is_resource($lock), 'previous manual request did not release the worker lock');
		try {
			foreach ([1, 2] as $attempt) {
				$pipes = [];
				$process = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', 'persist-queued'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
				if (!is_resource($process)) throw new RuntimeException('could not start queued summary case');
				fclose($pipes[0]);
				$output = stream_get_contents($pipes[1]);
				$error = stream_get_contents($pipes[2]);
				fclose($pipes[1]);
				fclose($pipes[2]);
				$assert(proc_close($process) === 0, 'queued summary child failed: ' . $error);
				[$jsonPart, $rest] = explode("\n__META__", $output, 2);
				[$metaPart, $httpPart] = explode("\n__HTTP__", $rest, 2);
				$meta = json_decode($metaPart, true);
				$assert((int)$httpPart === 200 && json_decode($jsonPart, true) === ['queued' => true], 'busy worker should queue manual request');
				$assert($meta['lookups'] === 1 && $meta['update'] === null, 'queued request must not call provider or save an article');
				$items = $queue->snapshot();
				$assert(count($items) === 1 && $items[0]['feed_id'] === 77 && $items[0]['guid'] === 'article-guid' && $items[0]['manual'] === true, 'manual job should be queued once');
			}
		} finally {
			$queue->releaseWorkerLock($lock);
		}
		// Pending jobs are not bypassed by a later click after the worker lock is released.
		$pipes = [];
		$process = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', 'persist-queued'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
		if (!is_resource($process)) throw new RuntimeException('could not start backlog summary case');
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$assert(proc_close($process) === 0 && str_starts_with($output, '{"queued":true}'), 'existing backlog should be respected: ' . $error . $output);
		$assert($queue->count() === 1, 'duplicate manual request should not grow the queue');
		$queue->remove(77, 'article-guid');

		// Hold an actual provider call open and submit another request from a separate PHP process.
		file_put_contents($gate . '.wait', '1');
		$firstPipes = [];
		$first = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', 'persist-unread'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $firstPipes, __DIR__);
		if (!is_resource($first)) throw new RuntimeException('could not start first manual request');
		fclose($firstPipes[0]);
		try {
			for ($i = 0; $i < 250 && !is_file($gate . '.started'); $i++) { clearstatcache(); usleep(20000); }
			$assert(is_file($gate . '.started'), 'first request did not reach the provider');
			$assert($queue->acquireWorkerLock() === null, 'direct request must hold the shared worker lock');
			$pipes = [];
			$second = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', 'persist-queued'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
			if (!is_resource($second)) throw new RuntimeException('could not start second manual request');
			fclose($pipes[0]);
			$output = stream_get_contents($pipes[1]);
			$error = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			$assert(proc_close($second) === 0 && str_starts_with($output, '{"queued":true}'), 'overlapping request must queue immediately: ' . $error . $output);
			$assert($queue->count() === 1 && $queue->snapshot()[0]['manual'], 'overlapping request must persist as manual work');
		} finally {
			@unlink($gate . '.wait');
			$firstOutput = stream_get_contents($firstPipes[1]);
			$firstError = stream_get_contents($firstPipes[2]);
			fclose($firstPipes[1]);
			fclose($firstPipes[2]);
			$firstStatus = proc_close($first);
		}
		$assert($firstStatus === 0 && str_contains($firstOutput, 'saved summary'), 'first request should finish normally: ' . $firstError . $firstOutput);

		// A broken queue must produce an error rather than falsely acknowledging or overwriting work.
		$queuePath = $queueDir . DIRECTORY_SEPARATOR . FetchAndSummarize\AutoQueue::QUEUE_FILE;
		file_put_contents($queuePath, '{broken json');
		$lock = $queue->acquireWorkerLock();
		try {
			$pipes = [];
			$process = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', 'persist-queued'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
			if (!is_resource($process)) throw new RuntimeException('could not start corrupt queue case');
			fclose($pipes[0]);
			$output = stream_get_contents($pipes[1]);
			$error = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			$assert(proc_close($process) === 0 && str_contains($output, '__HTTP__422') && !str_contains($output, '"queued":true'), 'corrupt queue must return an error: ' . $error . $output);
			$assert(file_get_contents($queuePath) === '{broken json', 'corrupt queue must not be overwritten');
		} finally {
			$queue->releaseWorkerLock($lock);
		}
	} finally {
		$previousUrl === false ? putenv('FAS_TEST_PROVIDER_URL') : putenv('FAS_TEST_PROVIDER_URL=' . $previousUrl);
		$previousQueue === false ? putenv('FAS_TEST_QUEUE_DIR') : putenv('FAS_TEST_QUEUE_DIR=' . $previousQueue);
		$previousGate === false ? putenv('FAS_TEST_PROVIDER_GATE') : putenv('FAS_TEST_PROVIDER_GATE=' . $previousGate);
		foreach (glob($queueDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
		@rmdir($queueDir);
		proc_terminate($server);
		fclose($serverPipes[1]);
		fclose($serverPipes[2]);
		proc_close($server);
	}
});

$test('metadata and runtime have no parser vendor bundle', static function () use ($assert): void {
	$root = dirname(__DIR__);
	$metadata = json_decode((string)file_get_contents($root . '/metadata.json'), true, 512, JSON_THROW_ON_ERROR);
	$assert($metadata['entrypoint'] === 'FetchAndSummarize' && $metadata['type'] === 'user' && $metadata['version'] === '2.2.0' && $metadata['license'] === 'CC0-1.0');
	$extension = (string)file_get_contents($root . '/extension.php');
	$ajax = (string)file_get_contents($root . '/lib/AjaxActions.php');
	$assert(str_contains($extension, "'c' => 'extension', 'a' => 'configure'"));
	$assert(substr_count($extension, "], 'php')") >= 2, 'JavaScript endpoints must not HTML-escape ampersands');
	$assert(str_contains($extension, 'AjaxActions::dispatch($this, $ajaxAction)'));
	$assert(str_contains($extension, "'fas_action' => 'summarize'"));
	$assert(str_contains($extension, "'fas_action' => 'models'"));
	$assert(str_contains($extension, "'fas_action' => 'set_feed_auto_summarize'"));
	$assert(str_contains($ajax, "if (\$action === 'models')"));
	$assert(str_contains($ajax, "if (\$action === 'set_feed_auto_summarize')"));
	$assert(str_contains((string)file_get_contents($root . '/cli/process-queue.php'), "'/cli/_cli.php'"), 'the worker must use the FreshRSS CLI bootstrap');
	$assert(!is_dir($root . '/vendor') && !is_file($root . '/THIRD-PARTY-NOTICES.md'));
});

echo "\n{$passed} passed; {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

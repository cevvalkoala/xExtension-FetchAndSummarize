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

$test('summaries are cached without cap and removed when entries are read or pruned', static function () use ($assert): void {
	$pipes = [];
	$process = proc_open([PHP_BINARY, __DIR__ . '/cache-case.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
	if (!is_resource($process)) throw new RuntimeException('could not start summary cache case');
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);
	$assert($status === 0, 'summary cache child failed: ' . $error);
	$data = json_decode($output, true);
	$assert(is_array($data) && $data['initialMiss'] === null && $data['configMiss'] === null && $data['sourceMiss'] === null);
	$assert($data['hit'] === ['summary' => 'cached result', 'source' => 'article']);
	$assert($data['feedHit'] === ['summary' => 'feed result', 'source' => 'feed']);
	$assert(count($data['files']) === 1);
	$assert($data['cacheEntryCount'] === 261 && $data['cacheBytes'] > 3_000_000, 'byte cap should be removed');
	$assert($data['countUncappedEntryCount'] === 320, 'entry count cap should be removed');
	$assert($data['keptAfterUnreadHook'] === true && $data['removedAfterReadHook'] === true && $data['otherKeptAfterReadHook'] === true);
	$assert($data['deletedWhenEmpty'] === true, 'empty summaries.json should be deleted');
	$assert($data['pruneDaoFailurePreserved'] === true, 'DAO failures must not wipe cache');
	$assert($data['pruneRemaining'] === ['30'], 'maintenance prune should keep only unread existing entries');
	$assert(!str_contains(json_encode($data['files'], JSON_THROW_ON_ERROR), 'must-not-be-cached'));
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

$test('summary cache clearing is scoped and guarded', static function () use ($assert): void {
	$pipes = [];
	$process = proc_open([PHP_BINARY, __DIR__ . '/configure-case.php', 'test-cache-clear'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
	if (!is_resource($process)) throw new RuntimeException('could not start cache clear case');
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);
	$assert($status === 0 && trim($output) === 'cache clear fixture passed', 'cache clear child failed: ' . $error);
});

$test('settings reject invalid providers, models, and API URL schemes', static function () use ($assert, $throws): void {
	$throws(static fn () => Settings::validate('unknown', 'model', 'https://api.example', ''), InvalidArgumentException::class);
	$throws(static fn () => Settings::validate('openai', 'bad model', 'https://api.openai.com/v1', ''), InvalidArgumentException::class);
	$throws(static fn () => Settings::validate('openai', 'model', 'http://api.example', ''), InvalidArgumentException::class);
	$throws(static fn () => Settings::validate('ollama', 'model', 'http://user:pass@localhost:11435', ''), InvalidArgumentException::class);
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
		if ($case['headers'] !== null) $assert(isset($captured['headers'][$case['headers']]));
		$payload = $captured['payload'];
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
		if ($case['header'] !== null) $assert(isset($captured['headers'][$case['header']]));
		$assert(count($models) > 0);
		if ($provider === 'gemini') $assert($models === ['gemini-alpha']);
	});
}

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
		'model-wrong-method' => ['models-get', 405],
		'model-bad-csrf' => ['models-bad-csrf', 403],
		'model-missing-key' => ['models-no-key', 400],
		'feed-option-wrong-method' => ['feed-option-get', 405],
		'feed-option-bad-csrf' => ['feed-option-bad-csrf', 403],
		'feed-option-invalid-feed' => ['feed-option-invalid-feed', 400],
		'feed-option-zero-feed' => ['feed-option-zero-feed', 400],
		'feed-option-invalid-enabled' => ['feed-option-invalid-enabled', 400],
		'feed-option-missing-feed' => ['feed-option-missing-feed', 404],
		'cache-wrong-method' => ['cache-get', 405],
		'cache-bad-csrf' => ['cache-bad-csrf', 403],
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

$test('read entries bypass and purge summary cache on lookup and summarize', static function () use ($assert): void {
	foreach (['cache-read' => 200, 'summarize-read' => 422] as $scenario => $expectedStatus) {
		$pipes = [];
		$process = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', $scenario], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
		if (!is_resource($process)) throw new RuntimeException('could not start read cache case');
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$status = proc_close($process);
		$assert($status === 0, $scenario . ' child failed: ' . $error);
		[$jsonPart, $rest] = explode("\n__META__", $output, 2);
		[$metaPart, $httpPart] = explode("\n__HTTP__", $rest, 2);
		$meta = json_decode($metaPart, true);
		$assert((int)$httpPart === $expectedStatus, $scenario . ' unexpected HTTP status: ' . $httpPart);
		$assert($meta['removedIds'] === ['12345678901234567890'], $scenario . ' should purge stale cache');
		$assert($meta['cacheReadCalled'] === false && $meta['cacheWriteCalled'] === false, $scenario . ' must not use or persist cache for read entry');
		if ($scenario === 'cache-read') {
			$assert(json_decode($jsonPart, true) === ['cached' => false]);
		}
	}
});

$test('automatic cached-summary lookup never generates on a cache miss', static function () use ($assert): void {
	$pipes = [];
	$process = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', 'cache-valid'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
	if (!is_resource($process)) throw new RuntimeException('could not start cached summary lookup case');
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);
	$assert($status === 0, 'cached summary lookup child failed: ' . $error);
	$parts = explode("\n__HTTP__", $output, 2);
	$data = json_decode($parts[0] ?? '', true);
	$assert($data === ['cached' => false]);
	$assert(isset($parts[1]) && (int)$parts[1] === 200);
});

$test('automatic cache lookup reports a miss without generating a summary', static function () use ($assert): void {
	$pipes = [];
	$process = proc_open([PHP_BINARY, __DIR__ . '/ajax-case.php', 'cache-valid'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
	if (!is_resource($process)) throw new RuntimeException('could not start automatic cache case');
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);
	$assert($status === 0, 'automatic cache child failed: ' . $error);
	$parts = explode("\n__HTTP__", $output, 2);
	$data = json_decode($parts[0] ?? '', true);
	$assert($data === ['cached' => false]);
	$assert(isset($parts[1]) && (int)$parts[1] === 200);
});

$test('metadata and runtime have no parser vendor bundle', static function () use ($assert): void {
	$root = dirname(__DIR__);
	$metadata = json_decode((string)file_get_contents($root . '/metadata.json'), true, 512, JSON_THROW_ON_ERROR);
	$assert($metadata['entrypoint'] === 'FetchAndSummarize' && $metadata['type'] === 'user' && $metadata['version'] === '2.1.0' && $metadata['license'] === 'CC0-1.0');
	$extension = (string)file_get_contents($root . '/extension.php');
	$ajax = (string)file_get_contents($root . '/lib/AjaxActions.php');
	$assert(str_contains($extension, "'c' => 'extension', 'a' => 'configure'"));
	$assert(substr_count($extension, "], 'php')") >= 2, 'JavaScript endpoints must not HTML-escape ampersands');
	$assert(str_contains($extension, 'AjaxActions::dispatch($this, $ajaxAction)'));
	$assert(str_contains($extension, "'fas_action' => 'summarize'"));
	$assert(str_contains($extension, "'fas_action' => 'models'"));
	$assert(str_contains($extension, "'fas_action' => 'set_feed_auto_summarize'"));
	$assert(str_contains($extension, "'fas_action' => 'cached_summary'"));
	$assert(!str_contains($extension, 'unread_ids'));
	$assert(!str_contains($ajax, 'unread_ids'));
	$assert(str_contains($ajax, "if (\$action === 'models')"));
	$assert(str_contains($ajax, "if (\$action === 'set_feed_auto_summarize')"));
	$assert(str_contains((string)file_get_contents($root . '/cli/process-queue.php'), "'/cli/_cli.php'"), 'the worker must use the FreshRSS CLI bootstrap');
	$assert(!is_dir($root . '/vendor') && !is_file($root . '/THIRD-PARTY-NOTICES.md'));
});

echo "\n{$passed} passed; {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

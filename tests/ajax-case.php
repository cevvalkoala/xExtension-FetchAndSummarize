<?php
declare(strict_types=1);

final class FreshRSS_TestUserConfiguration {
	public array $extensions = [
		'FetchAndSummarize' => [
			'provider' => 'openai',
			'model' => 'gpt-4o-mini',
			'api_url' => 'https://api.openai.com/v1',
			'prompt' => '',
			'api_key' => 'secret',
			'auto_summarize_feeds' => [12],
		],
	];
	public bool $saved = false;
	public function _attribute(string $name, mixed $value): void { $this->$name = $value; }
	public function save(): void { $this->saved = true; }
}
final class FreshRSS_Context {
	public static FreshRSS_TestUserConfiguration $conf;
	public static function userConf(): FreshRSS_TestUserConfiguration { return self::$conf; }
}
final class FreshRSS_Auth {
	public static function hasAccess(): bool { return ($GLOBALS['fas_case'] ?? '') !== 'unauthorized'; }
	public static function isCsrfOk(): bool { return !in_array($GLOBALS['fas_case'] ?? '', ['bad-csrf', 'models-bad-csrf', 'feed-option-bad-csrf', 'cache-bad-csrf'], true); }
}
final class Minz_Request {
	public static function isPost(): bool { return !in_array($GLOBALS['fas_case'] ?? '', ['get', 'models-get', 'feed-option-get', 'cache-get'], true); }
	public static function paramString(string $name, bool $plaintext = false): string {
		$case = $GLOBALS['fas_case'] ?? '';
		if ($name === 'id') return $case === 'invalid-id' ? '1/not-an-id' : '12345678901234567890';
		if ($name === 'feed_id') {
			return match ($case) {
				'feed-option-invalid-feed' => 'nope',
				'feed-option-zero-feed' => '0',
				'feed-option-missing-feed' => '999',
				'feed-option-disable' => '12',
				default => '77',
			};
		}
		if ($name === 'enabled') {
			return match ($case) {
				'feed-option-invalid-enabled' => 'yes',
				'feed-option-disable' => '0',
				default => '1',
			};
		}
		if ($name === 'provider') return 'openai';
		if ($name === 'api_url') return 'https://api.openai.com/v1';
		return '';
	}
}
final class FreshRSS_TestEntry {
	public function __construct(private bool $read, private string $link = 'http://127.0.0.1/blocked', private string $content = '<p>body</p>') {}
	public function isRead(): bool { return $this->read; }
	public function link(): string { return $this->link; }
	public function content(bool $raw = false): string { return $this->content; }
}
final class FreshRSS_Factory {
	public static function createEntryDao(): object {
		return new class {
			public function searchById(string $id): ?object {
				$case = $GLOBALS['fas_case'] ?? '';
				if ($case === 'cache-read' || $case === 'summarize-read') {
					return new FreshRSS_TestEntry(true, 'http://127.0.0.1/blocked', '');
				}
				return null;
			}
		};
	}
	public static function createFeedDao(): object {
		return new class {
			public function searchById(int $id): ?object {
				if ($id === 77 || $id === 12) {
					return (object)['id' => $id];
				}
				return null;
			}
		};
	}
}
final class Minz_Log { public static function warning(string $message): void {} }
final class FetchAndSummarizeExtension {
	/** @var list<string> */
	public static array $removedIds = [];
	public static bool $cacheWriteCalled = false;
	public static bool $cacheReadCalled = false;
	public function getName(): string { return 'FetchAndSummarize'; }
	public function getSetting(string $key, string $default = ''): string {
		return match ($key) {
			'provider' => 'openai',
			'model' => 'gpt-4o-mini',
			'api_url' => 'https://api.openai.com/v1',
			'api_key' => ($GLOBALS['fas_case'] ?? '') === 'summarize-read' ? 'test-key' : '',
			default => $default,
		};
	}
	public function getCachedSummary(string $entryId, string $link, string $feedContent, array $settings): ?array {
		self::$cacheReadCalled = true;
		return ['summary' => 'stale summary', 'source' => 'article'];
	}
	public function cacheSummary(string $entryId, string $link, string $feedContent, array $settings, string $summary, string $source): void {
		self::$cacheWriteCalled = true;
	}
	/** @param list<string> $entryIds */
	public function removeCachedSummaries(array $entryIds): void {
		self::$removedIds = array_merge(self::$removedIds, $entryIds);
	}
}

require_once dirname(__DIR__) . '/lib/bootstrap.php';
FreshRSS_Context::$conf = new FreshRSS_TestUserConfiguration();
$GLOBALS['fas_case'] = $argv[1] ?? '';
register_shutdown_function(static function (): void {
	if (in_array($GLOBALS['fas_case'] ?? '', ['cache-read', 'summarize-read'], true)) {
		echo "\n__META__" . json_encode([
			'removedIds' => FetchAndSummarizeExtension::$removedIds,
			'cacheReadCalled' => FetchAndSummarizeExtension::$cacheReadCalled,
			'cacheWriteCalled' => FetchAndSummarizeExtension::$cacheWriteCalled,
		], JSON_THROW_ON_ERROR);
	}
	echo "\n__HTTP__" . http_response_code();
});
$case = $GLOBALS['fas_case'];
$action = str_starts_with($case, 'models-')
	? 'models'
	: (str_starts_with($case, 'feed-option-')
		? 'set_feed_auto_summarize'
		: (str_starts_with($case, 'cache-') ? 'cached_summary' : 'summarize'));
FetchAndSummarize\AjaxActions::dispatch(new FetchAndSummarizeExtension(), $action);

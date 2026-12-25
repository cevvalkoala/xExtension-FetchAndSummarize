<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
	$gate = getenv('FAS_TEST_PROVIDER_GATE');
	if (is_string($gate) && is_file($gate . '.wait')) {
		file_put_contents($gate . '.started', '1');
		$deadline = microtime(true) + 10;
		while (is_file($gate . '.wait') && microtime(true) < $deadline) usleep(20000);
	}
	header('Content-Type: application/json');
	echo json_encode(['message' => ['content' => '<script>alert(1)</script> saved summary'], 'done_reason' => 'stop']);
	return;
}

final class FreshRSS_TestUserConfiguration {
	public array $extensions = [
		'FetchAndSummarize' => [
			'auto_summarize_feeds' => [12],
		],
	];
	public function _attribute(string $name, mixed $value): void { $this->$name = $value; }
	public function save(): void {}
}
final class FreshRSS_Context {
	public static FreshRSS_TestUserConfiguration $conf;
	public static function userConf(): FreshRSS_TestUserConfiguration { return self::$conf; }
}
final class FreshRSS_Auth {
	public static function hasAccess(): bool { return ($GLOBALS['fas_case'] ?? '') !== 'unauthorized'; }
	public static function isCsrfOk(): bool { return ($GLOBALS['fas_case'] ?? '') !== 'bad-csrf'; }
}
final class Minz_Request {
	public static function isPost(): bool { return ($GLOBALS['fas_case'] ?? '') !== 'get'; }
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
	public function __construct(private bool $read, private string $link = 'http://127.0.0.1/blocked', private string $content = '<p>body</p>', private string $hash = 'feed-hash') {}
	public function feedId(): int { return 77; }
	public function guid(): string { return 'article-guid'; }
	public function link(): string { return $this->link; }
	public function content(bool $raw = false): string { return $this->content; }
	public function hash(): string { return $this->hash; }
	public function toArray(): array { return ['content' => $this->content, 'hash' => $this->hash, 'is_read' => $this->read, 'is_favorite' => true]; }
}
final class FreshRSS_Factory {
	public static function createEntryDao(): object {
		return new class {
			public function searchById(string $id): ?object {
				$case = $GLOBALS['fas_case'] ?? '';
				if (str_starts_with($case, 'persist-')) {
					$GLOBALS['fas_lookups']++;
					$second = $GLOBALS['fas_lookups'] > 1;
					if ($second && $case === 'persist-deleted') return null;
					$content = ($case === 'persist-already' || ($second && $case === 'persist-concurrent'))
						? '<div class="fetchandsummarize-summary"><p>Existing</p></div><hr class="fetchandsummarize-separator" /><p>body</p>'
						: '<p>Original feed content</p>';
					return new FreshRSS_TestEntry(in_array($case, ['persist-read', 'persist-queued'], true), 'http://127.0.0.1/blocked', $content, $second && $case === 'persist-changed' ? 'changed-hash' : 'feed-hash');
				}
				return null;
			}
			public function updateEntry(array $values): bool {
				$GLOBALS['fas_update'] = $values;
				return ($GLOBALS['fas_case'] ?? '') !== 'persist-save-failure';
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
function _t(string $key): string { return $key; }
function invalidateHttpCache(): void { $GLOBALS['fas_invalidated'] = true; }
final class FetchAndSummarizeExtension {
	public function getName(): string { return 'FetchAndSummarize'; }
	public function getAutoQueue(): object {
		return new FetchAndSummarize\AutoQueue((string)getenv('FAS_TEST_QUEUE_DIR'));
	}
	public function getSetting(string $key, string $default = ''): string {
		if (str_starts_with($GLOBALS['fas_case'] ?? '', 'persist-')) {
			return match ($key) {
				'provider' => 'ollama',
				'model' => 'test-model',
				'api_url' => (string)getenv('FAS_TEST_PROVIDER_URL'),
				default => $default,
			};
		}
		return match ($key) {
			'provider' => 'openai',
			'model' => 'gpt-4o-mini',
			'api_url' => 'https://api.openai.com/v1',
			'api_key' => '',
			default => $default,
		};
	}
}

require_once dirname(__DIR__) . '/lib/bootstrap.php';
FreshRSS_Context::$conf = new FreshRSS_TestUserConfiguration();
$GLOBALS['fas_case'] = $argv[1] ?? '';
$GLOBALS['fas_lookups'] = 0;
$GLOBALS['fas_update'] = null;
$GLOBALS['fas_invalidated'] = false;
register_shutdown_function(static function (): void {
	if (str_starts_with($GLOBALS['fas_case'] ?? '', 'persist-')) {
		echo "\n__META__" . json_encode([
			'update' => $GLOBALS['fas_update'],
			'lookups' => $GLOBALS['fas_lookups'],
			'invalidated' => $GLOBALS['fas_invalidated'],
		], JSON_THROW_ON_ERROR);
	}
	echo "\n__HTTP__" . http_response_code();
});
$case = $GLOBALS['fas_case'];
$action = str_starts_with($case, 'models-')
	? 'models'
	: (str_starts_with($case, 'feed-option-')
		? 'set_feed_auto_summarize'
		: 'summarize');
FetchAndSummarize\AjaxActions::dispatch(new FetchAndSummarizeExtension(), $action);

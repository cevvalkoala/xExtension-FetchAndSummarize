<?php
declare(strict_types=1);

final class FakeEntry {
	public function __construct(private bool $read) {}
	public function isRead(): bool { return $this->read; }
}

final class FreshRSS_Factory {
	/** @var array<string,?FakeEntry> */
	public static array $entries = [];
	public static bool $throwOnLookup = false;
	public static function createEntryDao(): object {
		return new class {
			public function searchById(string $id): ?FakeEntry {
				if (FreshRSS_Factory::$throwOnLookup) {
					throw new RuntimeException('dao failure');
				}
				return FreshRSS_Factory::$entries[$id] ?? null;
			}
		};
	}
}

final class Minz_Log {
	/** @var list<string> */
	public static array $warnings = [];
	public static function warning(string $message): void { self::$warnings[] = $message; }
}

class Minz_Extension {
	private array $files = [];
	protected function saveFile(string $filename, string $content): void { $this->files[$filename] = $content; }
	protected function removeFile(string $filename): void { unset($this->files[$filename]); }
	public function getFile(string $filename): ?string { return $this->files[$filename] ?? null; }
	public function hasFile(string $filename): bool { return isset($this->files[$filename]); }
	public function storedFiles(): array { return $this->files; }
	protected function getExtensionUserPath(): string { return sys_get_temp_dir(); }
}

require_once dirname(__DIR__) . '/extension.php';
$extension = new FetchAndSummarizeExtension();
$settings = [
	'provider' => 'openai',
	'model' => 'gpt-4o-mini',
	'api_url' => 'https://api.openai.com/v1',
	'prompt' => '',
	'api_key' => 'must-not-be-cached',
];
$link = 'https://news.example/article';
$feedContent = '<p>feed source</p>';
$initialMiss = $extension->getCachedSummary('123', $link, $feedContent, $settings);
$extension->cacheSummary('123', $link, $feedContent, $settings, 'cached result', 'article');
$hit = $extension->getCachedSummary('123', $link, $feedContent, $settings);
$settingsChanged = $settings;
$settingsChanged['model'] = 'another-model';
$configMiss = $extension->getCachedSummary('123', $link, $feedContent, $settingsChanged);
$sourceMiss = $extension->getCachedSummary('123', $link, '<p>updated feed</p>', $settings);
$extension->cacheSummary('123', $link, $feedContent, $settings, 'feed result', 'feed');
$feedHit = $extension->getCachedSummary('123', $link, $feedContent, $settings);

$largeSummary = str_repeat('s', FetchAndSummarize\ProviderClient::MAX_SUMMARY_BYTES);
for ($id = 1000; $id < 1260; $id++) {
	$extension->cacheSummary((string)$id, $link . '/' . $id, $feedContent, $settings, $largeSummary, 'article');
}
$cacheFile = $extension->getFile('summaries.json');
$cacheData = json_decode((string)$cacheFile, true);

$countExtension = new FetchAndSummarizeExtension();
for ($id = 2000; $id < 2320; $id++) {
	$countExtension->cacheSummary((string)$id, $link . '/' . $id, $feedContent, $settings, 'short summary', 'article');
}
$countCache = json_decode((string)$countExtension->getFile('summaries.json'), true);

$readExtension = new FetchAndSummarizeExtension();
$readExtension->cacheSummary('10', $link . '/10', $feedContent, $settings, 's10', 'article');
$readExtension->cacheSummary('20', $link . '/20', $feedContent, $settings, 's20', 'article');
$readExtension->onEntriesRead([10], false);
$keptAfterUnreadHook = $readExtension->getCachedSummary('10', $link . '/10', $feedContent, $settings) !== null;
$readExtension->onEntriesRead([10], true);
$removedAfterReadHook = $readExtension->getCachedSummary('10', $link . '/10', $feedContent, $settings) === null;
$otherKeptAfterReadHook = $readExtension->getCachedSummary('20', $link . '/20', $feedContent, $settings) !== null;
$readExtension->removeCachedSummaries(['20']);
$deletedWhenEmpty = !$readExtension->hasFile('summaries.json');

$pruneExtension = new FetchAndSummarizeExtension();
$pruneExtension->cacheSummary('30', $link . '/30', $feedContent, $settings, 'unread', 'article');
$pruneExtension->cacheSummary('31', $link . '/31', $feedContent, $settings, 'read', 'article');
$pruneExtension->cacheSummary('32', $link . '/32', $feedContent, $settings, 'deleted', 'article');
FreshRSS_Factory::$entries = [
	'30' => new FakeEntry(false),
	'31' => new FakeEntry(true),
	'32' => null,
];
FreshRSS_Factory::$throwOnLookup = true;
$pruneExtension->pruneReadCachedSummaries();
$pruneDaoFailurePreserved = count(json_decode((string)$pruneExtension->getFile('summaries.json'), true)['entries'] ?? []) === 3;
FreshRSS_Factory::$throwOnLookup = false;
$pruneExtension->pruneReadCachedSummaries();
$pruneRemaining = array_column(json_decode((string)$pruneExtension->getFile('summaries.json'), true)['entries'] ?? [], 'id');

echo json_encode([
	'initialMiss' => $initialMiss,
	'hit' => $hit,
	'configMiss' => $configMiss,
	'sourceMiss' => $sourceMiss,
	'feedHit' => $feedHit,
	'cacheEntryCount' => count($cacheData['entries'] ?? []),
	'cacheBytes' => strlen((string)$cacheFile),
	'countUncappedEntryCount' => count($countCache['entries'] ?? []),
	'keptAfterUnreadHook' => $keptAfterUnreadHook,
	'removedAfterReadHook' => $removedAfterReadHook,
	'otherKeptAfterReadHook' => $otherKeptAfterReadHook,
	'deletedWhenEmpty' => $deletedWhenEmpty,
	'pruneDaoFailurePreserved' => $pruneDaoFailurePreserved,
	'pruneRemaining' => $pruneRemaining,
	'files' => $extension->storedFiles(),
], JSON_THROW_ON_ERROR);

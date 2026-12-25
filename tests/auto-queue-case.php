<?php
declare(strict_types=1);

use FetchAndSummarize\AutoQueue;
use FetchAndSummarize\QueueWorker;
use FetchAndSummarize\Summarizer;

final class Minz_Log {
	/** @var list<string> */
	public static array $warnings = [];
	public static function warning(string $message): void { self::$warnings[] = $message; }
}

final class FreshRSS_Feed {
	public function __construct(private int $id) {}
	public function id(): int { return $this->id; }
}

final class FreshRSS_Entry {
	private string $hash = 'feed-hash';
	public function __construct(
		private int $feedId,
		private string $guid,
		private string $link,
		private string $content,
		private bool $read = false,
		private bool $favorite = false,
		private int $lastModified = 100
	) {}
	public function feedId(): int { return $this->feedId; }
	public function guid(): string { return $this->guid; }
	public function link(): string { return $this->link; }
	public function content(bool $raw = false): string { return $this->content; }
	// Like FreshRSS, changing the content through the setter invalidates the stored feed hash.
	public function _content(string $content): void { $this->hash = ''; $this->content = $content; }
	public function hash(): string { return $this->hash === '' ? md5($this->content) : $this->hash; }
	public function isRead(): bool { return $this->read; }
	public function _isRead(bool $read): void { $this->read = $read; }
	public function isFavorite(): bool { return $this->favorite; }
	public function lastModified(): int { return $this->lastModified; }
	/** @return array<string,mixed> */
	public function toArray(): array {
		return [
			'id_feed' => $this->feedId,
			'guid' => $this->guid,
			'link' => $this->link,
			'content' => $this->content,
			'is_read' => $this->read ? 1 : 0,
			'is_favorite' => $this->favorite ? 1 : 0,
			'lastModified' => $this->lastModified,
			'hash' => $this->hash(),
		];
	}
}

final class FreshRSS_TestUserConfiguration {
	public array $extensions = [
		'FetchAndSummarize' => [
			'provider' => 'openai',
			'model' => 'gpt-4o-mini',
			'api_url' => 'https://api.openai.com/v1',
			'prompt' => '',
			'api_key' => 'test-key',
			'auto_summarize_feeds' => [10, 20],
			'auto_summarize_limit' => 2,
		],
	];
}

final class FreshRSS_Context {
	public static FreshRSS_TestUserConfiguration $conf;
	public static function userConf(): FreshRSS_TestUserConfiguration { return self::$conf; }
}

class Minz_Extension {
	public function getName(): string { return 'FetchAndSummarize'; }
	protected function getExtensionUserPath(): string { return $GLOBALS['fas_queue_dir']; }
}

final class FakeEntryDao {
	/** @var array<string,FreshRSS_Entry> */
	public array $entries = [];
	/** @var list<array<string,mixed>> */
	public array $updates = [];
	/** @var callable|null */
	public $onLookup = null;
	public bool $failUpdates = false;

	public function put(FreshRSS_Entry $entry): void {
		$this->entries[$entry->feedId() . "\0" . $entry->guid()] = $entry;
	}

	public function searchByGuid(int $feedId, string $guid): ?FreshRSS_Entry {
		if ($this->onLookup !== null) {
			($this->onLookup)($feedId, $guid);
		}
		return $this->entries[$feedId . "\0" . $guid] ?? null;
	}

	/** @param array<string,mixed> $values */
	public function updateEntry(array $values): bool {
		if ($this->failUpdates) {
			return false;
		}
		$this->updates[] = $values;
		$key = $values['id_feed'] . "\0" . $values['guid'];
		if (!isset($this->entries[$key])) {
			return false;
		}
		$entry = $this->entries[$key];
		$entry->_content((string)$values['content']);
		return true;
	}
}

$check = static function (bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
};

$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fas_autoq_' . bin2hex(random_bytes(6));
mkdir($tempDir, 0770, true);
register_shutdown_function(static function () use ($tempDir): void {
	if (is_dir($tempDir)) {
		$files = scandir($tempDir);
		if (is_array($files)) {
			foreach ($files as $file) {
				if ($file !== '.' && $file !== '..') {
					$path = $tempDir . DIRECTORY_SEPARATOR . $file;
					if (is_dir($path)) {
						foreach (glob($path . DIRECTORY_SEPARATOR . '*') ?: [] as $child) @unlink($child);
						@rmdir($path);
					} else {
						@unlink($path);
					}
				}
			}
		}
		@rmdir($tempDir);
	}
});

$GLOBALS['fas_queue_dir'] = $tempDir;
FreshRSS_Context::$conf = new FreshRSS_TestUserConfiguration();
require_once dirname(__DIR__) . '/extension.php';

// 1. AutoQueue basic operations & deduplication
$q = new AutoQueue($tempDir);
$check($q->count() === 0, 'empty queue should have count 0');
$queuePath = $tempDir . DIRECTORY_SEPARATOR . AutoQueue::QUEUE_FILE;
file_put_contents($queuePath, '{broken json');
try {
	$q->enqueue(10, 'new', 1000, true);
	throw new RuntimeException('corrupt queue should fail closed');
} catch (RuntimeException $e) {
	$check(str_contains($e->getMessage(), 'queue is invalid') && file_get_contents($queuePath) === '{broken json', 'corrupt queue must be preserved');
}
file_put_contents($queuePath, json_encode(['items' => [
	['feed_id' => 10, 'guid' => 'auto-before', 'queued_at' => 800, 'attempts' => 0],
	['feed_id' => 10, 'guid' => 'legacy', 'queued_at' => 900, 'attempts' => 2],
]]));
$check($q->snapshot()[1]['manual'] === false, 'legacy queue items must remain automatic');
$check($q->enqueue(10, 'legacy', 1000, true), 'manual request should promote an existing auto job');
$promotedItems = $q->snapshot();
$promoted = $promotedItems[0];
$check($promoted['guid'] === 'legacy' && $promoted['manual'] === true && $promoted['attempts'] === 0 && $promoted['queued_at'] === 900, 'promotion must move ahead of automatic jobs, preserve age, and reset retries');
$check(array_column($promotedItems, 'guid') === ['legacy', 'auto-before'], 'promoted manual job must precede queued automatic jobs');
$check(!$q->enqueue(10, 'legacy', 1001, true) && $q->count() === 2, 'repeated manual promotion must not duplicate a job');
$q->remove(10, 'legacy', false);
$q->updateItem(10, 'legacy', 3, false);
$check($q->count() === 2 && $q->snapshot()[0]['attempts'] === 0, 'stale auto operations must not remove or mutate a promoted manual job');
$q->remove(10, 'legacy', true);
$q->remove(10, 'auto-before');
$q->enqueue(10, 'auto-a', 1000);
$q->enqueue(10, 'manual-a', 1001, true);
$q->enqueue(10, 'auto-b', 1002);
$q->enqueue(10, 'manual-b', 1003, true);
$check(array_column($q->snapshot(), 'guid') === ['manual-a', 'manual-b', 'auto-a', 'auto-b'], 'new manual jobs must precede autos while retaining manual FIFO');
$q->remove(10, 'manual-a');
$q->remove(10, 'manual-b');
$q->remove(10, 'auto-a');
$q->remove(10, 'auto-b');
$check($q->enqueue(10, 'g1', 1000) === true, 'first enqueue should succeed');
$check($q->enqueue(10, 'g1', 1005) === false, 'duplicate enqueue should be ignored');
$check($q->enqueue(10, 'g2', 1010) === true, 'second item enqueue should succeed');
$check($q->enqueue(0, 'bad', 1010) === false, 'invalid feed id should be ignored');
$check($q->enqueue(10, '   ', 1010) === false, 'blank guid should be ignored');
$check($q->count() === 2, 'queue should hold 2 items');
$q->updateItem(10, 'g1', 2);
$snap = $q->snapshot();
$check($snap[0]['attempts'] === 2 && $snap[0]['queued_at'] === 1000, 'updateItem should preserve queued_at and update attempts');
$q->remove(10, 'g1');
$check($q->count() === 1, 'queue should have 1 item after remove');
$q->remove(10, 'g2');
$check($q->count() === 0, 'queue should be empty');
$check(!is_file($tempDir . DIRECTORY_SEPARATOR . AutoQueue::QUEUE_FILE), 'queue file should be deleted when empty');

// 2. Worker lock exclusivity
$lock1 = $q->acquireWorkerLock();
$check(is_resource($lock1), 'first worker lock should succeed');
$lock2 = $q->acquireWorkerLock();
$check($lock2 === null, 'second worker lock should be rejected');
$q->releaseWorkerLock($lock1);
$lock3 = $q->acquireWorkerLock();
$check(is_resource($lock3), 'worker lock should be reacquirable after release');
$q->releaseWorkerLock($lock3);

// Summary writes are serialized separately from enqueueing, and exceptions release the lock.
$q->withSummaryWriteLock(static function () use ($tempDir, $q, $check): void {
	$otherHandle = fopen($tempDir . DIRECTORY_SEPARATOR . AutoQueue::SUMMARY_WRITE_LOCK_FILE, 'c+');
	$check(!flock($otherHandle, LOCK_EX | LOCK_NB), 'summary write lock must exclude other writers');
	fclose($otherHandle);
	$check($q->enqueue(10, 'lock-test', 1000), 'summary write lock must not block queue operations');
});
$q->remove(10, 'lock-test');
try {
	$q->withSummaryWriteLock(static function (): void { throw new RuntimeException('test'); });
} catch (RuntimeException $e) {
	$check($e->getMessage() === 'test', 'lock callback error must propagate');
}
$check($q->withSummaryWriteLock(static fn (): bool => true), 'summary write lock must be released on error');

// 3. Summarizer HTML format & strip helpers
$formatted = Summarizer::formatPrependedSummary("<script>alert(1)</script>\n\nLine 2\nLine 3", 'Source <b>label</b>');
$check(!str_contains($formatted, '<script>'), 'raw script tag must be escaped');
$check(str_contains($formatted, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'script tag must be HTML-escaped');
$check(str_contains($formatted, '&lt;b&gt;label&lt;/b&gt;'), 'source label must be HTML-escaped');
$check(str_contains($formatted, '<br />'), 'single newline must become br');
$check(Summarizer::hasPrependedSummary($formatted), 'hasPrependedSummary must detect formatted block');
$combined = $formatted . '<p>Original article text.</p>';
$check(Summarizer::stripPrependedSummary($combined) === '<p>Original article text.</p>', 'stripPrependedSummary must recover original body');
$check(Summarizer::stripPrependedSummary('<p>No summary</p>') === '<p>No summary</p>', 'stripPrependedSummary must leave unsummarized HTML unchanged');

// 4. entry_before_add filtering & auto_summarize_limit & reset on feed_before_actualize
$ext = new FetchAndSummarizeExtension();
$ext->onFeedBeforeActualize(new FreshRSS_Feed(10));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'read-item', 'https://news.example/r', '<p>text</p>', true));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(99, 'not-opted-in', 'https://news.example/n', '<p>text</p>', false));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'no-link', '', '<p>text</p>', false));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, '', 'https://news.example/ng', '<p>text</p>', false));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'already-sum', 'https://news.example/a', $combined, false));
$check($q->count() === 0, 'filtered entries must not be enqueued');
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'ok-1', 'https://news.example/1', '<p>1</p>', false));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'ok-1', 'https://news.example/1', '<p>1</p>', false)); // duplicate
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'ok-2', 'https://news.example/2', '<p>2</p>', false));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'ok-3', 'https://news.example/3', '<p>3</p>', false)); // over limit=2
$check(array_column($q->snapshot(), 'guid') === ['ok-1', 'ok-2'], 'limit=2 should cap newly enqueued items per feed');
$ext->onFeedBeforeActualize(new FreshRSS_Feed(10));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'ok-3', 'https://news.example/3', '<p>3</p>', false));
$check(array_column($q->snapshot(), 'guid') === ['ok-1', 'ok-2', 'ok-3'], 'feed_before_actualize should reset counter');
FreshRSS_Context::$conf->extensions['FetchAndSummarize']['auto_summarize_limit'] = 0; // unlimited
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'ok-4', 'https://news.example/4', '<p>4</p>', false));
$ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'ok-5', 'https://news.example/5', '<p>5</p>', false));
$check(count($q->snapshot()) === 5, 'limit=0 should allow unlimited enqueues');

// Fail-open when queue directory is unusable
$brokenDir = $tempDir . DIRECTORY_SEPARATOR . 'file_not_dir';
file_put_contents($brokenDir, 'x');
$GLOBALS['fas_queue_dir'] = $brokenDir;
$returned = $ext->onEntryBeforeAdd(new FreshRSS_Entry(10, 'fail-open', 'https://news.example/fo', '<p>fo</p>', false));
$check($returned->guid() === 'fail-open', 'onEntryBeforeAdd must fail open and return entry');
$GLOBALS['fas_queue_dir'] = $tempDir;

// 5. QueueWorker locked exit & invalid config preservation
$lockedDir = $tempDir . DIRECTORY_SEPARATOR . 'worker';
mkdir($lockedDir, 0770, true);
$wq = new AutoQueue($lockedDir);
$wq->enqueue(10, 'keep-me', 1000);
$dao = new FakeEntryDao();
$hold = $wq->acquireWorkerLock();
$lockedStats = QueueWorker::run($ext, $dao, $wq);
$wq->releaseWorkerLock($hold);
$check($lockedStats['locked'] === true && $wq->count() === 1, 'worker must exit cleanly when lock held');

FreshRSS_Context::$conf->extensions['FetchAndSummarize']['api_key'] = '';
$invalidStats = QueueWorker::run($ext, $dao, $wq);
$check($invalidStats['invalid_config'] === true && $wq->count() === 1, 'invalid config must leave queue intact');
FreshRSS_Context::$conf->extensions['FetchAndSummarize']['api_key'] = 'test-key';

// 6. Worker grace period, disabled feed, read skip, already-summarized skip, XSS escape, COALESCE nulls, concurrent read, retry cap
$wq->remove(10, 'keep-me');
$now = 2000;
$wq->enqueue(99, 'disabled-feed', $now);
$wq->enqueue(10, 'missing-recent', $now - 100);
$wq->enqueue(10, 'missing-old', $now - 400);
$wq->enqueue(10, 'already-read', $now);
$wq->enqueue(10, 'already-summarized', $now);
$wq->enqueue(10, 'xss-item', $now);
$wq->enqueue(10, 'read-midflight', $now);
$wq->enqueue(10, 'flaky-item', $now);

$dao->put(new FreshRSS_Entry(10, 'already-read', 'https://news.example/r', '<p>r</p>', true));
$dao->put(new FreshRSS_Entry(10, 'already-summarized', 'https://news.example/a', $combined, false));
$dao->put(new FreshRSS_Entry(10, 'xss-item', 'https://news.example/x', '<p>Body &amp; more</p>', false, true));
$dao->put(new FreshRSS_Entry(10, 'read-midflight', 'https://news.example/m', '<p>Mid</p>', false));
$dao->put(new FreshRSS_Entry(10, 'flaky-item', 'https://news.example/f', '<p>Flake</p>', false));

$progressMessages = [];
$stats1 = QueueWorker::run(
	$ext,
	$dao,
	$wq,
	0,
	0,
	static function (FetchAndSummarizeExtension $e, string $link, string $content) use ($dao, &$progressMessages): array {
		if (!str_starts_with((string)end($progressMessages), 'Processing article ')) {
			throw new RuntimeException('Progress must be reported before the provider request.');
		}
		if (str_ends_with($link, '/f')) {
			throw new RuntimeException('secret https://internal.example/key=xyz');
		}
		if (str_ends_with($link, '/m')) {
			// User marks entry read while AI request is in flight
			$dao->searchByGuid(10, 'read-midflight')->_isRead(true);
			return ['summary' => 'should not overwrite', 'source' => 'article'];
		}
		return ['summary' => '<img src=x onerror=alert(1)> Summary text', 'source' => 'article'];
	},
	static fn (string $source): string => $source === 'feed' ? 'Feed source' : 'Article source',
	static fn (): int => $now,
	static function (string $message) use (&$progressMessages): void { $progressMessages[] = $message; }
);

$check($progressMessages[0] === 'Checking the queue...' && $progressMessages[1] === 'Queued items at start: 8.', 'queue check and size should be reported');
$check(count(array_filter($progressMessages, static fn (string $message): bool => str_starts_with($message, 'Processing article '))) === 3, 'each attempted article must report progress');
$check(str_contains(end($progressMessages), 'will be retried'), 'failure should report retry status');
$check(!str_contains(implode(' ', $progressMessages), 'internal.example'), 'progress must not expose exception details');
$check($stats1['summarized'] === 1, 'only xss-item should be written');
$check($stats1['kept_missing'] === 1, 'missing-recent must stay in queue during grace window');
$check($stats1['retried'] === 1, 'flaky-item must be retried on attempt 1');
$check(count($dao->updates) === 1, 'updateEntry should be called once');
$update = $dao->updates[0];
$check($update['is_read'] === null && $update['is_favorite'] === null, 'updateEntry must pass null for is_read and is_favorite');
$check($update['hash'] === 'feed-hash', 'the feed hash must be preserved, or the next refresh overwrites the summary');
$check(!str_contains((string)$update['content'], '<img src=x'), 'XSS payload must be escaped in stored content');
$check(str_contains((string)$update['content'], '&lt;img src=x onerror=alert(1)&gt;'), 'escaped XSS text must be present');
$check(str_contains((string)$update['content'], '<p>Body &amp; more</p>'), 'original body must follow summary');
$check($update['lastModified'] === $now, 'lastModified must be bumped');
$check($update['lastUserModified'] === $now, 'lastUserModified must be bumped for FreshRSS 1.28 synchronization');

// Warning must never include exception message / URL
foreach (Minz_Log::$warnings as $w) {
	$check(!str_contains($w, 'secret') && !str_contains($w, 'internal.example'), 'warning leaked exception details');
}

// Remaining items: missing-recent (attempts=0), flaky-item (attempts=1)
$remainingGuids = array_column($wq->snapshot(), 'guid');
$check($remainingGuids === ['missing-recent', 'flaky-item'], 'unexpected remaining queue after pass 1');

// Pass 2 & Pass 3 exhaust MAX_ATTEMPTS = 3 for flaky-item
$alwaysFail = static function (): array { throw new RuntimeException('boom'); };
QueueWorker::run($ext, $dao, $wq, 0, 0, $alwaysFail, null, static fn (): int => $now);
$check(array_column($wq->snapshot(), 'guid') === ['missing-recent', 'flaky-item'], 'flaky-item should stay after attempt 2');
QueueWorker::run($ext, $dao, $wq, 0, 0, $alwaysFail, null, static fn (): int => $now);
$check(array_column($wq->snapshot(), 'guid') === ['missing-recent'], 'flaky-item must be dropped after MAX_ATTEMPTS=3');

// Pass 4 after grace window expires drops missing-recent
QueueWorker::run($ext, $dao, $wq, 0, 0, $alwaysFail, null, static fn (): int => $now + AutoQueue::MISSING_GRACE_SECONDS + 1);
$check($wq->count() === 0, 'missing entry past grace window must be removed');

// 7. maxItems cap
$wq->enqueue(10, 'cap-1', $now);
$wq->enqueue(10, 'cap-2', $now);
$dao->put(new FreshRSS_Entry(10, 'cap-1', 'https://news.example/c1', '<p>1</p>', false));
$dao->put(new FreshRSS_Entry(10, 'cap-2', 'https://news.example/c2', '<p>2</p>', false));
$capStats = QueueWorker::run(
	$ext,
	$dao,
	$wq,
	1,
	0,
	static fn (): array => ['summary' => 'ok', 'source' => 'feed'],
	null,
	static fn (): int => $now
);
$check($capStats['processed'] === 1 && array_column($wq->snapshot(), 'guid') === ['cap-2'], 'maxItems=1 must stop after one item');

// 8. maxSeconds cap
$tick = $now;
$clock = static function () use (&$tick): int { return $tick; };
$wq->enqueue(10, 'time-1', $now);
$dao->put(new FreshRSS_Entry(10, 'time-1', 'https://news.example/t1', '<p>1</p>', false));
$timeStats = QueueWorker::run(
	$ext,
	$dao,
	$wq,
	0,
	5,
	static function () use (&$tick): array { $tick += 10; return ['summary' => 'ok', 'source' => 'article']; },
	null,
	$clock
);
$check($timeStats['processed'] === 1 && array_column($wq->snapshot(), 'guid') === ['time-1'], 'maxSeconds must stop before next item once elapsed');

// 9. A failed database write is retried instead of silently losing the summary
$dao->failUpdates = true;
$saveStats = QueueWorker::run($ext, $dao, $wq, 0, 0, static fn (): array => ['summary' => 'ok', 'source' => 'article'], null, static fn (): int => $now);
$check($saveStats['summarized'] === 0 && $saveStats['retried'] === 1 && $wq->snapshot()[0]['attempts'] === 1, 'failed save must be retried');

// Manual jobs work for read articles and feeds that have not opted into automatic summaries.
$wq->remove(10, 'time-1');
$dao->failUpdates = false;
$wq->enqueue(99, 'manual-read', $now, true);
$wq->enqueue(99, 'manual-read-midflight', $now, true);
$dao->put(new FreshRSS_Entry(99, 'manual-read', 'https://news.example/mr', '<p>read body</p>', true, true));
$dao->put(new FreshRSS_Entry(99, 'manual-read-midflight', 'https://news.example/mm', '<p>body</p>', false));
$manualStats = QueueWorker::run($ext, $dao, $wq, 0, 0, static function ($extension, string $link) use ($dao): array {
	if (str_ends_with($link, '/mm')) $dao->searchByGuid(99, 'manual-read-midflight')->_isRead(true);
	return ['summary' => 'manual result', 'source' => 'article'];
}, null, static fn (): int => $now);
$check($manualStats['summarized'] === 2 && $wq->count() === 0, 'manual jobs must run despite feed opt-in and read state');
$manualUpdates = array_slice($dao->updates, -2);
foreach ($manualUpdates as $manualUpdate) {
	$check($manualUpdate['is_read'] === null && $manualUpdate['is_favorite'] === null, 'manual queued writes must preserve read/favorite state');
}

// A manual click while an automatic job is in flight must not be lost if the article is read meanwhile.
$wq->enqueue(10, 'auto-promoted', $now);
$dao->put(new FreshRSS_Entry(10, 'auto-promoted', 'https://news.example/promote', '<p>body</p>', false));
$promoteStats = QueueWorker::run($ext, $dao, $wq, 1, 0, static function () use ($dao, $wq, $now): array {
	$wq->enqueue(10, 'auto-promoted', $now, true);
	$dao->searchByGuid(10, 'auto-promoted')->_isRead(true);
	return ['summary' => 'first result', 'source' => 'article'];
}, null, static fn (): int => $now);
$check($promoteStats['summarized'] === 0 && $wq->count() === 1 && $wq->snapshot()[0]['manual'], 'in-flight promotion must survive stale automatic cleanup');
$promoteStats = QueueWorker::run($ext, $dao, $wq, 0, 0, static fn (): array => ['summary' => 'manual result', 'source' => 'article'], null, static fn (): int => $now);
$check($promoteStats['summarized'] === 1 && $wq->count() === 0, 'promoted manual job must be processed even after the article is read');

// A manual job enqueued during an automatic summary runs before the remaining autos in this invocation.
$priorityQueue = new AutoQueue($tempDir . DIRECTORY_SEPARATOR . 'priority-worker');
$priorityQueue->enqueue(10, 'priority-first', $now);
$priorityQueue->enqueue(10, 'priority-last', $now);
$dao->put(new FreshRSS_Entry(10, 'priority-first', 'https://news.example/priority-first', '<p>first</p>', false));
$dao->put(new FreshRSS_Entry(10, 'priority-last', 'https://news.example/priority-last', '<p>last</p>', false));
$priorityOrder = [];
$priorityStats = QueueWorker::run($ext, $dao, $priorityQueue, 0, 0, static function ($extension, string $link) use ($dao, $priorityQueue, $now, &$priorityOrder): array {
	if (str_ends_with($link, '/priority-first')) {
		$priorityQueue->enqueue(99, 'priority-manual', $now, true);
		$dao->put(new FreshRSS_Entry(99, 'priority-manual', 'https://news.example/priority-manual', '<p>manual</p>', false));
	}
	$priorityOrder[] = basename($link);
	return ['summary' => 'priority result', 'source' => 'article'];
}, null, static fn (): int => $now);
$check($priorityOrder === ['priority-first', 'priority-manual', 'priority-last'], 'manual work enqueued during an automatic job must run next in the same worker invocation');
$check($priorityStats['summarized'] === 3 && $priorityQueue->count() === 0, 'same-run priority pass must finish all three jobs');

// Refreshing priority during a run must not retry an already-failed/missing item or exceed maxItems.
$boundedQueue = new AutoQueue($tempDir . DIRECTORY_SEPARATOR . 'bounded-worker');
$boundedQueue->enqueue(10, 'bounded-missing', $now);
$boundedQueue->enqueue(10, 'bounded-failure', $now);
$boundedQueue->enqueue(10, 'bounded-tail', $now);
$dao->put(new FreshRSS_Entry(10, 'bounded-failure', 'https://news.example/bounded-failure', '<p>failure</p>', false));
$dao->put(new FreshRSS_Entry(10, 'bounded-tail', 'https://news.example/bounded-tail', '<p>tail</p>', false));
$missingLookups = 0;
$dao->onLookup = static function (int $feedId, string $guid) use (&$missingLookups): void {
	if ($guid === 'bounded-missing') $missingLookups++;
};
$boundedOrder = [];
$boundedStats = QueueWorker::run($ext, $dao, $boundedQueue, 2, 0, static function ($extension, string $link) use ($dao, $boundedQueue, $now, &$boundedOrder): array {
	$boundedOrder[] = basename($link);
	if (str_ends_with($link, '/bounded-failure')) {
		$boundedQueue->enqueue(99, 'bounded-manual', $now, true);
		$dao->put(new FreshRSS_Entry(99, 'bounded-manual', 'https://news.example/bounded-manual', '<p>manual</p>', false));
		throw new RuntimeException('expected test failure');
	}
	return ['summary' => 'bounded result', 'source' => 'article'];
}, null, static fn (): int => $now);
$dao->onLookup = null;
$boundedRemaining = array_column($boundedQueue->snapshot(), 'guid');
$check($boundedOrder === ['bounded-failure', 'bounded-manual'], 'new manual work must follow the failed auto without repeating it');
$check($missingLookups === 1, 'a missing entry must be checked only once in a worker invocation');
$check($boundedStats['processed'] === 2 && $boundedStats['retried'] === 1 && $boundedQueue->snapshot()[1]['attempts'] === 1, 'failed item must be retried later, not repeatedly within the run');
$check($boundedRemaining === ['bounded-missing', 'bounded-failure', 'bounded-tail'], 'maxItems=2 must leave the next automatic item queued');

echo "auto queue fixture passed\n";

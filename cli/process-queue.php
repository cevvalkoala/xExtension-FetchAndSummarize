#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script can only be run from the command line.\n");
}

$options = getopt('', ['user:', 'freshrss-path:', 'max-items:', 'max-seconds:', 'status']);
$statusOnly = array_key_exists('status', $options);
$user = is_string($options['user'] ?? null) ? trim($options['user']) : '';
if ($user === '') {
	fwrite(STDERR, "Usage: php process-queue.php --user=<username> [--freshrss-path=<dir>] [--max-items=<n>] [--max-seconds=<n>] [--status]\n");
	exit(1);
}

$freshrssPath = is_string($options['freshrss-path'] ?? null) && trim($options['freshrss-path']) !== ''
	? rtrim(trim($options['freshrss-path']), "/\\")
	: dirname(__DIR__, 3);

$parseNonNegativeInt = static function (mixed $raw, string $name): int {
	if ($raw === null) {
		return 0;
	}
	$value = is_string($raw) && preg_match('/^\d+$/D', $raw) ? filter_var($raw, FILTER_VALIDATE_INT) : false;
	if ($value === false) {
		fwrite(STDERR, "Invalid --{$name} value; expected a non-negative integer.\n");
		exit(1);
	}
	return $value;
};

$maxItems = $parseNonNegativeInt($options['max-items'] ?? null, 'max-items');
$maxSeconds = $parseNonNegativeInt($options['max-seconds'] ?? null, 'max-seconds');

$freshrssCli = $freshrssPath . '/cli/_cli.php';
if (!is_file($freshrssCli)) {
	fwrite(STDERR, "FreshRSS was not found in {$freshrssPath}. Add --freshrss-path=<dir> with the folder that contains FreshRSS's constants.php.\n");
	exit(1);
}

// FreshRSS's own CLI bootstrap: constants, autoloader, system configuration, extensions, and translations.
fwrite(STDERR, $statusOnly ? "Checking FetchAndSummarize queue; loading FreshRSS...\n" : "Starting FetchAndSummarize worker; loading FreshRSS...\n");
require $freshrssCli;
fwrite(STDERR, "Loading FreshRSS user and extensions...\n");
cliInitUser($user);
Minz_Translate::reset(FreshRSS_Context::userConf()->language);

if (!Minz_ExtensionManager::isExtensionEnabled('FetchAndSummarize')) {
	fwrite(STDERR, "The FetchAndSummarize extension is not enabled for this user. Enable it in FreshRSS under Settings > Extensions.\n");
	exit(1);
}
$extension = Minz_ExtensionManager::findExtension('FetchAndSummarize');
if (!$extension instanceof FetchAndSummarizeExtension) {
	fwrite(STDERR, "The FetchAndSummarize extension could not be loaded.\n");
	exit(1);
}

$queue = $extension->getAutoQueue();
if ($statusOnly) {
	try {
		$lock = $queue->acquireWorkerLock();
		$active = $lock === null;
		$queue->releaseWorkerLock($lock);
		$items = $queue->snapshot();
		$manual = count(array_filter($items, static fn (array $item): bool => $item['manual']));
		echo sprintf("status=%s queued=%d manual=%d automatic=%d\n", $active ? 'active' : 'idle', count($items), $manual, count($items) - $manual);
		exit(0);
	} catch (Throwable $e) {
		fwrite(STDERR, 'Could not inspect the summary queue (' . get_class($e) . ").\n");
		exit(1);
	}
}

fwrite(STDERR, "FreshRSS loaded; opening the article database and queue...\n");
$stats = FetchAndSummarize\QueueWorker::run(
	$extension,
	FreshRSS_Factory::createEntryDao(),
	$queue,
	$maxItems,
	$maxSeconds,
	progress: static function (string $message): void {
		fwrite(STDERR, $message . "\n");
	}
);

if ($stats['locked']) {
	echo "Another worker or F&S request is already running for this user; nothing to do.\n";
	exit(0);
}
if ($stats['invalid_config']) {
	fwrite(STDERR, "FetchAndSummarize provider settings are missing or invalid; queue left untouched.\n");
	exit(1);
}
if ($stats['summarized'] > 0) {
	// Otherwise browsers may keep receiving "304 Not Modified" pages without the new summaries.
	invalidateHttpCache($user);
}

echo sprintf(
	"processed=%d summarized=%d removed=%d retried=%d kept_missing=%d\n",
	$stats['processed'],
	$stats['summarized'],
	$stats['removed'],
	$stats['retried'],
	$stats['kept_missing']
);
exit(0);

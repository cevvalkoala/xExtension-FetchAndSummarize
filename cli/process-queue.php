#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script can only be run from the command line.\n");
}

$options = getopt('', ['user:', 'freshrss-path::', 'max-items::', 'max-seconds::']);
$user = is_string($options['user'] ?? null) ? trim($options['user']) : '';
if ($user === '') {
	fwrite(STDERR, "Usage: php process-queue.php --user=<username> [--freshrss-path=<dir>] [--max-items=<n>] [--max-seconds=<n>]\n");
	exit(1);
}

$freshrssPath = is_string($options['freshrss-path'] ?? null) && trim($options['freshrss-path']) !== ''
	? rtrim(trim($options['freshrss-path']), "/\\")
	: dirname(__DIR__, 3);

$parseNonNegativeInt = static function (mixed $raw, string $name): int {
	if ($raw === null || $raw === false || $raw === '') {
		return 0;
	}
	if (!is_string($raw) || !preg_match('/^\d+$/D', trim($raw))) {
		fwrite(STDERR, "Invalid --{$name} value; expected a non-negative integer.\n");
		exit(1);
	}
	$value = filter_var(trim($raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
	if ($value === false) {
		fwrite(STDERR, "Invalid --{$name} value; expected a non-negative integer.\n");
		exit(1);
	}
	return $value;
};

$maxItems = $parseNonNegativeInt($options['max-items'] ?? null, 'max-items');
$maxSeconds = $parseNonNegativeInt($options['max-seconds'] ?? null, 'max-seconds');

$libRss = $freshrssPath . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'lib_rss.php';
if (!is_file($libRss)) {
	fwrite(STDERR, "Could not locate FreshRSS bootstrap file (lib/lib_rss.php).\n");
	exit(1);
}

require_once $libRss;
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (class_exists('Minz_ExtensionManager') && method_exists('Minz_ExtensionManager', 'init')) {
	Minz_ExtensionManager::init();
}

FreshRSS_Context::initUser($user);
if (method_exists('FreshRSS_Context', 'hasUserConf') && !FreshRSS_Context::hasUserConf()) {
	fwrite(STDERR, "Could not initialize FreshRSS user context.\n");
	exit(1);
}

$userConf = FreshRSS_Context::userConf();
if (class_exists('Minz_Translate') && method_exists('Minz_Translate', 'init') && is_string($userConf->language ?? null) && $userConf->language !== '') {
	Minz_Translate::init($userConf->language);
}
$enabledExtensions = $userConf->extensions_enabled;
if (!is_array($enabledExtensions) || empty($enabledExtensions['FetchAndSummarize'])) {
	exit(0);
}

$extension = Minz_ExtensionManager::findExtension('FetchAndSummarize');
if (!$extension instanceof FetchAndSummarizeExtension) {
	Minz_ExtensionManager::enableByList($enabledExtensions);
	$extension = Minz_ExtensionManager::findExtension('FetchAndSummarize');
}
if (!$extension instanceof FetchAndSummarizeExtension) {
	fwrite(STDERR, "Could not load FetchAndSummarize extension.\n");
	exit(1);
}

$entryDao = FreshRSS_Factory::createEntryDao();
$stats = FetchAndSummarize\QueueWorker::run(
	$extension,
	$entryDao,
	$extension->getAutoQueue(),
	$maxItems,
	$maxSeconds
);

if ($stats['locked']) {
	exit(0);
}
if ($stats['invalid_config']) {
	fwrite(STDERR, "FetchAndSummarize provider settings are missing or invalid; queue left untouched.\n");
	exit(1);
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

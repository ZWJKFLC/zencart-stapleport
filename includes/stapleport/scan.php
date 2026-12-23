<?php
declare(strict_types=1);

use Stapleport\Zen\Store;

PHP_SAPI === 'cli' or exit;
define('IS_ADMIN_FLAG', false);
ini_set('display_errors', '0');
try {
    $root = dirname(__DIR__);
    require $root.'/configure.php';
    require $root.'/database_tables.php';
    require $root.'/classes/traits/NotifierManager.php';
    require $root.'/classes/traits/ObserverManager.php';
    require $root.'/classes/class.base.php';
    require $root.'/classes/db/mysql/query_factory.php';
    require $root.'/functions/database.php';
    require __DIR__.'/Store.php';
    $db = new queryFactory();
    if (!$db->connect(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE)) {
        throw new RuntimeException();
    }
    $report = Store::scan((int)($argv[1] ?? 20));
    echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
    exit($report['retry'] || $report['review'] || $report['remaining'] ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "Checkout scan unavailable. Check configuration, database and running jobs.\n");
    exit(2);
}

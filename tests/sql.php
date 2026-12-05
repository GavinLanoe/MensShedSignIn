<?php
// Test helper: run SQL against the test database.  php tests/sql.php "SQL" [json params]
require dirname(__DIR__) . '/lib/bootstrap.php';
$q = db()->prepare($argv[1]);
$q->execute(json_decode($argv[2] ?? '[]', true));
echo json_encode($q->fetchAll());

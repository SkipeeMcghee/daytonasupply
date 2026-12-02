<?php

function workflowAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function workflowRemoveFixture(string $path): void
{
    if (!is_dir($path)) return;
    foreach (new DirectoryIterator($path) as $entry) {
        if ($entry->isDot()) continue;
        if ($entry->isDir()) workflowRemoveFixture($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($path);
}

$fixture = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR
    . 'daytona_workflow_' . bin2hex(random_bytes(8));
mkdir($fixture);
mkdir($fixture . '/web');
mkdir($fixture . '/web/includes');
mkdir($fixture . '/web/data');
foreach (['includes/db.php', 'includes/functions.php', 'includes/product_images.php'] as $file) {
    copy(__DIR__ . '/../' . $file, $fixture . '/web/' . $file);
}
file_put_contents($fixture . '/web/includes/PHPMailer_stub.php', <<<'PHP'
<?php
namespace PHPMailer\PHPMailer;
class Exception extends \Exception {}
class PHPMailer {
    public static $shouldFail = false;
    public $Host, $Port, $SMTPAuth, $Username, $Password, $SMTPSecure;
    public $CharSet, $Encoding, $Subject, $Body;
    public function __construct($exceptions = true) {}
    public function isSMTP() {}
    public function setFrom($email, $name = '') {}
    public function addAddress($email) {}
    public function addReplyTo($email) {}
    public function send() {
        if (self::$shouldFail) throw new Exception('simulated transport failure');
        return true;
    }
}
PHP
);

putenv('DB_DRIVER=sqlite');
putenv('DB_PATH=:memory:');
putenv('APP_ENV=development');
putenv('EMAIL_DEV_OUT=1');
require $fixture . '/web/includes/PHPMailer_stub.php';
require $fixture . '/web/includes/functions.php';

try {
    workflowAssert(
        scoreProductSearchMatch('tape red', ['name' => 'RED-BOX-TAPE', 'description' => 'red packing tape']) > 0,
        'Out-of-order tokens did not match.'
    );
    workflowAssert(
        scoreProductSearchMatch('1/2 bolt', ['name' => 'BOLT-12', 'description' => 'Bolt, 1/2 inch']) > 0,
        'Punctuated tokens did not match.'
    );
    workflowAssert(normalizeSearchKey('4x4x4') === '444', 'Dimension normalization changed.');
    $dimensionProduct = [
        'id' => 20,
        'name' => 'SBO-1015',
        'description' => 'RSC 4 x 4 x 4 32ECT',
        'price' => 0.35,
        'is_hidden' => 0,
    ];
    foreach (['444', '4x4x4', '4 x 4 x 4', 'RSC 4 x 4 x 4 32ECT'] as $dimensionQuery) {
        workflowAssert(
            scoreProductSearchMatch($dimensionQuery, $dimensionProduct) > 0
                && count(buildSuggestionsFromList($dimensionQuery, [$dimensionProduct], 8)) === 1,
            'Dimension query did not match: ' . $dimensionQuery
        );
    }
    workflowAssert(
        scoreProductSearchMatch('4×4×4', $dimensionProduct)
            >= scoreProductSearchMatch('444', $dimensionProduct),
        'Multiplication-sign dimensions were not normalized or ranked.'
    );
    $dimensionRanking = buildSuggestionsFromList('444', [
        ['id' => 21, 'name' => 'SBO-1025', 'description' => 'RSC 4 x 4 x 12 32ECT', 'price' => 1.43],
        $dimensionProduct,
        ['id' => 22, 'name' => 'MISC-444', 'description' => 'Generic code 444', 'price' => 2.00],
    ], 8);
    workflowAssert(!empty($dimensionRanking) && (int)$dimensionRanking[0]['id'] === 20,
        'Structured 4 x 4 x 4 matching did not outrank a loose numeric code match.');
    workflowAssert(scoreProductSearchMatch('444', [
        'name' => 'SBO-1025',
        'description' => 'RSC 4 x 4 x 12 32ECT',
    ]) === 0, 'Compact 444 matched a different dimension sequence.');
    workflowAssert(scoreProductSearchMatch('1286', [
        'name' => 'BOX-1286',
        'description' => 'RSC 12 x 8 x 6 32ECT',
    ]) > 0, 'Compact multi-digit dimensions did not match.');
    workflowAssert(scoreProductSearchMatch('6x4x4', [
        'name' => 'BOX-644',
        'description' => 'RSC 6 x 4 x 4 32ECT',
    ]) > 0, 'Compact mixed dimensions did not match.');
    workflowAssert(scoreProductSearchMatch('6x4x4', [
        'name' => 'BOX-464',
        'description' => 'RSC 4 x 6 x 4 32ECT',
    ]) === 0, 'Dimension matching ignored numeric order.');
    workflowAssert(scoreProductSearchMatch('32ECT', $dimensionProduct) > 0
        && scoreProductSearchMatch('SBO-1015', $dimensionProduct) > 0
        && scoreProductSearchMatch('RSC', $dimensionProduct) > 0,
        'Alphanumeric and SKU matching regressed.');

    $cachedMatches = buildSuggestionsFromList('tape red', [
        ['id' => 1, 'name' => 'OTHER', 'description' => 'blue packing tape', 'price' => 1],
        ['id' => 2, 'name' => 'RED-TAPE', 'description' => 'red packing tape', 'price' => 2],
        ['id' => 3, 'name' => 'SECRET', 'description' => 'red tape hidden', 'price' => 3, 'is_hidden' => 1],
    ], 8);
    workflowAssert(count($cachedMatches) === 1 && (int)$cachedMatches[0]['id'] === 2,
        'Cached suggestions did not preserve token matching and hidden filtering.');

    workflowAssert(formatCustomerIdentity(['name' => 'Alex']) === 'Alex',
        'Missing business name did not fall back to customer name.');
    workflowAssert(formatCustomerIdentity(['name' => 'Alex', 'business_name' => '']) === 'Alex',
        'Empty business name did not fall back to customer name.');
    workflowAssert(formatCustomerIdentity(['name' => 'Alex', 'business_name' => null]) === 'Alex',
        'Null business name did not fall back to customer name.');
    workflowAssert(formatCustomerIdentity(['name' => 'Alex', 'business_name' => 'Alex']) === 'Alex',
        'Duplicate customer/business identity was not collapsed.');
    workflowAssert(formatCustomerIdentity(['name' => 'Alex', 'business_name' => 'Acme']) === 'Alex — Acme',
        'Customer and business names were not combined.');

    $db = getDb();
    $insert = $db->prepare(
        'INSERT INTO products(name, description, price, is_hidden) VALUES (:name, :description, :price, :hidden)'
    );
    $insert->execute([':name' => 'TAPE-RED', ':description' => 'red packing tape', ':price' => 4.25, ':hidden' => 0]);
    $insert->execute([':name' => 'HIDDEN-TAPE', ':description' => 'red tape private', ':price' => 5.00, ':hidden' => 1]);
    $coldMatches = getProductSuggestionsLimited('tape red', 8, $db);
    workflowAssert(count($coldMatches) === 1 && $coldMatches[0]['name'] === 'TAPE-RED',
        'Cold database suggestions did not preserve token matching and hidden filtering.');

    $db->exec(
        "INSERT INTO customers(id, name, business_name, email, password_hash, is_verified)
         VALUES (1, 'Alex', 'Acme', 'alex@example.invalid', 'unused', 1)"
    );
    $db->exec(
        "INSERT INTO orders(id, customer_id, status, total, po_number, created_at)
         VALUES (10, 1, 'Pending', 4.25, 'PO-10', CURRENT_TIMESTAMP)"
    );

    $orders = getAllOrders();
    workflowAssert($orders[0]['business_name'] === 'Acme' && formatCustomerIdentity($orders[0]) === 'Alex — Acme',
        'Manager order data did not include business identity.');

    $requestToken = 'test-request-token-0001';
    $first = updateOrderStatus(10, 'Approved', 'Ships Friday.', $requestToken);
    workflowAssert($first['success'] && $first['transitioned'], 'Initial order transition failed.');
    $beforeReplay = (int)$db->query("SELECT COUNT(*) FROM email_logs WHERE event_type = 'order_approved'")->fetchColumn();
    $replay = updateOrderStatus(10, 'Approved', 'Changed replay note.', $requestToken);
    $afterReplay = (int)$db->query("SELECT COUNT(*) FROM email_logs WHERE event_type = 'order_approved'")->fetchColumn();
    workflowAssert($replay['success'] && $replay['idempotent'] && $beforeReplay === $afterReplay,
        'Replay was not idempotent or sent a duplicate email.');
    $conflict = updateOrderStatus(10, 'Rejected', '', 'test-request-token-0002');
    workflowAssert(!$conflict['success'] && $conflict['http_status'] === 409,
        'Conflicting order transition was not rejected.');
    $statusEmail = $db->query("SELECT body_text, status, transport FROM email_logs WHERE event_type = 'order_approved' LIMIT 1")
        ->fetch(PDO::FETCH_ASSOC);
    workflowAssert($statusEmail
        && strpos($statusEmail['body_text'], 'Alex — Acme') !== false
        && $statusEmail['status'] === 'sent',
        'Status email omitted the combined customer/business identity.');

    $db->exec(
        "INSERT INTO customers(id, name, business_name, email, password_hash, is_verified)
         VALUES (2, 'No Email', NULL, '', 'unused', 1)"
    );
    $db->exec(
        "INSERT INTO orders(id, customer_id, status, total, created_at)
         VALUES (11, 2, 'Pending', 1.00, CURRENT_TIMESTAMP)"
    );
    $failedEmail = updateOrderStatus(11, 'Rejected', '', 'test-request-token-0003');
    workflowAssert($failedEmail['transitioned'] && !$failedEmail['success']
        && $failedEmail['http_status'] === 502, 'Email failure was not surfaced after transition.');
    $emailState = $db->query("SELECT decision_email_status FROM orders WHERE id = 11")->fetchColumn();
    workflowAssert($emailState === 'failed', 'Failed email result was not persisted.');
    $failedReplay = updateOrderStatus(11, 'Rejected', '', 'test-request-token-0003');
    workflowAssert(!$failedReplay['success'] && $failedReplay['idempotent']
        && $failedReplay['http_status'] === 409, 'Failed email replay was not guarded.');

    workflowAssert(sendEmail(
        'verify@example.invalid',
        'Verify account',
        'Open https://example.test/verify.php?token=secret-verification-value&next=account',
        null,
        ['event_type' => 'account_verification', 'customer_id' => 1, 'order_id' => 10]
    ), 'Simulated sent transport failed.');
    $redacted = $db->query(
        "SELECT * FROM email_logs WHERE event_type = 'account_verification' ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    workflowAssert($redacted['status'] === 'sent' && $redacted['transport'] === 'php_mail'
        && strpos($redacted['body_text'], 'secret-verification-value') === false
        && strpos($redacted['body_text'], 'token=[REDACTED]') !== false,
        'Sent email logging or verification-token redaction failed.');

    \PHPMailer\PHPMailer\PHPMailer::$shouldFail = true;
    $devEmail = sendEmail('dev@example.invalid', 'Development fallback', 'Dev body', null, [
        'event_type' => 'general',
        'customer_id' => 1,
    ]);
    workflowAssert($devEmail, 'Development email fallback failed.');
    $devLog = $db->query(
        "SELECT * FROM email_logs WHERE to_email = 'dev@example.invalid' ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    workflowAssert($devLog && $devLog['status'] === 'dev_file' && $devLog['transport'] === 'dev_file',
        'Development fallback was not logged distinctly.');

    putenv('APP_ENV=production');
    putenv('EMAIL_DEV_OUT=0');
    $failed = sendEmail('failed@example.invalid', 'Failed transport', 'Failed body', null, [
        'event_type' => 'general',
        'customer_id' => 1,
        'order_id' => 10,
    ]);
    workflowAssert(!$failed, 'Expected failed transport to return false.');
    $failedLog = $db->query(
        "SELECT * FROM email_logs WHERE to_email = 'failed@example.invalid' ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    workflowAssert($failedLog && $failedLog['status'] === 'failed'
        && $failedLog['transport'] === 'php_mail' && $failedLog['completed_at'] !== null,
        'Failed transport metadata was not finalized.');
    sendEmail(
        'token-failed@example.invalid',
        'Failed reset',
        'Reset https://example.test/reset_password.php?token=live-reset-secret',
        null,
        ['event_type' => 'password_reset', 'customer_id' => 1]
    );
    $redactedFailed = $db->query(
        "SELECT * FROM email_logs WHERE to_email = 'token-failed@example.invalid' ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    workflowAssert($redactedFailed && $redactedFailed['status'] === 'failed'
        && strpos($redactedFailed['body_text'], 'live-reset-secret') === false,
        'Failed token email was not logged safely.');

    $blockedRetry = retryFailedEmailLog((int)$redacted['id']);
    workflowAssert(!$blockedRetry['success'] && $blockedRetry['http_status'] === 409,
        'A non-failed email was retryable.');
    $tokenRetry = retryFailedEmailLog((int)$redactedFailed['id']);
    workflowAssert(!$tokenRetry['success'] && $tokenRetry['http_status'] === 409,
        'A redacted security email was retryable without regeneration.');

    \PHPMailer\PHPMailer\PHPMailer::$shouldFail = false;
    for ($i = 0; $i < 6; $i++) {
        sendEmail(
            'page' . $i . '@example.invalid',
            'Page subject ' . $i,
            'Page body ' . $i,
            null,
            ['event_type' => 'general']
        );
    }
    $emailPage = getEmailLogs(['q' => 'Page subject'], 2, 5);
    workflowAssert($emailPage['total'] === 6 && $emailPage['page'] === 2
        && count($emailPage['rows']) === 1 && !isset($emailPage['rows'][0]['body_text'])
        && isset($emailPage['rows'][0]['body_preview']),
        'Email filtering or pagination loaded the wrong shape.');
    $detail = getEmailLogById((int)$emailPage['rows'][0]['id']);
    workflowAssert($detail && isset($detail['body_text']) && $detail['body_text'] !== '',
        'Email detail lookup did not load the full body.');

    $safeRetry = retryFailedEmailLog((int)$failedLog['id']);
    workflowAssert($safeRetry['success'] && $safeRetry['log_id'] > 0,
        'A failed retryable email could not be retried.');
    $retryLog = getEmailLogById((int)$safeRetry['log_id']);
    workflowAssert($retryLog && (int)$retryLog['attempt_number'] === 2
        && (int)$retryLog['parent_log_id'] === (int)$failedLog['id'],
        'Retry lineage or attempt number was not persisted.');

    $scripts = file_get_contents(__DIR__ . '/../assets/scripts.js');
    workflowAssert(strpos($scripts, 'requestSequence') !== false
        && strpos($scripts, 'json.query === q') !== false
        && strpos($scripts, 'q.trim().length < 2') !== false,
        'Search request lifecycle guards are missing.');
    workflowAssert(strpos($scripts, 'sessionStorage.setItem') !== false
        && strpos($scripts, 'daytona-order-decision:open') !== false
        && strpos($scripts, "prompt(promptLabel)") === false,
        'Dialog draft persistence or prompt removal is missing.');
    $manager = file_get_contents(__DIR__ . '/../managerportal.php');
    workflowAssert(strpos($manager, 'hash_equals((string)$_SESSION[\'manager_csrf\'], $csrfToken)') !== false
        && strpos($manager, "if (isset(\$_GET['approve_order']) || isset(\$_GET['reject_order']))") !== false
        && strpos($manager, "isset(\$_POST['retry_email_log'])") !== false
        && strpos($manager, "'emails'") !== false,
        'Manager decision/email CSRF and POST routing enforcement is missing.');
    $checkout = file_get_contents(__DIR__ . '/../checkout.php');
    workflowAssert(strpos($checkout, 'formatCustomerIdentity($orderCustomer)') !== false,
        'Checkout notification did not use the combined customer/business identity.');

    echo "Search and order workflow regression checks passed.\n";
} finally {
    $db = null;
    workflowRemoveFixture($fixture);
}

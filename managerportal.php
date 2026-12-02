<?php
// Manager Portal: allows office managers to manage orders, customers and products.
// All header() redirects occur before any HTML is sent to avoid "headers already sent" warnings.

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/categories.php';

// Start the session if it hasn't been started yet
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Set a default page title; header.php will use this value when included
$title = 'Manager Portal';

// Placeholder for login error messages
$loginError = '';

// If the admin is not logged in, handle login attempts
if (!isset($_SESSION['admin'])) {
    // If a login attempt is being made, validate the password
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        // Limit password length to a reasonable cap to avoid abuse while
        // preserving the user's intended value. Do not trim as whitespace
        // may be meaningful for passwords.
        $password = (string)($_POST['password'] ?? '');
        if (strlen($password) > 256) {
            $password = substr($password, 0, 256);
        }
        $db = getDb();
        $stmt = $db->query('SELECT password_hash FROM admin LIMIT 1');
        $hash = $stmt->fetchColumn();
        if ($hash && password_verify($password, $hash)) {
            // Successful login: set session and redirect to self
            $_SESSION['admin'] = true;
            header('Location: managerportal.php');
            exit;
        } else {
            $loginError = 'Incorrect password.';
        }
    }
    // Not logged in: show login form.  Include header now that no redirects remain.
    require_once __DIR__ . '/includes/header.php';
    ?>
    <h2>Office Manager Login</h2>
    <?php if ($loginError): ?>
        <p class="error"><?php echo htmlspecialchars($loginError); ?></p>
    <?php endif; ?>
    <form method="post" action="">
        <p>Password: <input type="password" name="password" required class="search-variant"></p>
        <p><button type="submit">Login</button></p>
    </form>
    <?php
    include __DIR__ . '/includes/footer.php';
    return;
}

// Admin is logged in: handle all state-changing actions BEFORE sending any HTML
if (empty($_SESSION['manager_csrf'])) {
    $_SESSION['manager_csrf'] = bin2hex(random_bytes(24));
}

$managerSections = ['orders', 'customers', 'products', 'categories', 'emails'];
$requestedSection = strtolower(trim((string)($_POST['section'] ?? $_GET['section'] ?? 'orders')));
$managerSection = in_array($requestedSection, $managerSections, true) ? $requestedSection : 'orders';

function managerPortalUrl(string $section, array $params = [], string $fragment = ''): string
{
    $params = ['section' => $section] + $params;
    return 'managerportal.php?' . http_build_query($params) . ($fragment !== '' ? '#' . rawurlencode($fragment) : '');
}

function managerDecisionResponse(array $result, bool $ajax): void
{
    if ($ajax) {
        http_response_code((int)$result['http_status']);
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }
    $_SESSION['manager_notice'] = [
        'success' => !empty($result['success']),
        'message' => (string)$result['message'],
    ];
    header('Location: ' . managerPortalUrl('orders'));
    exit;
}

if (isset($_GET['email_detail'])) {
    $email = getEmailLogById((int)$_GET['email_detail']);
    header('Content-Type: application/json');
    if (!$email) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Email log not found.']);
    } else {
        echo json_encode(['success' => true, 'email' => $email]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['retry_email_log'])) {
    $ajax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $csrfToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)$_SESSION['manager_csrf'], $csrfToken)) {
        $retryResult = [
            'success' => false,
            'message' => 'Your manager session expired. Refresh the page and try again.',
            'http_status' => 403,
        ];
    } else {
        $retryResult = retryFailedEmailLog((int)$_POST['retry_email_log']);
    }
    if ($ajax) {
        http_response_code((int)$retryResult['http_status']);
        header('Content-Type: application/json');
        echo json_encode($retryResult);
        exit;
    }
    $_SESSION['email_retry_notice'] = $retryResult;
    $emailReturnParams = array_filter([
        'email_q' => normalizeScalar($_POST['email_q'] ?? '', 254, ''),
        'email_event' => normalizeScalar($_POST['email_event'] ?? '', 64, ''),
        'email_status' => normalizeScalar($_POST['email_status'] ?? '', 16, ''),
        'email_page' => max(1, (int)($_POST['email_page'] ?? 1)),
    ], function ($value) { return $value !== '' && $value !== 1; });
    header('Location: ' . managerPortalUrl('emails', $emailReturnParams));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['order_decision'])) {
    $ajax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $csrfToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)$_SESSION['manager_csrf'], $csrfToken)) {
        managerDecisionResponse([
            'success' => false,
            'transitioned' => false,
            'idempotent' => false,
            'message' => 'Your manager session expired. Refresh the page and try again.',
            'http_status' => 403,
        ], $ajax);
    }

    $orderId = (int)($_POST['order_id'] ?? 0);
    $decision = (string)($_POST['order_decision'] ?? '');
    $decision = $decision === 'approve' ? 'Approved' : ($decision === 'reject' ? 'Rejected' : '');
    if ($orderId <= 0 || $decision === '') {
        managerDecisionResponse([
            'success' => false,
            'transitioned' => false,
            'idempotent' => false,
            'message' => 'Invalid order decision.',
            'http_status' => 422,
        ], $ajax);
    }
    $note = normalizeScalar($_POST['manager_note'] ?? '', 1024, '');
    $requestToken = normalizeScalar($_POST['request_token'] ?? '', 64, '');
    try {
        $decisionResult = updateOrderStatus($orderId, $decision, $note, $requestToken);
    } catch (Throwable $e) {
        $errorRef = substr(hash('sha256', (string)$orderId . ':' . microtime(true)), 0, 8);
        error_log('manager order decision error [' . $errorRef . ']: ' . $e->getMessage());
        $decisionResult = [
            'success' => false,
            'transitioned' => false,
            'idempotent' => false,
            'message' => 'The order decision could not be saved. Contact support with reference ' . $errorRef . '.',
            'http_status' => 500,
        ];
    }
    managerDecisionResponse($decisionResult, $ajax);
}

// Handle bulk verify/unverify/delete for customers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Bulk verify selected unverified customers
    if (isset($_POST['bulk_verify']) && !empty($_POST['unverified_ids'])) {
        foreach ($_POST['unverified_ids'] as $id) {
            setCustomerVerifiedStatus((int)$id, true);
        }
        header('Location: ' . managerPortalUrl('customers'));
        exit;
    }
    // Bulk unverify selected verified customers
    if (isset($_POST['bulk_unverify']) && !empty($_POST['verified_ids'])) {
        foreach ($_POST['verified_ids'] as $id) {
            setCustomerVerifiedStatus((int)$id, false);
        }
        header('Location: ' . managerPortalUrl('customers'));
        exit;
    }
    // Bulk delete selected verified customers
    if (isset($_POST['bulk_delete_verified']) && !empty($_POST['verified_ids'])) {
        $ids = array_map('intval', $_POST['verified_ids']);
        $db = getDb();
        $in  = str_repeat('?,', count($ids) - 1) . '?';
        $stmt = $db->prepare("DELETE FROM customers WHERE id IN ($in) AND is_verified = 1");
        $stmt->execute($ids);
        header('Location: ' . managerPortalUrl('customers'));
        exit;
    }
}
// Handle mass delete of unverified customers
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mass_delete_unverified'])) {
    $ids = array_map('intval', $_POST['unverified_ids'] ?? []);
    if ($ids) {
        $db = getDb();
        $in  = str_repeat('?,', count($ids) - 1) . '?';
        $stmt = $db->prepare("DELETE FROM customers WHERE id IN ($in) AND is_verified = 0");
        $stmt->execute($ids);
    }
    header('Location: ' . managerPortalUrl('customers'));
    exit;
}
// Handle customer verification/unverification
if (isset($_GET['verify_customer'])) {
    $custId = (int)$_GET['verify_customer'];
    setCustomerVerifiedStatus($custId, true);
    header('Location: ' . managerPortalUrl('customers'));
    exit;
}
if (isset($_GET['unverify_customer'])) {
    $custId = (int)$_GET['unverify_customer'];
    setCustomerVerifiedStatus($custId, false);
    header('Location: ' . managerPortalUrl('customers'));
    exit;
}

if (isset($_GET['approve_order']) || isset($_GET['reject_order'])) {
    http_response_code(405);
    header('Allow: POST');
    exit('Order decisions must be submitted with the manager confirmation form.');
}

if (isset($_SESSION['manager_notice'])) {
    $managerDecisionNotice = $_SESSION['manager_notice'];
    unset($_SESSION['manager_notice']);
} else {
    $managerDecisionNotice = null;
}

// Archive or unarchive orders
if (isset($_GET['archive_order'])) {
    $orderId = (int)$_GET['archive_order'];
    archiveOrder($orderId, true);
    // Preserve the view parameter when redirecting
    $filterParams = isset($_GET['filter']) ? ['filter' => (string)$_GET['filter']] : [];
    header('Location: ' . managerPortalUrl('orders', $filterParams, 'order-' . $orderId));
    exit;
}
if (isset($_GET['unarchive_order'])) {
    $orderId = (int)$_GET['unarchive_order'];
    archiveOrder($orderId, false);
    $filterParams = isset($_GET['filter']) ? ['filter' => (string)$_GET['filter']] : [];
    header('Location: ' . managerPortalUrl('orders', $filterParams, 'order-' . $orderId));
    exit;
}

// Delete a customer
if (isset($_GET['delete_customer'])) {
    $custId = (int)$_GET['delete_customer'];
    deleteCustomer($custId);
    // After deletion stay on same view
    $viewParams = isset($_GET['view']) ? ['view' => (string)$_GET['view']] : [];
    header('Location: ' . managerPortalUrl('customers', $viewParams));
    exit;
}

// Delete a product
if (isset($_GET['delete_product'])) {
    $prodId = (int)$_GET['delete_product'];
    deleteProduct($prodId);
    header('Location: ' . managerPortalUrl('products'));
    exit;
}

// Toggle deal flag for a product (GET action for simplicity)
if (isset($_GET['toggle_deal'])) {
    $prodId = (int)$_GET['toggle_deal'];
    $db = getDb();
    try {
        // Ensure column exists; for MySQL ensure helper already runs at connect, SQLite migration covers others.
        $row = getProductById($prodId);
        if ($row) {
            $newVal = (!empty($row['deal']) && (int)$row['deal'] === 1) ? 0 : 1;
            if ($newVal === 0) {
                // Clearing a deal also clears any temporary deal_price
                $stmt = $db->prepare('UPDATE products SET deal = 0, deal_price = NULL WHERE id = :id');
                $stmt->execute([':id' => $prodId]);
            } else {
                $stmt = $db->prepare('UPDATE products SET deal = 1 WHERE id = :id');
                $stmt->execute([':id' => $prodId]);
            }
        }
    } catch (Exception $e) {
        error_log('toggle_deal error: ' . $e->getMessage());
    }
    invalidateProductsCache();
    header('Location: ' . managerPortalUrl('products'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_visibility'])) {
    $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $respond = function (bool $success, array $data = [], int $status = 200) use ($isAjax): void {
        if (!$isAjax) return;
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(['success' => $success] + $data);
        exit;
    };
    $csrfToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)$_SESSION['manager_csrf'], $csrfToken)) {
        $respond(false, ['error' => 'Your session expired. Refresh the page and try again.'], 403);
        http_response_code(403);
        exit('Invalid request token.');
    }
    $productId = (int)$_POST['toggle_visibility'];
    if ($productId <= 0) {
        $respond(false, ['error' => 'Invalid product.'], 422);
    }
    try {
        $db = getDb();
        ensureProductVisibilitySchema($db);
        $stmt = $db->prepare('UPDATE products SET is_hidden = CASE WHEN is_hidden = 1 THEN 0 ELSE 1 END WHERE id = :id');
        $stmt->execute([':id' => $productId]);
        $state = $db->prepare('SELECT is_hidden FROM products WHERE id = :id');
        $state->execute([':id' => $productId]);
        $isHidden = $state->fetchColumn();
        if ($isHidden === false) {
            $respond(false, ['error' => 'Product not found.'], 404);
        }
        invalidateProductsCache();
        $respond(true, ['is_hidden' => (bool)$isHidden]);
    } catch (Throwable $error) {
        error_log('toggle_visibility error: ' . $error->getMessage());
        $respond(false, ['error' => 'Visibility could not be updated. Verify the products database schema and permissions.'], 500);
    }
    header('Location: ' . managerPortalUrl('products'));
    exit;
}

// Handle POST actions for saving products, adding products, and saving customers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Save products
    if (isset($_POST['save_products'])) {
        $db = getDb();
        $driver = 'unknown';
        try { $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME); } catch (Exception $_) {}

        // Prefer JSON payload to bypass PHP max_input_vars limits
        $updates = [];
        if (!empty($_POST['products_json'])) {
            $decoded = json_decode((string)$_POST['products_json'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $idStr => $vals) {
                    $id = (int)$idStr;
                    if ($id <= 0) continue;
                    $name = normalizeScalar((string)($vals['name'] ?? ''), 128, '');
                    $desc = normalizeScalar((string)($vals['description'] ?? ''), 512, '');
                    $num = (string)($vals['price'] ?? '0');
                    $num = str_replace([',', ' '], '', $num);
                    if (!preg_match('/^-?\d*(?:\.\d+)?$/', $num)) { $num = '0'; }
                    $price = number_format((float)$num, 2, '.', '');
                    $updates[$id] = ['name' => $name, 'description' => $desc, 'price' => $price];
                }
            }
        } else {
            // Fallback: build updates from individual inputs (may be truncated by max_input_vars)
            foreach ($_POST as $key => $val) {
                if (!is_string($key)) continue;
                if (preg_match('/^(name|desc|price)_(\d+)$/', $key, $m)) {
                    $field = $m[1];
                    $id = (int)$m[2];
                    if ($id <= 0) continue;
                    if (!isset($updates[$id])) $updates[$id] = ['name' => null, 'description' => null, 'price' => null];
                    if ($field === 'name') {
                        $updates[$id]['name'] = normalizeScalar((string)$val, 128, '');
                    } elseif ($field === 'desc') {
                        $updates[$id]['description'] = normalizeScalar((string)$val, 512, '');
                    } elseif ($field === 'price') {
                        $num = (string)$val;
                        $num = str_replace([',', ' '], '', $num);
                        if (!preg_match('/^-?\d*(?:\.\d+)?$/', $num)) { $num = '0'; }
                        $updates[$id]['price'] = number_format((float)$num, 2, '.', '');
                    }
                }
            }
        }

        if (!empty($updates)) {
            // Start transaction where supported
            $inTx = false;
            try { $db->beginTransaction(); $inTx = true; } catch (Exception $_) {}

            $stmt = $db->prepare('UPDATE products SET name = :name, description = :description, price = :price WHERE id = :id');
            $findCurrentName = $db->prepare('SELECT name FROM products WHERE id = :id');
            $updatedCount = 0;
            foreach ($updates as $id => $vals) {
                $name = (string)($vals['name'] ?? '');
                $desc = (string)($vals['description'] ?? '');
                $price = (string)($vals['price'] ?? '0.00');
                $findCurrentName->execute([':id' => (int)$id]);
                $oldName = (string)($findCurrentName->fetchColumn() ?: '');
                $stmt->execute([':id' => (int)$id, ':name' => $name, ':description' => $desc, ':price' => $price]);
                if ($oldName !== '' && $oldName !== $name) renameProductImagesSku($oldName, $name, $db);
                $updatedCount += (int)$stmt->rowCount();
            }
            if ($inTx) { try { $db->commit(); } catch (Exception $_) {} }
            error_log('saveProducts: direct updates executed for ' . count($updates) . ' products; rows affected=' . $updatedCount);
        }

        // Invalidate caches and force a fresh reload
        invalidateProductsCache();
        $cacheFile = __DIR__ . '/data/cache_products.json';
        if (file_exists($cacheFile)) { @unlink($cacheFile); }

        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Location: ' . managerPortalUrl('products', ['updated' => time(), 'nocache' => mt_rand()]));
        exit;
    }
    // Add a new product
    if (isset($_POST['add_product'])) {
        $name = normalizeScalar($_POST['name'] ?? '', 128, '');
        $desc = normalizeScalar($_POST['description'] ?? '', 512, '');
        $price = (float)($_POST['price'] ?? 0.0);
        if ($name !== '') {
            saveProduct(['name' => $name, 'description' => $desc, 'price' => $price]);
        }
    header('Location: ' . managerPortalUrl('products'));
        exit;
    }
    // Save customer changes
    if (isset($_POST['save_customers'])) {
        $customers = getAllCustomers();
        foreach ($customers as $cust) {
            $id = (int)$cust['id'];
            $nameField = 'c_name_' . $id;
            $bizField = 'c_business_' . $id;
            $phoneField = 'c_phone_' . $id;
            $emailField = 'c_email_' . $id;
            $billField = 'c_bill_' . $id;
            $shipField = 'c_ship_' . $id;
            if (isset($_POST[$nameField], $_POST[$emailField])) {
                // Expect discrete billing/shipping components named per-row
                // e.g. c_bill_line1_123, c_bill_city_123 etc. If manager UI
                // still posts a single legacy field, it will be ignored.
                $billing_line1 = normalizeScalar($_POST['c_bill_line1_' . $id] ?? '', 255, '');
                $billing_line2 = normalizeScalar($_POST['c_bill_line2_' . $id] ?? '', 255, '');
                $billing_city = normalizeScalar($_POST['c_bill_city_' . $id] ?? '', 128, '');
                $billing_state = normalizeScalar($_POST['c_bill_state_' . $id] ?? '', 64, '');
                $billing_postal_code = normalizeScalar($_POST['c_bill_postal_' . $id] ?? '', 32, '');
                $shipping_line1 = normalizeScalar($_POST['c_ship_line1_' . $id] ?? '', 255, '');
                $shipping_line2 = normalizeScalar($_POST['c_ship_line2_' . $id] ?? '', 255, '');
                $shipping_city = normalizeScalar($_POST['c_ship_city_' . $id] ?? '', 128, '');
                $shipping_state = normalizeScalar($_POST['c_ship_state_' . $id] ?? '', 64, '');
                $shipping_postal_code = normalizeScalar($_POST['c_ship_postal_' . $id] ?? '', 32, '');
                updateCustomer($id, [
                    'name' => normalizeScalar($_POST[$nameField] ?? '', 128, ''),
                    'business_name' => normalizeScalar($_POST[$bizField] ?? '', 128, ''),
                    'phone' => normalizeScalar($_POST[$phoneField] ?? '', 32, ''),
                    'email' => normalizeScalar($_POST[$emailField] ?? '', 254, ''),
                    'billing_street' => $billing_line1,
                    'billing_street2' => $billing_line2,
                    'billing_city' => $billing_city,
                    'billing_state' => $billing_state,
                    'billing_zip' => $billing_postal_code,
                    'shipping_street' => $shipping_line1,
                    'shipping_street2' => $shipping_line2,
                    'shipping_city' => $shipping_city,
                    'shipping_state' => $shipping_state,
                    'shipping_zip' => $shipping_postal_code
                ]);
            }
        }
        header('Location: ' . managerPortalUrl('customers'));
        exit;
    }
    // Save deal prices for active deals
    if (isset($_POST['save_deal_prices'])) {
        $db = getDb();
        $updates = [];
        foreach ($_POST as $key => $val) {
            if (!is_string($key)) continue;
            if (preg_match('/^deal_price_(\d+)$/', $key, $m)) {
                $id = (int)$m[1];
                $num = (string)$val;
                $num = str_replace([',', ' '], '', $num);
                if (!preg_match('/^-?\d*(?:\.\d+)?$/', $num)) { $num = ''; }
                $price = $num !== '' ? number_format((float)$num, 2, '.', '') : null;
                $updates[$id] = $price;
            }
        }
        if (!empty($updates)) {
            $stmt = $db->prepare('UPDATE products SET deal_price = :dp WHERE id = :id');
            foreach ($updates as $id => $dp) {
                $stmt->bindValue(':id', (int)$id, PDO::PARAM_INT);
                if ($dp === null) { $stmt->bindValue(':dp', null, PDO::PARAM_NULL); }
                else { $stmt->bindValue(':dp', (string)$dp, PDO::PARAM_STR); }
                $stmt->execute();
            }
            invalidateProductsCache();
        }
        header('Location: ' . managerPortalUrl('products', ['updated' => time()]));
        exit;
    }
}

// At this point all actions are complete. Load only the selected work area.
$filter = isset($_GET['filter']) ? strtolower(trim((string)$_GET['filter'])) : 'all';
if (!in_array($filter, ['all', 'pending', 'approved', 'rejected', 'archived'], true)) $filter = 'all';
$orders = [];
$unverifiedCustomers = [];
$verifiedCustomers = [];
$products = [];
$categoryTree = [];
$categoryStatus = ['unassigned' => [], 'stale' => []];
$categoryAssignments = [];
$inventoryCategoryNotice = '';
$inventoryManagerNotice = '';
$inventoryManagerNoticeError = false;
$inventoryBackupAvailable = false;
$inventoryBackupDate = '';
$emailFilters = ['q' => '', 'event_type' => '', 'status' => ''];
$emailPage = 1;
$emailResult = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1];
$emailRetryNotice = null;

if ($managerSection === 'orders') {
    $orders = getAllOrders(false, $filter === 'archived');
    if ($filter !== 'archived' && $filter !== 'all') {
        $orders = array_values(array_filter($orders, function (array $order) use ($filter): bool {
            return strcasecmp((string)($order['status'] ?? ''), $filter) === 0;
        }));
    }
} elseif ($managerSection === 'customers') {
    $unverifiedCustomers = getCustomersByVerified(false);
    $verifiedCustomers = getCustomersByVerified(true);
} elseif ($managerSection === 'products' || $managerSection === 'categories') {
    $db = getDb();
    if ($managerSection === 'products' && (isset($_GET['updated']) || isset($_GET['nocache']))) {
        invalidateProductsCache();
        $cacheFile = __DIR__ . '/data/cache_products.json';
        if (file_exists($cacheFile)) unlink($cacheFile);
    }
    $products = getAllProductsFresh();

    if ($managerSection === 'products') {
        $inventoryManagerNotice = (string)($_SESSION['inventory_manager_notice'] ?? $_SESSION['inventory_category_notice'] ?? '');
        $inventoryManagerNoticeError = !empty($_SESSION['inventory_manager_notice_error']);
        unset($_SESSION['inventory_manager_notice'], $_SESSION['inventory_manager_notice_error'], $_SESSION['inventory_category_notice']);
        $inventoryBackupPath = __DIR__ . '/data/inventory.previous.json';
        $inventoryBackupAvailable = is_readable($inventoryBackupPath);
        if ($inventoryBackupAvailable) {
            $inventoryBackupTimestamp = filemtime($inventoryBackupPath);
            $inventoryBackupDate = $inventoryBackupTimestamp === false ? '' : date('n/j/Y g:i A', $inventoryBackupTimestamp);
        }
    } elseif ($managerSection === 'categories') {
        $inventoryCategoryNotice = (string)($_SESSION['inventory_category_notice'] ?? '');
        unset($_SESSION['inventory_category_notice']);
        $assignmentRows = [];
        $categoryNoticeSuffix = 'Category controls are temporarily unavailable. Verify the category tables and database permissions.';
        try {
            $categoryTree = getCategoryTree(true);
            $categoryStatus = getCategoryAssignmentStatus();
            $assignmentRows = $db->query('SELECT category_id, product_sku FROM category_product_assignments ORDER BY category_id, sort_order, product_sku')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            try { $categoryErrorRef = bin2hex(random_bytes(4)); } catch (Throwable $_) { $categoryErrorRef = substr(md5(uniqid('', true)), 0, 8); }
            error_log('managerportal category load error [' . $categoryErrorRef . ']: ' . $e->getMessage());
            $inventoryCategoryNotice = trim($inventoryCategoryNotice . ' ' . $categoryNoticeSuffix . ' Error ' . $categoryErrorRef . ': ' . $e->getMessage());
        }
        foreach ($assignmentRows as $assignmentRow) {
            $categoryAssignments[(int)$assignmentRow['category_id']][] = (string)$assignmentRow['product_sku'];
        }
    }
} elseif ($managerSection === 'emails') {
    $emailFilters = [
        'q' => normalizeScalar($_GET['email_q'] ?? '', 254, ''),
        'event_type' => normalizeScalar($_GET['email_event'] ?? '', 64, ''),
        'status' => normalizeScalar($_GET['email_status'] ?? '', 16, ''),
    ];
    $emailPage = max(1, (int)($_GET['email_page'] ?? 1));
    $emailResult = getEmailLogs($emailFilters, $emailPage, 25);
    $emailRetryNotice = $_SESSION['email_retry_notice'] ?? null;
    unset($_SESSION['email_retry_notice']);
}

$categoryManagerData = [
    'groups' => $categoryTree,
    'products' => array_map(function (array $product): array {
        return ['name' => (string)$product['name'], 'description' => (string)($product['description'] ?? '')];
    }, $products),
    'assignments' => $categoryAssignments,
    'unassigned' => array_map(function (array $product): string { return (string)$product['name']; }, $categoryStatus['unassigned']),
    'stale' => $categoryStatus['stale'],
    'csrf' => (string)$_SESSION['manager_csrf'],
];

// Whether we're showing archived orders (used by the toggle link below)
$showArchived = ($filter === 'archived');

// Include the header now that no further redirects will occur
require_once __DIR__ . '/includes/header.php';
?>

<nav class="manager-subnav" aria-label="Manager portal sections">
    <div class="manager-subnav-inner">
        <?php foreach (['orders' => 'Orders', 'customers' => 'Customers', 'products' => 'Products', 'categories' => 'Categories', 'emails' => 'Emails'] as $sectionKey => $sectionLabel): ?>
            <a href="<?= htmlspecialchars(managerPortalUrl($sectionKey)) ?>"<?= $managerSection === $sectionKey ? ' class="is-active" aria-current="page"' : '' ?>><?= htmlspecialchars($sectionLabel) ?></a>
        <?php endforeach; ?>
    </div>
</nav>

<h2>Manager Portal</h2>

<!-- Toolbar removed; Update Inventory button moved to Products section -->

<?php if ($managerSection === 'products' && isset($_GET['updated']) && !isset($_GET['inventory'])): ?>
    <div style="margin:10px 0; padding:10px; background:#e7f5ff; border:1px solid #b3e0ff; border-radius:6px; color:#0b5ed7;">
        Product changes saved at <?php echo htmlspecialchars(date('n/j/Y g:i:s A')); ?>.
    </div>
<?php endif; ?>

<?php if ($managerSection === 'orders'): ?>
<section id="orders-section">
    <h3>Orders</h3>
    <?php if ($managerDecisionNotice): ?>
        <div class="order-decision-notice<?= !empty($managerDecisionNotice['success']) ? '' : ' is-error' ?>" role="status">
            <?= htmlspecialchars((string)($managerDecisionNotice['message'] ?? '')) ?>
        </div>
    <?php endif; ?>
    <?php
        // Friendly heading describing which list is shown
        $filterLabels = [
            'all' => 'All Orders',
            'pending' => 'Pending Orders',
            'approved' => 'Approved Orders',
            'rejected' => 'Rejected Orders',
            'archived' => 'Archived Orders'
        ];
    ?>
    <div style="margin-bottom:6px;font-weight:700;">Showing: <?php echo htmlspecialchars($filterLabels[$filter] ?? 'Orders'); ?></div>

    <div style="margin-bottom:8px; display:flex; gap:8px; flex-wrap:wrap;">
        <?php
            // Define label and colors for each filter button
            $filters = [
                'all' => ['label' => 'Show All', 'bg' => '#f0f0f0', 'color' => '#000'],
                'pending' => ['label' => 'Show Pending', 'bg' => '#ffc107', 'color' => '#000'],
                'approved' => ['label' => 'Show Approved', 'bg' => '#198754', 'color' => '#fff'],
                'rejected' => ['label' => 'Show Rejected', 'bg' => '#dc3545', 'color' => '#fff'],
                'archived' => ['label' => 'Show Archived', 'bg' => '#0d6efd', 'color' => '#fff']
            ];
            foreach ($filters as $key => $meta) {
                $isActive = ($filter === $key);
                $bg = $meta['bg'];
                $color = $meta['color'];
                // Non-active buttons get a drop shadow to appear raised; active button looks "pressed" (no shadow + slight translate)
                $shadow = $isActive ? '' : 'box-shadow:0 6px 18px rgba(0,0,0,0.12);';
                $pressed = $isActive ? 'transform:translateY(1px);' : '';
                $url = managerPortalUrl('orders', ['filter' => $key]);
                echo '<a href="' . htmlspecialchars($url) . '" style="padding:8px 12px;border-radius:6px;text-decoration:none;font-weight:600; background:' . $bg . '; color:' . $color . '; ' . $shadow . ' ' . $pressed . '">' . htmlspecialchars($meta['label']) . '</a>';
            }
        ?>
    </div>
    <?php foreach ($orders as $order): ?>
    <?php $isCollapsed = $showArchived ? true : false; ?>
    <?php $customerIdentity = formatCustomerIdentity($order); ?>
    <div id="order-<?php echo $order['id']; ?>" class="order-group<?php echo $isCollapsed ? ' is-collapsed' : ''; ?>">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
    <div><strong>Order #<?php echo $order['id']; ?></strong> — <?php echo htmlspecialchars(date('n/j/Y g:i A', strtotime($order['created_at']))); ?><?php if (!empty($order['po_number'])): ?> <span class="order-po">PO: <?php echo htmlspecialchars($order['po_number']); ?></span><?php endif; ?> by <?php echo htmlspecialchars($customerIdentity !== '' ? $customerIdentity : 'Unknown'); ?></div>
        <div><span class="order-toggle" role="button" tabindex="0" aria-expanded="<?php echo $isCollapsed ? 'false' : 'true'; ?>" data-order="<?php echo $order['id']; ?>" data-collapsed="<?php echo $isCollapsed ? '1' : '0'; ?>" style="cursor:pointer;color:#0d6efd;font-weight:600;"><?php echo $isCollapsed ? 'Expand' : 'Collapse'; ?></span></div>
    </div>
    <table class="admin-table order-items" data-order="<?php echo $order['id']; ?>" style="<?php echo $isCollapsed ? 'display:none;' : ''; ?>">
        <tr>
            <th>ID</th>
            <th>Date</th>
            <th>Customer</th>
            <th>SKU</th>
            <th>Description</th>
            <th>Quantity</th>
            <th class="numeric">Rate</th>
            <th class="numeric">Price</th>
            <th>Status</th>
            <th>Actions</th>
        </tr>
        <?php
            $items = getOrderItems((int)$order['id']);
            $orderTotal = 0.0;
        ?>
        <?php if (!empty($items)): ?>
            <?php $firstItem = true; foreach ($items as $it): ?>
                <?php
                    // Prefer snapshot fields saved with the order item to prevent
                    // historical orders from changing when products are updated.
                    $qty = (int)$it['quantity'];
                    $sku = htmlspecialchars($it['product_name'] ?? '');
                    $pricePerUnit = isset($it['product_price']) ? (float)$it['product_price'] : null;
                    if ($sku === '' || $pricePerUnit === null) {
                        $prod = getProductById((int)$it['product_id']);
                        if ($prod) {
                            $sku = htmlspecialchars($prod['name']);
                            $desc = htmlspecialchars($prod['description'] ?? $prod['name']);
                            $pricePerUnit = (float)$prod['price'];
                        } else {
                            $sku = 'Unknown item';
                            $desc = 'Unknown product';
                            $pricePerUnit = 0.0;
                        }
                    } else {
                        $desc = htmlspecialchars($it['product_description'] ?? $it['product_name']);
                    }
                    $rate = $pricePerUnit;
                    $price = $rate * $qty;
                    $orderTotal += $price;
                ?>
                <tr>
                    <?php if ($firstItem): ?>
                        <td><?php echo $order['id']; ?></td>
                        <td><?php echo htmlspecialchars(date('n/j/Y g:i A', strtotime($order['created_at']))); ?></td>
                        <td><?php echo htmlspecialchars($customerIdentity !== '' ? $customerIdentity : 'Unknown'); ?></td>
                    <?php else: ?>
                        <td></td>
                        <td></td>
                        <td></td>
                    <?php endif; ?>
                    <td><?php echo $sku; ?></td>
                    <td><?php echo $desc; ?></td>
                    <td class="numeric"><?php echo $qty; ?></td>
                    <td class="numeric">$<?php echo number_format($rate, 2); ?></td>
                    <td class="numeric">$<?php echo number_format($price, 2); ?></td>
                    <td></td>
                    <td></td>
                </tr>
                <?php $firstItem = false; ?>
            <?php endforeach; ?>
            <tr class="order-total-row">
                <td colspan="7" style="text-align:right"><strong>Total:</strong></td>
                <td class="numeric"><strong>$<?php echo number_format($orderTotal, 2); ?></strong></td>
                        <td><?php echo htmlspecialchars($order['status']); ?></td>
                <td>
                    <?php
                        // Preserve the current filter in action links so returning view is consistent
                        $filterParam = $filter ? '&filter=' . urlencode($filter) : '';
                    ?>
                    <?php if (strcasecmp((string)$order['status'], 'Pending') === 0): ?>
                        <button type="button" class="action-btn action-approve small"
                                data-order-id="<?php echo (int)$order['id']; ?>"
                                data-order-decision="approve">Approve</button>
                        <button type="button" class="action-btn action-reject small"
                                data-order-id="<?php echo (int)$order['id']; ?>"
                                data-order-decision="reject">Reject</button>
                    <?php endif; ?>
                    <?php if (!empty($order['archived']) && $order['archived'] == 1): ?>
                        <a class="action-btn action-unarchive small" href="?section=orders&amp;unarchive_order=<?php echo $order['id']; ?><?php echo $filterParam; ?>">Unarchive</a>
                    <?php else: ?>
                        <a class="action-btn action-archive small" href="?section=orders&amp;archive_order=<?php echo $order['id']; ?><?php echo $filterParam; ?>">Archive</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php else: ?>
            <tr><td colspan="10">No items for order #<?php echo $order['id']; ?></td></tr>
        <?php endif; ?>
    </table>
    </div>
    <?php endforeach; ?>
    <dialog class="order-decision-dialog" id="orderDecisionDialog" aria-labelledby="orderDecisionTitle">
        <form id="orderDecisionForm" method="post" action="managerportal.php">
            <input type="hidden" name="section" value="orders">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$_SESSION['manager_csrf']) ?>">
            <input type="hidden" name="order_id" id="orderDecisionId">
            <input type="hidden" name="order_decision" id="orderDecisionValue">
            <input type="hidden" name="request_token" id="orderDecisionRequestToken">
            <div class="order-decision-dialog-head">
                <div>
                    <h4 id="orderDecisionTitle">Confirm order decision</h4>
                    <p id="orderDecisionSummary"></p>
                </div>
                <button type="button" class="order-decision-close" aria-label="Close order decision dialog">&times;</button>
            </div>
            <label class="order-decision-label" for="orderDecisionNote">Additional information</label>
            <textarea id="orderDecisionNote" name="manager_note" rows="5" maxlength="1024"></textarea>
            <div class="order-decision-notice" id="orderDecisionFeedback" role="status" hidden></div>
            <div class="order-decision-actions">
                <button type="button" class="action-btn small order-decision-cancel">Cancel</button>
                <button type="submit" class="action-btn small" id="orderDecisionSubmit">Confirm</button>
            </div>
        </form>
    </dialog>
    <script>
    // Order collapse/expand toggler; archived view starts collapsed
    (function(){
        function toggleOrder(orderId, force){
            var table = document.querySelector('table.order-items[data-order="' + orderId + '"]');
            var toggle = document.querySelector('.order-toggle[data-order="' + orderId + '"]');
            if (!table || !toggle) return;
            var collapsed = toggle.getAttribute('data-collapsed') === '1';
            if (force === true) collapsed = false;
            else if (force === false) collapsed = true; // invert logic for force flags
            else collapsed = !collapsed; // normal toggle
            if (collapsed) {
                table.style.display = 'none';
                toggle.textContent = 'Expand';
                toggle.setAttribute('data-collapsed','1');
                toggle.setAttribute('aria-expanded','false');
            } else {
                table.style.display = '';
                toggle.textContent = 'Collapse';
                toggle.setAttribute('data-collapsed','0');
                toggle.setAttribute('aria-expanded','true');
            }
        }
        function onActivate(e){
            var t = e.target.closest && e.target.closest('.order-toggle');
            if (!t) return;
            var oid = t.getAttribute('data-order');
            if (!oid) return;
            toggleOrder(oid);
        }
        document.addEventListener('click', onActivate);
        document.addEventListener('keydown', function(e){ if ((e.key === 'Enter' || e.key === ' ') && e.target.classList && e.target.classList.contains('order-toggle')) { e.preventDefault(); onActivate(e); } });
    })();
    </script>
    <?php if (empty($orders)): ?>
        <p>No orders found.</p>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($managerSection === 'customers'): ?>
<section id="customers">
    <h3>Customers</h3>
    <!-- Unverified/Pending Customers (top) -->
    <h4>Unverified / Pending Customers</h4>
    <form method="post" action="" id="bulkUnverifiedForm">
        <input type="hidden" name="section" value="customers">
        <div style="margin-bottom:10px;display:flex;gap:10px;align-items:center;">
            <button type="submit" name="bulk_verify" onclick="return confirm('Verify all selected customers?');" style="background:#198754;color:#fff;padding:8px 16px;border:none;border-radius:4px;font-weight:600;">Verify Selected</button>
            <button type="submit" name="mass_delete_unverified" onclick="return confirmMassDelete();" style="background:#dc3545;color:#fff;padding:8px 16px;border:none;border-radius:4px;font-weight:600;">Delete Selected</button>
        </div>
        <div style="margin-bottom:8px;">
            <small>Sort list:</small>
            <button type="button" class="action-btn small sort-btn" data-target="unverified_table" data-sort="original">Original</button>
            <button type="button" class="action-btn small sort-btn" data-target="unverified_table" data-sort="name">Name</button>
            <button type="button" class="action-btn small sort-btn" data-target="unverified_table" data-sort="business">Business</button>
        </div>
    <table id="unverified_table" class="admin-table">
            <tr><th><input type="checkbox" id="selectAllUnverified"></th><th>Name</th><th>Business</th><th>Phone</th><th>Email</th><th>Billing</th><th>Shipping</th><th>Actions</th></tr>
            <?php foreach ($unverifiedCustomers as $cust): ?>
                <?php
                    $billDisplay = trim((
                        ($cust['billing_line1'] ?? $cust['billing_street'] ?? '') .
                        (isset($cust['billing_line2']) && $cust['billing_line2'] !== '' ? "\n" . $cust['billing_line2'] : '') .
                        (trim(($cust['billing_city'] ?? '') . ' ' . ($cust['billing_state'] ?? '') . ' ' . ($cust['billing_postal_code'] ?? $cust['billing_zip'] ?? '')) !== '' ? "\n" . trim(($cust['billing_city'] ?? '') . ' ' . ($cust['billing_state'] ?? '') . ' ' . ($cust['billing_postal_code'] ?? $cust['billing_zip'] ?? '')) : '')
                    ));
                    $shipDisplay = trim((
                        ($cust['shipping_line1'] ?? $cust['shipping_street'] ?? '') .
                        (isset($cust['shipping_line2']) && $cust['shipping_line2'] !== '' ? "\n" . $cust['shipping_line2'] : '') .
                        (trim(($cust['shipping_city'] ?? '') . ' ' . ($cust['shipping_state'] ?? '') . ' ' . ($cust['shipping_postal_code'] ?? $cust['shipping_zip'] ?? '')) !== '' ? "\n" . trim(($cust['shipping_city'] ?? '') . ' ' . ($cust['shipping_state'] ?? '') . ' ' . ($cust['shipping_postal_code'] ?? $cust['shipping_zip'] ?? '')) : '')
                    ));
                ?>
                <tr>
                    <td><input type="checkbox" name="unverified_ids[]" value="<?= $cust['id'] ?>"></td>
                    <td><?= htmlspecialchars($cust['name']) ?></td>
                    <td><?= htmlspecialchars($cust['business_name']) ?></td>
                    <td><?= htmlspecialchars($cust['phone']) ?></td>
                    <td><?= htmlspecialchars($cust['email']) ?></td>
                    <td><?= htmlspecialchars($billDisplay) ?></td>
                    <td><?= htmlspecialchars($shipDisplay) ?></td>
                    <td>
                        <a class="mgr-btn mgr-verify" href="?section=customers&amp;verify_customer=<?= $cust['id'] ?>">Verify</a>
                        <a class="mgr-btn mgr-delete" href="?section=customers&amp;delete_customer=<?= $cust['id'] ?>" onclick="return confirm('Are you sure you want to delete this customer? This will remove all of their orders.');">Delete</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($unverifiedCustomers)): ?>
                <tr><td colspan="8">No unverified customers found.</td></tr>
            <?php endif; ?>
        </table>
    </form>
    <script>
    // Select all checkboxes
    document.getElementById('selectAllUnverified').onclick = function() {
        var boxes = document.querySelectorAll('input[name="unverified_ids[]"]');
        for (var i = 0; i < boxes.length; i++) boxes[i].checked = this.checked;
    };
    function confirmMassDelete() {
        return confirm('Are you sure you want to delete all selected unverified customers? This cannot be undone.');
    }
    // Sorting utilities for customer lists
    (function(){
        // add original order index to each data row (skip header rows that use <th>)
        function annotateOriginal(tableId) {
            var t = document.getElementById(tableId);
            if (!t) return;
            var rows = t.querySelectorAll('tbody > tr');
            if (!rows.length) rows = t.querySelectorAll('tr');
            for (var i = 0; i < rows.length; i++) {
                var r = rows[i];
                // skip header rows which contain <th>
                if (r.querySelector && r.querySelector('th')) continue;
                if (!r.dataset) r.dataset = {};
                r.dataset.origIndex = r.dataset.origIndex || i;
            }
        }
        function getCellText(row, colIndex) {
            var cells = row.children;
            if (!cells || cells.length <= colIndex) return '';
            return cells[colIndex].innerText.trim().toLowerCase();
        }
        function sortTable(tableId, mode) {
            var t = document.getElementById(tableId);
            if (!t) return;
            var tbody = t.tBodies[0] || t;
            var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
            // header row may be first; ensure we sort only actual data rows (skip rows that contain <th>)
            rows = rows.filter(function(r){ if (r.querySelector && r.querySelector('th')) return false; return r.querySelector('td') !== null; });
            // determine column indices: checkbox(0), name(1), business(2)
            if (mode === 'original') {
                rows.sort(function(a,b){ return (a.dataset.origIndex||0) - (b.dataset.origIndex||0); });
            } else if (mode === 'name') {
                rows.sort(function(a,b){ return getCellText(a,1).localeCompare(getCellText(b,1)); });
            } else if (mode === 'business') {
                rows.sort(function(a,b){ return getCellText(a,2).localeCompare(getCellText(b,2)); });
            }
            // append rows in new order
            for (var i = 0; i < rows.length; i++) tbody.appendChild(rows[i]);
        }
        function setActiveButton(targetTable, mode) {
            var buttons = document.querySelectorAll('.sort-btn[data-target="' + targetTable + '"]');
            buttons.forEach(function(b){
                if (b.dataset.sort === mode) {
                    b.style.transform = 'translateY(1px)';
                    b.style.boxShadow = '';
                } else {
                    b.style.transform = '';
                    b.style.boxShadow = '0 6px 18px rgba(0,0,0,0.12)';
                }
            });
        }
        // initialize for unverified and verified
        annotateOriginal('unverified_table');
        annotateOriginal('verified_table');
        // Select all verified checkboxes
        var selectAllVerified = document.getElementById('selectAllVerified');
        if (selectAllVerified) selectAllVerified.onclick = function() {
            var boxes = document.querySelectorAll('input[name="verified_ids[]"]');
            for (var i = 0; i < boxes.length; i++) boxes[i].checked = this.checked;
        };
        // bind click handlers
        document.querySelectorAll('.sort-btn').forEach(function(btn){
                btn.addEventListener('click', function(e){
                    e.preventDefault();
                    var tableId = this.dataset.target;
                    var mode = this.dataset.sort;
                    sortTable(tableId, mode);
                    setActiveButton(tableId, mode);
                });
            });
    })();
    </script>
    <!-- Verified Customers (below) -->
    <h4>Verified Customers</h4>
    <form method="post" action="" id="bulkVerifiedForm">
        <input type="hidden" name="section" value="customers">
        <div style="margin-bottom:10px;display:flex;gap:10px;">
            <button type="submit" name="bulk_unverify" onclick="return confirm('Unverify all selected customers?');" style="background:#ffc107;color:#000;padding:8px 16px;border:none;border-radius:4px;font-weight:600;">Unverify Selected</button>
            <button type="submit" name="bulk_delete_verified" onclick="return confirm('Delete all selected verified customers? This cannot be undone.');" style="background:#dc3545;color:#fff;padding:8px 16px;border:none;border-radius:4px;font-weight:600;">Delete Selected</button>
        </div>
        <div style="margin-bottom:8px;">
            <small>Sort list:</small>
            <button type="button" class="action-btn small sort-btn" data-target="verified_table" data-sort="original">Original</button>
            <button type="button" class="action-btn small sort-btn" data-target="verified_table" data-sort="name">Name</button>
            <button type="button" class="action-btn small sort-btn" data-target="verified_table" data-sort="business">Business</button>
        </div>
        <table id="verified_table" class="admin-table">
            <tr><th><input type="checkbox" id="selectAllVerified"></th><th>Name</th><th>Business</th><th>Phone</th><th>Email</th><th>Billing</th><th>Shipping</th><th>Actions</th></tr>
            <?php foreach ($verifiedCustomers as $cust): ?>
                <?php
                    $billDisplay = trim((
                        ($cust['billing_line1'] ?? $cust['billing_street'] ?? '') .
                        (isset($cust['billing_line2']) && $cust['billing_line2'] !== '' ? "\n" . $cust['billing_line2'] : '') .
                        (trim(($cust['billing_city'] ?? '') . ' ' . ($cust['billing_state'] ?? '') . ' ' . ($cust['billing_postal_code'] ?? $cust['billing_zip'] ?? '')) !== '' ? "\n" . trim(($cust['billing_city'] ?? '') . ' ' . ($cust['billing_state'] ?? '') . ' ' . ($cust['billing_postal_code'] ?? $cust['billing_zip'] ?? '')) : '')
                    ));
                    $shipDisplay = trim((
                        ($cust['shipping_line1'] ?? $cust['shipping_street'] ?? '') .
                        (isset($cust['shipping_line2']) && $cust['shipping_line2'] !== '' ? "\n" . $cust['shipping_line2'] : '') .
                        (trim(($cust['shipping_city'] ?? '') . ' ' . ($cust['shipping_state'] ?? '') . ' ' . ($cust['shipping_postal_code'] ?? $cust['shipping_zip'] ?? '')) !== '' ? "\n" . trim(($cust['shipping_city'] ?? '') . ' ' . ($cust['shipping_state'] ?? '') . ' ' . ($cust['shipping_postal_code'] ?? $cust['shipping_zip'] ?? '')) : '')
                    ));
                ?>
                <tr>
                    <td><input type="checkbox" name="verified_ids[]" value="<?= $cust['id'] ?>"></td>
                    <td><?= htmlspecialchars($cust['name']) ?></td>
                    <td><?= htmlspecialchars($cust['business_name']) ?></td>
                    <td><?= htmlspecialchars($cust['phone']) ?></td>
                    <td><?= htmlspecialchars($cust['email']) ?></td>
                    <td><?= htmlspecialchars($billDisplay) ?></td>
                    <td><?= htmlspecialchars($shipDisplay) ?></td>
                    <td>
                        <a class="mgr-btn mgr-unverify" href="?section=customers&amp;unverify_customer=<?= $cust['id'] ?>">Unverify</a>
                        <a class="mgr-btn mgr-delete" href="?section=customers&amp;delete_customer=<?= $cust['id'] ?>" onclick="return confirm('Are you sure you want to delete this customer? This will remove all of their orders.');">Delete</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($verifiedCustomers)): ?>
                <tr><td colspan="8">No verified customers found.</td></tr>
            <?php endif; ?>
        </table>
    </form>
</section>
<?php endif; ?>

<?php if ($managerSection === 'products'): ?>
<section id="products">
    <h3>Products</h3>
    <?php
        // Derive list of active deals for display
        $activeDeals = array_values(array_filter($products, function($p){ return !empty($p['deal']); }));
    ?>
    <h4>Active Deals</h4>
        <form method="post" action="" id="dealsForm">
            <input type="hidden" name="section" value="products">
            <input type="hidden" name="save_deal_prices" value="1">
            <table class="admin-table">
                <tr><th>ID</th><th>Name</th><th>Description</th><th>Base Price</th><th>Deal Price (override)</th><th>Actions</th></tr>
                <?php foreach ($activeDeals as $d): ?>
                    <tr>
                        <td><?= (int)$d['id'] ?></td>
                        <td><?= htmlspecialchars($d['name']) ?></td>
                        <td><?= htmlspecialchars($d['description']) ?></td>
                        <td>$<?= number_format((float)$d['price'], 2) ?></td>
                        <td>
                            <input type="number" step="0.01" name="deal_price_<?= (int)$d['id'] ?>" value="<?= htmlspecialchars(isset($d['deal_price']) && $d['deal_price'] !== '' ? (string)$d['deal_price'] : '') ?>" placeholder="e.g. 9.99">
                        </td>
                        <td>
                            <a class="mgr-btn" href="?section=products&amp;toggle_deal=<?= (int)$d['id'] ?>" style="background:#dc3545;color:#fff;" onclick="return confirm('Remove this item from Deals? This will clear the deal price.');">Unset Deal</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($activeDeals)): ?>
                    <tr><td colspan="6">No active deals.</td></tr>
                <?php endif; ?>
            </table>
            <?php if (!empty($activeDeals)): ?>
                <p><button type="submit" class="proceed-btn">Save Deal Prices</button></p>
            <?php endif; ?>
        </form>
    <form method="post" action="" id="productsForm">
        <input type="hidden" name="section" value="products">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$_SESSION['manager_csrf']) ?>">
        <input type="hidden" name="save_products" value="1">
        <input type="hidden" name="products_json" id="products_json" value="">
        <table class="admin-table">
            <tr><th>ID</th><th>Name</th><th>Description</th><th>Price</th><th>Deal</th><th>Image</th><th>Actions</th></tr>
            <?php foreach ($products as $prod): ?>
                <tr>
                    <!-- Show the real product ID for clarity -->
                    <td><?php echo (int)$prod['id']; ?></td>
                    <td><input type="text" name="name_<?php echo (int)$prod['id']; ?>" value="<?php echo htmlspecialchars($prod['name']); ?>"></td>
                    <td><input type="text" name="desc_<?php echo (int)$prod['id']; ?>" value="<?php echo htmlspecialchars($prod['description']); ?>"></td>
                    <!-- Avoid number_format to prevent commas; let the browser handle display/format -->
                    <td><input type="number" step="0.01" name="price_<?php echo (int)$prod['id']; ?>" value="<?php echo htmlspecialchars((string)$prod['price']); ?>"></td>
                    <td>
                        <?php $isDeal = !empty($prod['deal']); ?>
                        <span class="deal-state"><?php echo $isDeal ? 'Active' : 'Inactive'; ?></span>
                    </td>
                    <td>
                        <?php
                            $name = (string)($prod['name'] ?? '');
                            $imgUrl = resolvePrimaryProductImage($name, true) ?? '';
                            $placeholder = '/assets/DaytonaSupplyDSlogo.png';
                            if (!is_file(__DIR__ . '/assets/DaytonaSupplyDSlogo.png')) {
                                $placeholder = '/assets/images/DaytonaSupplyDSlogo.png';
                            }
                        ?>
                        <div class="manager-product-preview" data-product-preview="<?= (int)$prod['id'] ?>" data-placeholder-url="<?= htmlspecialchars($placeholder) ?>">
                            <img src="<?= htmlspecialchars($imgUrl ?: $placeholder) ?>" alt="<?= htmlspecialchars($name) ?> primary image">
                        </div>
                    </td>
                    <td>
                        <?php $isHidden = !empty($prod['is_hidden']); ?>
                        <button type="button" class="mgr-btn mgr-visibility <?= $isHidden ? 'is-hidden' : 'is-visible' ?>" data-product-id="<?= (int)$prod['id'] ?>" title="<?= $isHidden ? 'Show this product on the storefront' : 'Hide this product from the storefront' ?>"><?= $isHidden ? 'Show' : 'Hide' ?></button>
                        <a class="mgr-btn" href="?section=products&amp;toggle_deal=<?php echo (int)$prod['id']; ?>" style="background: <?php echo $isDeal ? '#dc3545' : '#198754'; ?>; color:#fff;" onclick="return confirm('<?php echo $isDeal ? 'Unset this deal?' : 'Mark this item as a Deal?'; ?>');"><?php echo $isDeal ? 'Unset' : 'Set'; ?> Deal</a>
                        <button type="button" class="mgr-btn manager-images-button" data-product-id="<?= (int)$prod['id'] ?>" data-product-name="<?= htmlspecialchars($name) ?>">Images</button>
                        <a class="mgr-btn mgr-product-delete" href="?section=products&amp;delete_product=<?php echo (int)$prod['id']; ?>" onclick="return confirm('Delete this product?');">Delete</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($products)): ?>
                <tr><td colspan="7">No products found.</td></tr>
            <?php endif; ?>
        </table>
    <p>
        <button type="submit" class="proceed-btn">Save Product Changes</button>
    </p>
    </form>
    <dialog class="product-images-dialog" id="productImagesDialog" aria-labelledby="productImagesTitle">
        <div class="product-images-dialog-head">
            <div>
                <h4 id="productImagesTitle">Product Images</h4>
                <p id="productImagesSku"></p>
            </div>
            <button type="button" class="product-images-close" aria-label="Close image manager">&times;</button>
        </div>
        <div class="product-images-notice" id="productImagesNotice" role="status" aria-live="polite" hidden></div>
        <label class="product-images-upload" id="productImagesUpload">
            <input type="file" id="productImagesFiles" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
            <strong>Drop images here or click to upload</strong>
            <span>JPEG, PNG, WebP, or GIF; up to 5 MB each</span>
        </label>
        <div class="product-images-summary"><span id="productImagesCount">0 of 9 images</span><span>All published images are 2000 &times; 2000 JPEGs.</span></div>
        <div class="product-images-list" id="productImagesList"></div>
        <div class="product-images-empty" id="productImagesEmpty" hidden>No product images have been uploaded.</div>
    </dialog>
    <section class="inventory-manager" id="inventory-manager" aria-labelledby="inventory-manager-title">
        <div class="inventory-manager-heading">
            <div>
                <h4 id="inventory-manager-title">Update Inventory from CSV</h4>
                <p>Upload the latest export. The current inventory is kept as the single restore point.</p>
            </div>
            <?php if ($inventoryBackupAvailable): ?>
                <span class="inventory-backup-status">Restore point available<?= $inventoryBackupDate !== '' ? ' from ' . htmlspecialchars($inventoryBackupDate) : '' ?></span>
            <?php endif; ?>
        </div>
        <?php if ($inventoryManagerNotice !== ''): ?>
            <div class="inventory-manager-notice<?= $inventoryManagerNoticeError ? ' is-error' : '' ?>" role="status">
                <?= htmlspecialchars($inventoryManagerNotice) ?>
            </div>
        <?php endif; ?>
        <div class="inventory-manager-actions">
            <form method="post" action="admin/manage_inventory.php" enctype="multipart/form-data" class="inventory-upload-form" id="inventoryUploadForm">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$_SESSION['manager_csrf']) ?>">
                <input type="hidden" name="inventory_action" value="upload">
                <input type="hidden" name="MAX_FILE_SIZE" value="10485760">
                <label class="inventory-csv-dropzone" id="inventoryCsvDropzone">
                    <input type="file" name="inventory_csv" id="inventoryCsvFile" accept=".csv,text/csv" required>
                    <strong>Drop inventory CSV here</strong>
                    <span>or click to choose a file</span>
                    <small id="inventoryCsvSelection">No file selected</small>
                </label>
                <button type="submit" class="proceed-btn" id="inventoryConfirmButton" disabled>Confirm Inventory Update</button>
            </form>
            <form method="post" action="admin/manage_inventory.php" class="inventory-restore-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$_SESSION['manager_csrf']) ?>">
                <input type="hidden" name="inventory_action" value="restore">
                <button type="submit" class="proceed-btn btn-danger"<?= $inventoryBackupAvailable ? '' : ' disabled' ?> onclick="return confirm('Restore the previous inventory? The current inventory will be replaced and this restore point will be removed.');">Restore Previous Inventory</button>
                <small><?= $inventoryBackupAvailable ? 'Restores the state immediately before the latest CSV update.' : 'A restore point appears after the first CSV update.' ?></small>
            </form>
        </div>
    </section>
    <script>
    (function(){
        var form = document.getElementById('inventoryUploadForm');
        var dropzone = document.getElementById('inventoryCsvDropzone');
        var input = document.getElementById('inventoryCsvFile');
        var selection = document.getElementById('inventoryCsvSelection');
        var confirmButton = document.getElementById('inventoryConfirmButton');
        if (!form || !dropzone || !input || !selection || !confirmButton) return;

        function showSelection(){
            var file = input.files && input.files[0] ? input.files[0] : null;
            selection.textContent = file ? file.name : 'No file selected';
            confirmButton.disabled = !file;
            dropzone.classList.toggle('has-file', !!file);
        }
        ['dragenter', 'dragover'].forEach(function(eventName){
            dropzone.addEventListener(eventName, function(event){
                event.preventDefault();
                dropzone.classList.add('is-dragging');
            });
        });
        ['dragleave', 'drop'].forEach(function(eventName){
            dropzone.addEventListener(eventName, function(event){
                event.preventDefault();
                dropzone.classList.remove('is-dragging');
            });
        });
        dropzone.addEventListener('drop', function(event){
            var files = event.dataTransfer ? event.dataTransfer.files : null;
            if (files && files.length) {
                input.files = files;
                showSelection();
            }
        });
        input.addEventListener('change', showSelection);
        form.addEventListener('submit', function(event){
            var file = input.files && input.files[0] ? input.files[0] : null;
            if (!file || !confirm('Replace the current inventory with ' + file.name + '? The current state will become the restore point.')) {
                event.preventDefault();
            }
        });
    })();
    // Serialize the products table into a single JSON payload to avoid hitting PHP max_input_vars
    (function(){
        var form = document.getElementById('productsForm');
        if (!form) return;
        form.addEventListener('submit', function(){
            try {
                var rows = form.querySelectorAll('table.admin-table tr');
                var data = {};
                for (var i = 1; i < rows.length; i++) { // skip header row
                    var r = rows[i];
                    var idCell = r.children && r.children[0];
                    if (!idCell) continue;
                    var idText = idCell.textContent ? idCell.textContent.trim() : '';
                    var id = parseInt(idText, 10);
                    if (!id || id <= 0) continue;
                    var nameInput = r.querySelector('input[name="name_' + id + '"]');
                    var descInput = r.querySelector('input[name="desc_' + id + '"]');
                    var priceInput = r.querySelector('input[name="price_' + id + '"]');
                    if (!nameInput && !descInput && !priceInput) continue;
                    var name = nameInput ? nameInput.value : '';
                    var desc = descInput ? descInput.value : '';
                    var price = priceInput ? priceInput.value : '0';
                    data[id] = { name: name, description: desc, price: price };
                }
                var hidden = document.getElementById('products_json');
                hidden.value = JSON.stringify(data);
            } catch (e) {
                // If serialization fails, allow normal submission of individual inputs
                console.error('products_json serialization failed', e);
            }
        });
    })();
    (function(){
        var form = document.getElementById('productsForm');
        if (!form) return;
        var csrf = form.querySelector('input[name="csrf_token"]');
        form.querySelectorAll('.mgr-visibility').forEach(function(button){
            button.addEventListener('click', function(){
                if (button.disabled) return;
                var body = new FormData();
                body.append('section', 'products');
                body.append('csrf_token', csrf ? csrf.value : '');
                body.append('toggle_visibility', button.dataset.productId || '');
                button.disabled = true;
                fetch('managerportal.php', {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}
                }).then(function(response){
                    return response.json().catch(function(){ return {}; }).then(function(json){
                        if (!response.ok || !json.success) throw new Error(json.error || 'Visibility could not be updated.');
                        return json;
                    });
                }).then(function(json){
                    var isHidden = !!json.is_hidden;
                    button.textContent = isHidden ? 'Show' : 'Hide';
                    button.classList.toggle('is-hidden', isHidden);
                    button.classList.toggle('is-visible', !isHidden);
                    button.title = isHidden ? 'Show this product on the storefront' : 'Hide this product from the storefront';
                }).catch(function(error){
                    alert(error.message);
                }).finally(function(){
                    button.disabled = false;
                });
            });
        });
    })();
    // Product image gallery manager
    (function(){
        var dialog = document.getElementById('productImagesDialog');
        var list = document.getElementById('productImagesList');
        var empty = document.getElementById('productImagesEmpty');
        var count = document.getElementById('productImagesCount');
        var notice = document.getElementById('productImagesNotice');
        var sku = document.getElementById('productImagesSku');
        var upload = document.getElementById('productImagesUpload');
        var files = document.getElementById('productImagesFiles');
        if (!dialog || !list || !files) return;
        var productId = 0;
        var images = [];
        var csrf = <?= json_encode((string)$_SESSION['manager_csrf']) ?>;
        function showNotice(message, error){ notice.hidden = !message; notice.textContent = message || ''; notice.classList.toggle('is-error', !!error); }
        function request(action, values){
            var body = new FormData();
            body.append('action', action); body.append('product_id', String(productId)); body.append('csrf_token', csrf);
            Object.keys(values || {}).forEach(function(key){ body.append(key, values[key]); });
            dialog.classList.add('is-busy');
            return fetch('/ajax/manage_product_images.php', {method:'POST', body:body, credentials:'same-origin'})
                .then(function(response){ return response.json().catch(function(){ return {}; }).then(function(json){ if (!response.ok || !json.success) throw new Error(json.error || 'Image request failed.'); return json; }); })
                .finally(function(){ dialog.classList.remove('is-busy'); });
        }
        function refreshPreview(primaryUrl){
            var preview = document.querySelector('[data-product-preview="' + productId + '"]');
            if (!preview) return;
            var image = preview.querySelector('img');
            var placeholder = preview.getAttribute('data-placeholder-url') || '';
            if (image) image.src = (primaryUrl || placeholder) + ((primaryUrl || placeholder).indexOf('?') >= 0 ? '&' : '?') + 'v=' + Date.now();
        }
        function apply(json){ images = json.images || []; count.textContent = images.length + ' of ' + Number(json.limit || 9) + ' images'; refreshPreview(json.primary_url || ''); render(); }
        function mutate(action, values, successMessage){
            showNotice('', false);
            return request(action, values).then(function(json){ apply(json); showNotice(successMessage, false); }).catch(function(error){ showNotice(error.message, true); });
        }
        function render(){
            list.innerHTML = ''; empty.hidden = images.length !== 0;
            images.forEach(function(image, index){
                var legacy = !!image.is_legacy;
                var card = document.createElement('article'); card.className = 'product-image-card' + (image.is_primary ? ' is-primary' : '') + (legacy ? ' is-legacy' : ''); card.draggable = !legacy; card.dataset.imageId = image.id;
                var preview = document.createElement('img'); preview.src = image.url; preview.alt = sku.textContent + ' image ' + (index + 1); card.appendChild(preview);
                var meta = document.createElement('div'); meta.className = 'product-image-card-meta'; meta.textContent = legacy ? 'Current primary image' : (image.is_primary ? 'Primary image' : 'Image ' + (index + 1)); card.appendChild(meta);
                var actions = document.createElement('div'); actions.className = 'product-image-card-actions';
                function button(label, title, disabled, handler){ var control=document.createElement('button'); control.type='button'; control.textContent=label; control.title=title; control.disabled=disabled; control.addEventListener('click', handler); actions.appendChild(control); }
                button('Primary', legacy ? 'This existing image will be preserved when you upload more images' : 'Set as primary image', legacy || !!image.is_primary, function(){ mutate('set_primary', {image_id:image.id}, 'Primary image updated.'); });
                button('\u2191', 'Move image up', legacy || index === 0, function(){ move(index, index - 1); });
                button('\u2193', 'Move image down', legacy || index === images.length - 1, function(){ move(index, index + 1); });
                button('Copy URL', 'Copy marketplace image URL', false, function(){ navigator.clipboard.writeText(image.absolute_url).then(function(){ showNotice('Marketplace URL copied.', false); }).catch(function(){ showNotice('Unable to copy the URL.', true); }); });
                if (!legacy) button('Delete', 'Delete image', false, function(){ if (confirm('Delete this product image?')) mutate('delete', {image_id:image.id}, 'Image deleted.'); });
                card.appendChild(actions); list.appendChild(card);
            });
        }
        function move(from, to){ var next=images.slice(); var item=next.splice(from,1)[0]; next.splice(to,0,item); mutate('reorder', {image_ids:JSON.stringify(next.map(function(image){ return image.id; }))}, 'Image order updated.'); }
        function uploadFiles(selected){
            var queue = Array.prototype.slice.call(selected || []); if (!queue.length) return;
            var chain = Promise.resolve();
            queue.forEach(function(file){ chain = chain.then(function(){ showNotice('Uploading ' + file.name + '...', false); return request('upload', {image:file}).then(apply); }); });
            chain.then(function(){ showNotice('Images uploaded.', false); files.value=''; }).catch(function(error){ showNotice(error.message, true); files.value=''; });
        }
        document.querySelectorAll('.manager-images-button').forEach(function(button){ button.addEventListener('click', function(){ productId=Number(button.dataset.productId); sku.textContent=button.dataset.productName || ''; showNotice('', false); dialog.showModal(); request('list',{}).then(apply).catch(function(error){ showNotice(error.message,true); }); }); });
        dialog.querySelector('.product-images-close').addEventListener('click', function(){ dialog.close(); });
        dialog.addEventListener('click', function(event){ if (event.target === dialog) dialog.close(); });
        files.addEventListener('change', function(){ uploadFiles(files.files); });
        ['dragenter','dragover'].forEach(function(name){ upload.addEventListener(name,function(event){ event.preventDefault(); upload.classList.add('is-dragging'); }); });
        ['dragleave','drop'].forEach(function(name){ upload.addEventListener(name,function(event){ event.preventDefault(); upload.classList.remove('is-dragging'); }); });
        upload.addEventListener('drop', function(event){ uploadFiles(event.dataTransfer && event.dataTransfer.files); });
    })();
    </script>
    <h4>Add Product</h4>
    <form method="post" action="">
        <input type="hidden" name="section" value="products">
        <input type="hidden" name="add_product" value="1">
        <p>Name: <input type="text" name="name" required class="search-variant"></p>
        <p>Description: <input type="text" name="description" class="search-variant"></p>
        <p>Price: <input type="number" step="0.01" name="price" required class="search-variant"></p>
    <p><button type="submit" class="proceed-btn">Add Product</button></p>
    </form>
</section>
<?php endif; ?>
<?php if ($managerSection === 'categories') include __DIR__ . '/includes/manager_categories.php'; ?>
<?php if ($managerSection === 'emails') include __DIR__ . '/includes/manager_emails.php'; ?>
    <!-- Back to top -->
    <div id="backToTopWrap" class="back-to-top-wrap" aria-hidden="true">
        <span class="back-to-top-label">Return To Top</span>
        <button id="backToTop" class="back-to-top" aria-label="Back to top">↑</button>
    </div>
<?php include __DIR__ . '/includes/footer.php'; ?>
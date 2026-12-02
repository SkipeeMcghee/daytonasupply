<?php
require_once __DIR__ . '/product_images.php';
const PRODUCT_PUBLIC_COLUMNS = 'id, name, description, price, deal, deal_price, is_hidden';

/**
 * Set customer verification status and send notification email.
 * @param int $customerId
 * @param bool $verified
 * @return void
 */
function setCustomerVerifiedStatus(int $customerId, bool $verified): void {
    $db = getDb();
    $db->prepare('UPDATE customers SET is_verified = :verified WHERE id = :id')
       ->execute([':verified' => $verified ? 1 : 0, ':id' => $customerId]);
    $customer = getCustomerById($customerId);
    if ($customer) {
        $email = $customer['email'];
        $name = $customer['name'];
        $subject = $verified ? 'Your account has been verified' : 'Your account has been unverified';
        $body = $verified
            ? "Hello $name,\n\nYour Daytona Supply account has been verified. You can now place orders."
            : "Hello $name,\n\nYour Daytona Supply account has been unverified. Please contact support if you have questions.";
        sendEmail($email, $subject, $body, null, [
            'event_type' => $verified ? 'account_verified' : 'account_unverified',
            'customer_id' => $customerId,
        ]);
    }
}
/**
 * Get all customers filtered by verification status.
 * @param bool $verified True for verified, false for unverified
 * @return array
 */
function getCustomersByVerified(bool $verified): array {
    $db = getDb();
    $stmt = $db->prepare('SELECT * FROM customers WHERE is_verified = :verified ORDER BY id DESC');
    $stmt->execute([':verified' => $verified ? 1 : 0]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
// Common functions for Daytona Supply site.  These functions wrap
// database queries and other reusable logic.

require_once __DIR__ . '/db.php';

// Attempt to load Composer autoloader if PHPMailer and other vendor
// packages were installed via composer.  This will register the
// PHPMailer classes automatically.  If the autoloader file does not
// exist, it is silently ignored and the fallback mail() function will
// be used.
$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_readable($vendorAutoload)) {
    require_once $vendorAutoload;
}

// Optionally load local configuration containing environment variables.
@include __DIR__ . '/config.local.php';

// Ensure application timezone is set to local (Daytona / Eastern Time).
date_default_timezone_set('America/New_York');

// Ensure COMPANY_EMAIL environment variable has a sensible default.
if (!getenv('COMPANY_EMAIL')) {
    putenv('COMPANY_EMAIL=packinggenerals@gmail.com');
}

// Ensure NOTIFY_EMAIL defaults to COMPANY_EMAIL (used for internal notifications)
if (!getenv('NOTIFY_EMAIL')) {
    $defaultFrom = getenv('COMPANY_EMAIL') ?: 'packinggenerals@gmail.com';
    putenv('NOTIFY_EMAIL=' . $defaultFrom);
}

// Attempt to load Composer autoloader if PHPMailer and other vendor
// packages were installed via composer.  This will register the
// PHPMailer classes automatically.  If the autoloader file does not
// exist, it is silently ignored and the fallback mail() function will
// be used. (autoload handled below)
/**
 * Update customer information. Password will be updated only if provided.
 *
 * @param int $id
 * @param array $data
 * @return int|false Number of rows affected, 0 if no-op, or false on error.
 */
function updateCustomer(int $id, array $data)
{
    $db = getDb();
    // Acceptable input keys from forms. We no longer accept legacy
    // billing_address/shipping_address here — use the discrete keys only.
    $fields = ['name', 'business_name', 'phone', 'email', 'billing_street', 'billing_street2', 'billing_city', 'billing_state', 'billing_zip', 'shipping_street', 'shipping_street2', 'shipping_city', 'shipping_state', 'shipping_zip'];
    $sets = [];
    $params = [':id' => $id];
    // Map form/legacy field names to actual DB column names found in the
    // customers table. This allows the form to continue sending legacy
    // keys while the DB uses different column names (for example
    // billing_street -> billing_line1).
    $fieldMap = [
        'billing_street' => 'billing_line1',
        'billing_street2' => 'billing_line2',
        'billing_city' => 'billing_city',
        'billing_state' => 'billing_state',
        'billing_zip' => 'billing_postal_code',
        'shipping_street' => 'shipping_line1',
        'shipping_street2' => 'shipping_line2',
        'shipping_city' => 'shipping_city',
        'shipping_state' => 'shipping_state',
        'shipping_zip' => 'shipping_postal_code',
    ];

    // Ensure we only attempt to update columns that actually exist in the DB
    $existingCols = array_map('strval', getTableColumns('customers'));
    $ignored = [];
    foreach ($fields as $field) {
        if (isset($data[$field])) {
            $col = $fieldMap[$field] ?? $field;
            if (!in_array($col, $existingCols, true)) {
                $ignored[] = $field . '->' . $col;
                continue;
            }
            // Use the DB column name in the SET clause but keep the param
            // name unique by using the original form field name as the
            // parameter key. This prevents collisions and keeps logging
            // readable.
            $sets[] = "$col = :$field";
            $params[":" . $field] = $data[$field];
        }
    }
    if (!empty($data['password'])) {
        $sets[] = 'password_hash = :password_hash';
        $params[':password_hash'] = password_hash($data['password'], PASSWORD_DEFAULT);
    }
    if (empty($sets)) {
        if (!empty($ignored)) {
            error_log('updateCustomer: ignored non-existent columns for customers: ' . implode(', ', $ignored));
        }
        // Nothing to update
        return 0;
    }
    // We intentionally no longer build or write legacy concatenated
    // billing_address/shipping_address values. The discrete columns are
    // authoritative and are mapped above via $fieldMap.

    $sql = 'UPDATE customers SET ' . implode(', ', $sets) . ' WHERE id = :id';
    // Diagnostic: if updating billing_postal_code (posted as billing_zip),
    // compare current DB value and the new value so we can see why it
    // might not change (e.g., identical value or normalization differences).
    try {
        if (isset($params[':billing_zip'])) {
            try {
                $col = $fieldMap['billing_zip'] ?? 'billing_zip';
                // map to DB column used earlier
                if ($col === 'billing_zip') $col = 'billing_postal_code';
                $check = $db->prepare('SELECT ' . $col . ' FROM customers WHERE id = :id');
                $check->execute([':id' => $id]);
                $current = $check->fetchColumn();
                $new = (string)$params[':billing_zip'];
                error_log('updateCustomer debug: id=' . $id . ' column=' . $col . ' current=' . var_export($current, true) . ' new=' . var_export($new, true));
            } catch (Exception $e) {
                error_log('updateCustomer debug select error: ' . $e->getMessage());
            }
        }
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    } catch (Exception $e) {
        error_log('updateCustomer error (id=' . $id . '): ' . $e->getMessage() . ' params=' . print_r($params, true));
        return false;
    }
}

/**
 * Retrieve all products from the database ordered by ID.
 *
 * @return array An array of associative arrays describing products.
 */
function getAllProducts(bool $includeInventory = false): array
{
    if ($includeInventory) {
        return getDb()->query('SELECT ' . PRODUCT_PUBLIC_COLUMNS . ', qty, qty_updated_at FROM products WHERE is_hidden = 0 ORDER BY name ASC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }
    $cacheKey = 'daytona_all_products_v1';
    $useApc = function_exists('apcu_fetch');
    if ($useApc) {
        $cached = @apcu_fetch($cacheKey, $ok);
        if ($ok && is_array($cached)) return $cached;
    } else {
        $cacheFile = __DIR__ . '/../data/cache_products.json';
        if (is_readable($cacheFile)) {
            $json = @file_get_contents($cacheFile);
            $arr = json_decode($json, true);
            if (is_array($arr)) return $arr;
        }
    }
    $db = getDb();
    // Always return products ordered by name (our SKU) for consistent UI ordering
    $stmt = $db->query('SELECT ' . PRODUCT_PUBLIC_COLUMNS . ' FROM products WHERE is_hidden = 0 ORDER BY name ASC');
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // Cache the result for subsequent requests
    if ($useApc) {
        @apcu_store($cacheKey, $products, 300); // 5 minutes
    } else {
        // best-effort write
        @file_put_contents(__DIR__ . '/../data/cache_products.json', json_encode($products), LOCK_EX);
    }
    return $products;
}

/**
 * Build a display-safe customer/business label with a single fallback rule.
 */
function formatCustomerIdentity(array $customer): string
{
    $name = trim((string)($customer['name'] ?? $customer['customer_name'] ?? ''));
    $business = trim((string)($customer['business_name'] ?? ''));
    if ($business !== '' && strcasecmp($business, $name) !== 0) {
        return $name !== '' ? $name . ' — ' . $business : $business;
    }
    return $name;
}

/**
 * Retrieve all products directly from the database, bypassing any cache.
 * Useful for admin/manager views where immediate consistency is required.
 *
 * @return array An array of associative arrays describing products.
 */
function getAllProductsFresh(): array
{
    $db = getDb();
    $stmt = $db->query('SELECT ' . PRODUCT_PUBLIC_COLUMNS . ' FROM products ORDER BY name ASC');
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Invalidate the products cache used by getAllProducts(). This clears the APCu
 * entry when available and deletes the on-disk cache file. Safe to call even if
 * the cache does not exist. Strict callers receive failures instead of silently
 * continuing with stale listings.
 */
function invalidateProductsCache(bool $strict = false): void
{
    $failures = [];
    $cacheKey = 'daytona_all_products_v1';
    if (function_exists('apcu_delete')) {
        @apcu_delete($cacheKey);
        if ($strict) {
            @apcu_fetch($cacheKey, $stillCached);
            if ($stillCached) {
                $failures[] = 'APCu product cache was not deleted.';
            }
        }
        $generationUpdated = false;
        if (function_exists('apcu_inc')) {
            @apcu_inc('daytona_products_generation', 1, $generationUpdated);
        }
        if (!$generationUpdated && function_exists('apcu_store')) {
            $generationUpdated = @apcu_store('daytona_products_generation', 1);
        }
        if ($strict && !$generationUpdated) {
            $failures[] = 'APCu suggestion generation was not updated.';
        }
    }
    $cacheFile = __DIR__ . '/../data/cache_products.json';
    if (file_exists($cacheFile) || is_link($cacheFile)) {
        if (!@unlink($cacheFile)) {
            $failures[] = 'Product cache file was not deleted.';
        }
    }
    if ($strict && $failures) {
        throw new RuntimeException(implode(' ', $failures));
    }
}

/**
 * Return list of columns for a table. Supports MySQL (SHOW COLUMNS) and SQLite (PRAGMA).
 * @param string $table
 * @return string[]
 */
function getTableColumns(string $table): array
{
    $db = getDb();
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    try {
        if ($driver === 'sqlite') {
            $stmt = $db->query('PRAGMA table_info(' . $table . ')');
            $cols = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[] = $row['name'];
            }
            return $cols;
        }
        // default to MySQL-compatible
        $stmt = $db->query('SHOW COLUMNS FROM `' . $table . '`');
        $cols = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cols[] = $row['Field'];
        }
        return $cols;
    } catch (Exception $e) {
        error_log('getTableColumns error for ' . $table . ': ' . $e->getMessage());
        return [];
    }
}

/**
 * Escape user-supplied terms for use with SQL LIKE queries. This will
 * escape common wildcard characters and wrap the term with percent
 * signs for contains-style matches. Use with prepared statements.
 *
 * @param string $term
 * @param PDO|null $db Optional PDO to access driver-specific escape rules (not used)
 * @return string
 */
function likeTerm(string $term): string
{
    // Replace backslash first to avoid double-escaping
    $term = str_replace('\\', '\\\\', $term);
    // Escape % and _ which are SQL wildcards
    $term = str_replace(['%', '_'], ['\\%', '\\_'], $term);
    // Wrap with wildcards for a contains match
    return '%' . $term . '%';
}

/**
 * Normalize and validate a simple scalar input. Trims and enforces a
 * maximum length to prevent overly long values being used in queries
 * or stored. Returns the default if the resulting value is empty.
 *
 * @param mixed $value
 * @param int $maxLen
 * @param string|null $default
 * @return string|null
 */
function normalizeScalar($value, int $maxLen = 255, ?string $default = null): ?string
{
    $s = trim((string)($value ?? ''));
    if ($s === '') return $default;
    if (strlen($s) > $maxLen) {
        $s = substr($s, 0, $maxLen);
    }
    return $s;
}

/**
 * Retrieve a single product by its ID.
 *
 * @param int $id Product ID
 * @return array|null Associative array describing the product or null if not found.
 */
function getProductById(int $id, bool $includeInventory = false): ?array
{
    $db = getDb();
    $columns = PRODUCT_PUBLIC_COLUMNS . ($includeInventory ? ', qty, qty_updated_at' : '');
    $stmt = $db->prepare('SELECT ' . $columns . ' FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $prod = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($prod) return $prod;
    // DB lookup missed — attempt a best-effort fallback to the on-disk
    // product cache so the site can still display product details when
    // the database is temporarily unavailable or the row is missing.
    try {
        $cacheFile = __DIR__ . '/../data/cache_products.json';
        if (is_readable($cacheFile)) {
            $json = @file_get_contents($cacheFile);
            $arr = $json ? json_decode($json, true) : null;
            if (is_array($arr)) {
                foreach ($arr as $p) {
                    if (isset($p['id']) && (int)$p['id'] === $id) {
                        error_log('getProductById: falling back to cache_products.json for id=' . $id);
                        return $p;
                    }
                }
            }
        }
    } catch (Exception $e) {
        // ignore and return null below
    }
    return null;
}

/**
 * Return a best-effort display SKU/name for a product row.
 * Supports products that may use 'name', 'sku' or 'code' as the identifier.
 */
function getProductDisplayName(array $prod): string
{
    if (empty($prod)) return '';
    if (!empty($prod['name'])) return (string)$prod['name'];
    if (!empty($prod['sku'])) return (string)$prod['sku'];
    if (!empty($prod['code'])) return (string)$prod['code'];
    return '';
}

/**
 * Return a best-effort product description.
 */
function getProductDescription(array $prod): string
{
    if (empty($prod)) return '';
    if (!empty($prod['description'])) return (string)$prod['description'];
    if (!empty($prod['desc'])) return (string)$prod['desc'];
    // fallback to name/sku if no description
    return getProductDisplayName($prod);
}

/**
 * Return a best-effort product price as float. Supports columns like
 * 'price', 'unit_price', 'list_price'. Returns 0.0 when unknown.
 */
function getProductPrice(array $prod): float
{
    if (empty($prod)) return 0.0;
    // Prefer deal_price when deal is active and a deal price exists
    if (!empty($prod['deal'])) {
        if (isset($prod['deal_price']) && $prod['deal_price'] !== '' && $prod['deal_price'] !== null) {
            return (float)$prod['deal_price'];
        }
    }
    foreach (['price', 'unit_price', 'list_price', 'cost'] as $c) {
        if (isset($prod[$c]) && $prod[$c] !== '') {
            return (float)$prod[$c];
        }
    }
    return 0.0;
}

/**
 * Get the list of favorite SKUs for a customer from the favorites table.
 * The favorites table is expected to have columns (id, sku) where id = customer id.
 * Returns an array of SKU strings (product name values).
 */
function getFavoriteSkusByCustomerId(int $customerId): array
{
    $db = getDb();
    try {
        // Ensure the table exists; if not, this will throw and we return empty
        $stmt = $db->prepare('SELECT sku FROM favorites WHERE id = :id');
        $stmt->execute([':id' => $customerId]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
        return array_values(array_filter(array_map('strval', (array)$rows)));
    } catch (Exception $e) {
        error_log('getFavoriteSkusByCustomerId error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Toggle a favorite for a given customer and product id.
 * Uses the product name as the SKU value in favorites.sku per requirements.
 * Returns true if now favorited, false if removed or on failure.
 */
function toggleFavoriteForCustomerProduct(int $customerId, int $productId): bool
{
    $db = getDb();
    try {
        $prod = getProductById($productId);
        if (!$prod) return false;
        $sku = getProductDisplayName($prod);
        if ($sku === '') return false;
        // Check if exists
        $check = $db->prepare('SELECT 1 FROM favorites WHERE id = :id AND sku = :sku LIMIT 1');
        $check->execute([':id' => $customerId, ':sku' => $sku]);
        $exists = (bool)$check->fetchColumn();
        if ($exists) {
            $del = $db->prepare('DELETE FROM favorites WHERE id = :id AND sku = :sku');
            $del->execute([':id' => $customerId, ':sku' => $sku]);
            return false; // now unfavorited
        } else {
            $ins = $db->prepare('INSERT INTO favorites (id, sku) VALUES (:id, :sku)');
            $ins->execute([':id' => $customerId, ':sku' => $sku]);
            return true; // now favorited
        }
    } catch (Exception $e) {
        error_log('toggleFavoriteForCustomerProduct error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Create a new order record and its associated items.  The cart array
 * must map product IDs to quantities.  The total is calculated
 * automatically.
 *
 * @param int $customerId ID of the customer placing the order
 * @param array $cart Map of product IDs to quantities
 * @return int Newly created order ID
 */
function createOrder(int $customerId, array $cart, float $taxAmount = 0.0, ?string $poNumber = null): int
{
    $db = getDb();
    $db->beginTransaction();
    try {
        // Calculate order total. Support new cart shape where each entry
        // may be a snapshot array (product_name, product_description,
        // product_price, quantity) or the legacy productId => qty map.
        $total = 0.0;
        foreach ($cart as $productId => $entry) {
            if (is_array($entry) && isset($entry['quantity'])) {
                $qty = (int)$entry['quantity'];
                $price = isset($entry['product_price']) ? (float)$entry['product_price'] : null;
                if ($price === null || $price === 0.0) {
                    $prod = getProductById((int)$productId);
                    if ($prod) $price = (float)$prod['price']; else $price = 0.0;
                }
                $total += $price * $qty;
            } else {
                $qty = (int)$entry;
                $prod = getProductById((int)$productId);
                if ($prod) {
                    $total += $prod['price'] * $qty;
                }
            }
        }
        // Apply tax amount if provided
        if ($taxAmount && $taxAmount > 0) {
            $total += $taxAmount;
        }
        // Insert order
        $insOrder = $db->prepare('INSERT INTO orders(customer_id, status, total, po_number, created_at) VALUES(:customer_id, :status, :total, :po_number, :created_at)');
        $insOrder->execute([
            ':customer_id' => $customerId,
            ':status' => 'Pending',
            ':total' => $total,
            ':po_number' => $poNumber,
            ':created_at' => date('c')
        ]);
        $orderId = (int)$db->lastInsertId();
        if (empty($orderId)) {
            // Order insert failed to produce an ID — fail loudly so calling
            // code (checkout) can report an error and we don't send emails
            // with an empty order id.
            $db->rollBack();
            throw new Exception('Failed to create order (no insert id returned)');
        }
    // Insert order items and snapshot product name/description/price
        // if the order_items table contains those columns. Fall back to
        // a minimal insert when the migration hasn't been applied yet.
        $cols = array_map('strval', getTableColumns('order_items'));
        $hasName = in_array('product_name', $cols, true);
        $hasDesc = in_array('product_description', $cols, true);
        $hasPrice = in_array('product_price', $cols, true);

        // If using MySQL, prefer snapshot columns (create them earlier in
        // the connection setup). If they are missing, ensureMySQLOrderSnapshotSchema
        // should have attempted to add them; re-check now and prefer snapshots
        // when available so historical snapshots are always stored.
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Exception $_) {
            $driver = 'sqlite';
        }
        if (strcasecmp($driver, 'mysql') === 0) {
            // re-evaluate columns to prefer snapshot path
            $cols = array_map('strval', getTableColumns('order_items'));
            $hasName = in_array('product_name', $cols, true) || $hasName;
            $hasDesc = in_array('product_description', $cols, true) || $hasDesc;
            $hasPrice = in_array('product_price', $cols, true) || $hasPrice;
        }

        // If using MySQL, temporarily disable foreign key checks to allow
        // inserting historical snapshots even if the product FK references
        // a legacy table (e.g. products_old) or the product row has been
        // removed. We'll re-enable checks before committing.
        $driver = 'sqlite';
        try { $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME); } catch (Exception $_) {}
        $fkDisabled = false;
        if (strcasecmp($driver, 'mysql') === 0) {
            try {
                $db->exec('SET FOREIGN_KEY_CHECKS=0');
                $fkDisabled = true;
                error_log('createOrder: disabled FOREIGN_KEY_CHECKS for order snapshot insert');
            } catch (Exception $e) {
                error_log('createOrder: failed to disable FOREIGN_KEY_CHECKS: ' . $e->getMessage());
            }
        }

        if ($hasName || $hasDesc || $hasPrice) {
            // Build dynamic insert based on available snapshot columns
            $fields = ['order_id', 'product_id', 'quantity'];
            $params = [':order_id', ':product_id', ':quantity'];
            if ($hasName) { $fields[] = 'product_name'; $params[] = ':product_name'; }
            if ($hasDesc) { $fields[] = 'product_description'; $params[] = ':product_description'; }
            if ($hasPrice) { $fields[] = 'product_price'; $params[] = ':product_price'; }
            $sql = 'INSERT INTO order_items(' . implode(',', $fields) . ') VALUES(' . implode(',', $params) . ')';
            $insItem = $db->prepare($sql);
            foreach ($cart as $productId => $entry) {
                // Support snapshot entries stored in session cart
                if (is_array($entry) && isset($entry['quantity'])) {
                    $qty = (int)$entry['quantity'];
                    $pname = $entry['product_name'] ?? '';
                    $pdesc = $entry['product_description'] ?? '';
                    $pprice = isset($entry['product_price']) ? (float)$entry['product_price'] : null;
                } else {
                    $qty = (int)$entry;
                    $prod = getProductById((int)$productId);
                    $pname = $prod ? getProductDisplayName($prod) : '';
                    $pdesc = $prod ? getProductDescription($prod) : '';
                    $pprice = $prod ? getProductPrice($prod) : 0.0;
                }
                // If snapshot price was not provided, fall back to current product
                if ($pprice === null) {
                    $prod = getProductById((int)$productId);
                    $pprice = $prod ? ((float)($prod['price'] ?? 0.0)) : 0.0;
                }
                $bind = [':order_id' => $orderId, ':product_id' => (int)$productId, ':quantity' => (int)$qty];
                if ($hasName) $bind[':product_name'] = $pname;
                if ($hasDesc) $bind[':product_description'] = $pdesc;
                if ($hasPrice) $bind[':product_price'] = $pprice;
                $insItem->execute($bind);
            }
        } else {
            // Minimal legacy insert
            $insItem = $db->prepare('INSERT INTO order_items(order_id, product_id, quantity) VALUES(:order_id, :product_id, :quantity)');
            foreach ($cart as $productId => $qty) {
                $insItem->execute([
                    ':order_id' => $orderId,
                    ':product_id' => (int)$productId,
                    ':quantity' => (int)$qty
                ]);
            }
        }
        // Re-enable FK checks if we disabled them earlier
        if (!empty($fkDisabled)) {
            try {
                $db->exec('SET FOREIGN_KEY_CHECKS=1');
                error_log('createOrder: re-enabled FOREIGN_KEY_CHECKS after inserts');
            } catch (Exception $e) {
                error_log('createOrder: failed to re-enable FOREIGN_KEY_CHECKS: ' . $e->getMessage());
            }
        }
        $db->commit();
        return $orderId;
    } catch (Exception $e) {
        // Attempt to re-enable FK checks if we disabled them before rolling back
        if (!empty($fkDisabled)) {
            try { $db->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (Exception $_) { }
        }
        $db->rollBack();
        throw $e;
    }
}

/**
 * Create/upgrade the append-only automated email history table.
 */
function ensureEmailLogsSchema(PDO $db): void
{
    $driver = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $db->exec('CREATE TABLE IF NOT EXISTS email_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at TEXT NULL,
            to_email TEXT NOT NULL,
            reply_to TEXT NULL,
            from_email TEXT NOT NULL,
            subject TEXT NOT NULL,
            body_text TEXT NOT NULL,
            event_type TEXT NOT NULL DEFAULT "general",
            customer_id INTEGER NULL,
            order_id INTEGER NULL,
            status TEXT NOT NULL DEFAULT "pending",
            transport TEXT NOT NULL DEFAULT "none",
            attempt_number INTEGER NOT NULL DEFAULT 1,
            parent_log_id INTEGER NULL,
            error_message TEXT NULL
        )');
        $indexes = [
            'idx_email_logs_created' => 'created_at, id',
            'idx_email_logs_to_email' => 'to_email',
            'idx_email_logs_event_created' => 'event_type, created_at',
            'idx_email_logs_status_created' => 'status, created_at',
            'idx_email_logs_customer_created' => 'customer_id, created_at',
            'idx_email_logs_order_created' => 'order_id, created_at',
        ];
        foreach ($indexes as $name => $columns) {
            $db->exec('CREATE INDEX IF NOT EXISTS ' . $name . ' ON email_logs(' . $columns . ')');
        }
        return;
    }

    $db->exec("CREATE TABLE IF NOT EXISTS email_logs (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        completed_at DATETIME NULL,
        to_email VARCHAR(255) NOT NULL,
        reply_to VARCHAR(255) NULL,
        from_email VARCHAR(255) NOT NULL,
        subject TEXT NOT NULL,
        body_text MEDIUMTEXT NOT NULL,
        event_type VARCHAR(64) NOT NULL DEFAULT 'general',
        customer_id INT NULL,
        order_id INT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'pending',
        transport VARCHAR(16) NOT NULL DEFAULT 'none',
        attempt_number INT NOT NULL DEFAULT 1,
        parent_log_id BIGINT NULL,
        error_message TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $existingIndexes = [];
    foreach ($db->query('SHOW INDEX FROM email_logs')->fetchAll(PDO::FETCH_ASSOC) as $index) {
        $existingIndexes[(string)$index['Key_name']] = true;
    }
    $indexes = [
        'idx_email_logs_created' => 'created_at, id',
        'idx_email_logs_to_email' => 'to_email(191)',
        'idx_email_logs_event_created' => 'event_type, created_at',
        'idx_email_logs_status_created' => 'status, created_at',
        'idx_email_logs_customer_created' => 'customer_id, created_at',
        'idx_email_logs_order_created' => 'order_id, created_at',
    ];
    foreach ($indexes as $name => $columns) {
        if (!isset($existingIndexes[$name])) {
            $db->exec('CREATE INDEX ' . $name . ' ON email_logs(' . $columns . ')');
        }
    }
}

/**
 * Remove credential-bearing token query parameters before email bodies are
 * persisted or written to logs.
 */
function redactEmailTokens(string $message): string
{
    return (string)preg_replace('/([?&]token=)[^&\s<>"\']+/iu', '$1[REDACTED]', $message);
}

/**
 * Send an email and persist a best-effort dispatch record before transport.
 *
 * @param array<string,mixed> $context
 */
function sendEmail(
    string $to,
    string $subject,
    string $message,
    ?string $replyTo = null,
    array $context = []
): bool
{
    /*
     * This helper attempts to send email using PHPMailer if it is available.
     * To enable SMTP delivery via PHPMailer, install the PHPMailer library
     * (e.g. via Composer) and define SMTP settings via environment
     * variables: SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS and SMTP_AUTH.
     * If PHPMailer is not installed or sending fails, the function falls
     * back to PHP's built‑in mail() function.
     */
    $from = getenv('COMPANY_EMAIL') ?: 'packinggenerals@gmail.com';
    $eventType = normalizeScalar($context['event_type'] ?? 'general', 64, 'general');
    $customerId = isset($context['customer_id']) ? (int)$context['customer_id'] : null;
    $orderId = isset($context['order_id']) ? (int)$context['order_id'] : null;
    $attemptNumber = max(1, (int)($context['attempt_number'] ?? 1));
    $parentLogId = isset($context['parent_log_id']) ? (int)$context['parent_log_id'] : null;
    $customerId = $customerId && $customerId > 0 ? $customerId : null;
    $orderId = $orderId && $orderId > 0 ? $orderId : null;
    $parentLogId = $parentLogId && $parentLogId > 0 ? $parentLogId : null;
    $safeReplyTo = !empty($replyTo) && filter_var($replyTo, FILTER_VALIDATE_EMAIL) ? $replyTo : null;
    $safeBody = redactEmailTokens($message);

    $logId = null;
    $finishLog = function (string $status, string $transport, ?string $error = null) use (&$logId): void {
        if ($logId === null) return;
        try {
            $db = getDb();
            $stmt = $db->prepare(
                'UPDATE email_logs
                 SET status = :status, transport = :transport, error_message = :error_message,
                     completed_at = :completed_at
                 WHERE id = :id'
            );
            $stmt->execute([
                ':status' => $status,
                ':transport' => $transport,
                ':error_message' => $error,
                ':completed_at' => date('Y-m-d H:i:s'),
                ':id' => $logId,
            ]);
        } catch (Throwable $logError) {
            error_log('sendEmail: unable to finalize email log ' . $logId . ': ' . $logError->getMessage());
        }
    };
    try {
        $db = getDb();
        ensureEmailLogsSchema($db);
        $stmt = $db->prepare(
            'INSERT INTO email_logs(
                to_email, reply_to, from_email, subject, body_text, event_type,
                customer_id, order_id, status, transport, attempt_number,
                parent_log_id
             ) VALUES(
                :to_email, :reply_to, :from_email, :subject, :body_text, :event_type,
                :customer_id, :order_id, :status, :transport, :attempt_number,
                :parent_log_id
             )'
        );
        $stmt->execute([
            ':to_email' => $to,
            ':reply_to' => $safeReplyTo,
            ':from_email' => $from,
            ':subject' => $subject,
            ':body_text' => $safeBody,
            ':event_type' => $eventType,
            ':customer_id' => $customerId,
            ':order_id' => $orderId,
            ':status' => 'pending',
            ':transport' => 'none',
            ':attempt_number' => $attemptNumber,
            ':parent_log_id' => $parentLogId,
        ]);
        $logId = (int)$db->lastInsertId();
    } catch (Throwable $logError) {
        error_log('sendEmail: unable to create email log: ' . $logError->getMessage());
    }

    $fallbackReason = null;
    if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
        try {
            $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
            $smtpHost = getenv('SMTP_HOST');
            if ($smtpHost) {
                $mailer->isSMTP();
                $mailer->Host = $smtpHost;
                $mailer->Port = getenv('SMTP_PORT') ?: 25;
                $user = getenv('SMTP_USER');
                $pass = getenv('SMTP_PASS');
                if ($user && $pass) {
                    $mailer->SMTPAuth = true;
                    $mailer->Username = $user;
                    $mailer->Password = $pass;
                }
                $secure = getenv('SMTP_SECURE');
                if ($secure) {
                    $mailer->SMTPSecure = $secure;
                }
            }
            $mailer->CharSet = 'UTF-8';
            $mailer->Encoding = '8bit';
            $mailer->setFrom($from, 'Daytona Supply');
            $mailer->addAddress($to);
            if ($safeReplyTo !== null) $mailer->addReplyTo($safeReplyTo);
            $mailer->Subject = $subject;
            $mailer->Body = $message;
            $mailer->send();
            $finishLog('sent', $smtpHost ? 'smtp' : 'php_mail');
            return true;
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            $fallbackReason = redactEmailTokens($e->getMessage());
            error_log('PHPMailer error: ' . $fallbackReason);
        }
    }

    $effectiveReply = $safeReplyTo ?? $from;
    $headers = 'From: ' . $from . "\r\n"
             . 'Reply-To: ' . $effectiveReply . "\r\n"
             . 'MIME-Version: 1.0' . "\r\n"
             . 'Content-Type: text/plain; charset=UTF-8' . "\r\n"
             . 'Content-Transfer-Encoding: 8bit' . "\r\n"
             . 'X-Mailer: PHP/' . phpversion();
    $success = @mail($to, $subject, $message, $headers);
    if ($success) {
        $finishLog('sent', 'php_mail', $fallbackReason);
        return true;
    }

    $failure = 'Mail transport failed for recipient ' . $to . ' and subject "' . $subject . '".';
    if ($fallbackReason !== null) $failure = 'PHPMailer failed, then PHP mail failed: ' . $fallbackReason;
    error_log('sendEmail: ' . $failure);
    $appEnv = getenv('APP_ENV') ?: null;
    $devFileEnabled = getenv('EMAIL_DEV_OUT') !== '0'
        && (php_sapi_name() === 'cli' || $appEnv === 'development' || getenv('EMAIL_DEV_OUT'));
    if ($devFileEnabled) {
        $outDir = __DIR__ . '/../data/emails';
        if (!is_dir($outDir) && !@mkdir($outDir, 0777, true) && !is_dir($outDir)) {
            $finishLog('failed', 'dev_file', 'Unable to create development email directory.');
            return false;
        }
        try {
            $filename = $outDir . '/email_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.eml';
        } catch (Throwable $e) {
            $filename = $outDir . '/email_' . date('Ymd_His') . '_' . uniqid() . '.eml';
        }
        $contents = "To: $to\nSubject: $subject\n\n" . $safeBody . "\n";
        $written = @file_put_contents($filename, $contents);
        if ($written !== false) {
            error_log('sendEmail: wrote email to ' . $filename . ' (dev fallback)');
            $finishLog('dev_file', 'dev_file');
            return true;
        }
        $finishLog('failed', 'dev_file', 'Unable to write development email file.');
        return false;
    }

    $finishLog('failed', 'php_mail', $failure);
    return false;
}

/**
 * Generate a random verification token for email verification.  A token
 * consists of hexadecimal characters derived from cryptographically
 * secure random bytes.  By default a 32‑character token is returned.
 *
 * @param int $length Length of the token in characters (must be even)
 * @return string
 */
function generateVerificationToken(int $length = 32): string
{
    // Ensure length is even because bin2hex outputs two hex chars per byte
    if ($length % 2 !== 0) {
        $length++;
    }
    return bin2hex(random_bytes((int)($length / 2)));
}

/**
 * Set a new verification token for a customer and mark them as not verified.
 * This helper is used when a new customer registers and needs to verify
 * their email address.  It stores the provided token and resets
 * is_verified to 0.
 *
 * @param int $customerId
 * @param string $token
 * @return void
 */
function setCustomerVerification(int $customerId, string $token): void
{
    $db = getDb();
    $stmt = $db->prepare('UPDATE customers SET verification_token = :token, is_verified = 0 WHERE id = :id');
    $stmt->execute([
        ':token' => $token,
        ':id' => $customerId
    ]);
    error_log('setCustomerVerification: stored verification token for customer id=' . $customerId);
}

/**
 * Attempt to resend a verification email to the given customer email.
 * Enforces a throttle of 1 resend per hour per account.
 * Returns an array with keys: ok (bool) and message (string).
 */
function resendVerificationToCustomerByEmail(string $email): array
{
    $email = trim($email);
    if ($email === '') return ['ok' => false, 'message' => 'Please provide an email address.'];
    $customer = getCustomerByEmail($email);
    if (!$customer) {
        // Don't reveal whether the address exists to callers; but since
        // this function is intended for a user who already attempted to
        // login, be slightly informative.
        return ['ok' => false, 'message' => 'No account found for that email address.'];
    }
    if (!empty($customer['is_verified']) && (int)$customer['is_verified'] === 1) {
        return ['ok' => false, 'message' => 'This account is already verified. You can log in.'];
    }

    $db = getDb();
    $existingCols = array_map('strval', getTableColumns('customers'));
    $now = time();
    // If the verification_sent_at column exists, enforce the 1/hour cap
    if (in_array('verification_sent_at', $existingCols, true) && !empty($customer['verification_sent_at'])) {
        $last = strtotime($customer['verification_sent_at']);
        if ($last !== false && ($now - $last) < 3600) {
            $remaining = 3600 - ($now - $last);
            $mins = ceil($remaining / 60);
            return ['ok' => false, 'message' => "You can only resend once per hour. Please wait $mins minute(s) and try again."];
        }
    }

    // Generate a fresh token and store it
    $token = generateVerificationToken();
    setCustomerVerification((int)$customer['id'], $token);
    // Update verification_sent_at if the column exists; if not, ignore
    if (in_array('verification_sent_at', $existingCols, true)) {
        $upd = $db->prepare('UPDATE customers SET verification_sent_at = :sent WHERE id = :id');
        $upd->execute([':sent' => date('c'), ':id' => $customer['id']]);
    }

    // Compose verification email body (same format as signup)
    $verifyLink = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . dirname($_SERVER['REQUEST_URI'] ?? '/') . '/verify.php?token=' . urlencode($token);
    $body = "Hello " . ($customer['name'] ?? '') . ",\n\n";
    $body .= "Please verify your Daytona Supply account by clicking the link below:\n\n";
    $body .= $verifyLink . "\n\n";
    $body .= "If you did not sign up, please ignore this message.";

    $subject = 'Verify your Daytona Supply account';
    $sent = sendEmail($customer['email'], $subject, $body, null, [
        'event_type' => 'verification_resent',
        'customer_id' => (int)$customer['id'],
    ]);
    if ($sent) {
        return ['ok' => true, 'message' => 'Verification email resent. Please check your inbox.'];
    }
    return ['ok' => false, 'message' => 'Failed to send verification email. Please try again later.'];
}

/**
 * Verify a customer using the provided token.  If the token matches a
 * customer who has not yet been verified, the customer's is_verified
 * flag is set to 1 and their verification_token is cleared.  The
 * updated customer record is returned.  If the token is invalid or
 * already used, null is returned.
 *
 * @param string $token
 * @return array|null
 */
function verifyCustomer(string $token): ?array
{
    $db = getDb();
    $db->beginTransaction();
    try {
        // Look up the customer by token and ensure they are not yet verified
        $sel = $db->prepare('SELECT * FROM customers WHERE verification_token = :token AND is_verified = 0');
        $sel->execute([':token' => $token]);
        $customer = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            $db->rollBack();
            return null;
        }
        // Update verification status
        $upd = $db->prepare('UPDATE customers SET is_verified = 1, verification_token = NULL WHERE id = :id');
        $upd->execute([':id' => $customer['id']]);
        $db->commit();
        // Refresh and return the updated customer
        return getCustomerById((int)$customer['id']);
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

/**
 * Retrieve a customer by their email address.  Returns null if no
 * customer with the given email exists.  The email comparison is
 * case-insensitive.
 *
 * @param string $email
 * @return array|null
 */
function getCustomerByEmail(string $email): ?array
{
    $db = getDb();
    $stmt = $db->prepare('SELECT * FROM customers WHERE LOWER(email) = LOWER(:email)');
    $stmt->execute([':email' => $email]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Set a password reset token and its expiry time for a customer.  The
 * provided token will be hashed using password_hash() before being
 * stored.  The expiry should be an ISO8601 timestamp.  Any previous
 * reset token and expiry will be overwritten.
 *
 * @param int $customerId
 * @param string $token  The raw token to hash and store
 * @param string $expires ISO8601 timestamp when the token expires
 */
function setPasswordResetToken(int $customerId, string $token, string $expires): void
{
    $db = getDb();
    $hash = password_hash($token, PASSWORD_DEFAULT);
    $stmt = $db->prepare('UPDATE customers SET reset_token = :hash, reset_token_expires = :expires WHERE id = :id');
    $stmt->execute([
        ':hash' => $hash,
        ':expires' => $expires,
        ':id' => $customerId
    ]);
}

/**
 * Find a customer by password reset token.  This function verifies
 * that the provided raw token matches the stored hashed token and
 * checks that the expiry has not passed.  If the token is valid and
 * unexpired the matching customer record is returned; otherwise null
 * is returned.
 *
 * @param string $token
 * @return array|null
 */
function getCustomerByResetToken(string $token): ?array
{
    $db = getDb();
    // Fetch all customers with a non-null reset token
    $stmt = $db->query('SELECT * FROM customers WHERE reset_token IS NOT NULL');
    $now = new DateTime();
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $expiresAt = isset($row['reset_token_expires']) ? new DateTime($row['reset_token_expires']) : null;
        // Ensure token has not expired
        if ($expiresAt && $expiresAt < $now) {
            continue;
        }
        $hash = $row['reset_token'];
        if ($hash && password_verify($token, $hash)) {
            return $row;
        }
    }
    return null;
}

/**
 * Clear any password reset token and expiry for a customer.  Call this
 * after a successful password reset or when invalidating tokens.
 *
 * @param int $customerId
 */
function clearPasswordResetToken(int $customerId): void
{
    $db = getDb();
    $stmt = $db->prepare('UPDATE customers SET reset_token = NULL, reset_token_expires = NULL WHERE id = :id');
    $stmt->execute([':id' => $customerId]);
}

/**
 * Authenticate a customer by email and password.
 *
 * @param string $email
 * @param string $password
 * @return array|null Returns the customer row on success or null on failure.
 */
function authenticateCustomer(string $email, string $password): ?array
{
    $db = getDb();
    $stmt = $db->prepare('SELECT * FROM customers WHERE email = :email');
    $stmt->execute([':email' => $email]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($customer && password_verify($password, $customer['password_hash'])) {
        return $customer;
    }
    return null;
}

/**
 * Create a new customer record.
 *
 * @param array $data Associative array containing keys: name, business_name,
 *                    phone, email, billing_line1, billing_line2, billing_city, billing_state, billing_postal_code,
 *                    shipping_line1, shipping_line2, shipping_city, shipping_state, shipping_postal_code, password.
 * @return int Newly created customer ID.
 * @throws Exception If email already exists or validation fails.
 */
function createCustomer(array $data): int
{
    $db = getDb();
    // Validate required fields
    if (empty($data['name']) || empty($data['email']) || empty($data['password'])) {
        throw new Exception('Name, email and password are required');
    }
    // Check for existing email
    $stmt = $db->prepare('SELECT id FROM customers WHERE email = :email');
    $stmt->execute([':email' => $data['email']]);
    $existing = $stmt->fetch();
    if ($existing) {
        // Debug output
        error_log('DEBUG: Email already registered: ' . $data['email'] . ' (ID: ' . $existing['id'] . ')');
        throw new Exception('Email already registered');
    } else {
        error_log('DEBUG: Email not found, proceeding to insert: ' . $data['email']);
    }
    error_log('DEBUG: Data to insert: ' . print_r($data, true));
    // Hash password and insert
    $hash = password_hash($data['password'], PASSWORD_DEFAULT);
    // Only use discrete address components if they were explicitly provided
    // in the $data array (e.g., from the account page). Map them to the
    // final database column names (billing_line1 etc.). We intentionally
    // avoid creating or storing legacy single-line address fields.
    $billing_line1 = array_key_exists('billing_street', $data) ? ($data['billing_street'] ?? '') : '';
    $billing_line2 = array_key_exists('billing_street2', $data) ? ($data['billing_street2'] ?? '') : '';
    $billing_city = array_key_exists('billing_city', $data) ? ($data['billing_city'] ?? '') : '';
    $billing_state = array_key_exists('billing_state', $data) ? ($data['billing_state'] ?? '') : '';
    $billing_postal_code = array_key_exists('billing_zip', $data) ? ($data['billing_zip'] ?? '') : '';

    $shipping_line1 = array_key_exists('shipping_street', $data) ? ($data['shipping_street'] ?? '') : '';
    $shipping_line2 = array_key_exists('shipping_street2', $data) ? ($data['shipping_street2'] ?? '') : '';
    $shipping_city = array_key_exists('shipping_city', $data) ? ($data['shipping_city'] ?? '') : '';
    $shipping_state = array_key_exists('shipping_state', $data) ? ($data['shipping_state'] ?? '') : '';
    $shipping_postal_code = array_key_exists('shipping_zip', $data) ? ($data['shipping_zip'] ?? '') : '';

    // Determine which address column naming the DB uses and insert accordingly.
    $existingCols = array_map('strval', getTableColumns('customers'));
    if (in_array('billing_line1', $existingCols, true) && in_array('shipping_line1', $existingCols, true)) {
        // New schema using billing_line1 / shipping_line1
        $ins = $db->prepare('INSERT INTO customers (name, business_name, phone, email, billing_line1, billing_line2, billing_city, billing_state, billing_postal_code, shipping_line1, shipping_line2, shipping_city, shipping_state, shipping_postal_code, password_hash) VALUES (:name, :business_name, :phone, :email, :billing_line1, :billing_line2, :billing_city, :billing_state, :billing_postal_code, :shipping_line1, :shipping_line2, :shipping_city, :shipping_state, :shipping_postal_code, :password_hash)');
        $ins->execute([
            ':name' => $data['name'],
            ':business_name' => $data['business_name'] ?? '',
            ':phone' => $data['phone'] ?? '',
            ':email' => $data['email'],
            ':billing_line1' => $billing_line1,
            ':billing_line2' => $billing_line2,
            ':billing_city' => $billing_city,
            ':billing_state' => $billing_state,
            ':billing_postal_code' => $billing_postal_code,
            ':shipping_line1' => $shipping_line1,
            ':shipping_line2' => $shipping_line2,
            ':shipping_city' => $shipping_city,
            ':shipping_state' => $shipping_state,
            ':shipping_postal_code' => $shipping_postal_code,
            ':password_hash' => $hash
        ]);
    } else {
        // Legacy schema using billing_street / shipping_street (SQLite fallback)
        error_log('createCustomer: falling back to legacy address columns for customers table');
        $ins = $db->prepare('INSERT INTO customers (name, business_name, phone, email, billing_street, billing_street2, billing_city, billing_state, billing_zip, shipping_street, shipping_street2, shipping_city, shipping_state, shipping_zip, password_hash) VALUES (:name, :business_name, :phone, :email, :billing_street, :billing_street2, :billing_city, :billing_state, :billing_zip, :shipping_street, :shipping_street2, :shipping_city, :shipping_state, :shipping_zip, :password_hash)');
        $ins->execute([
            ':name' => $data['name'],
            ':business_name' => $data['business_name'] ?? '',
            ':phone' => $data['phone'] ?? '',
            ':email' => $data['email'],
            ':billing_street' => $billing_line1,
            ':billing_street2' => $billing_line2,
            ':billing_city' => $billing_city,
            ':billing_state' => $billing_state,
            ':billing_zip' => $billing_postal_code,
            ':shipping_street' => $shipping_line1,
            ':shipping_street2' => $shipping_line2,
            ':shipping_city' => $shipping_city,
            ':shipping_state' => $shipping_state,
            ':shipping_zip' => $shipping_postal_code,
            ':password_hash' => $hash
        ]);
    }
    return (int)$db->lastInsertId();
}

/**
 * Retrieve a customer by ID.
 *
 * @param int $id
 * @return array|null
 */
function getCustomerById(int $id): ?array
{
    $db = getDb();
    $stmt = $db->prepare('SELECT * FROM customers WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    return $customer ?: null;
}

/**
 * Update customer information. Password will be updated only if provided.
 *
 * @param int $id
 * @param array $data
 */
// ...existing code... (duplicate older updateCustomer removed)

/**
 * Save or update a product. If $id is null, a new record is created.
 *
 * @param array $data
 * @param int|null $id
 */
function saveProduct(array $data, ?int $id = null): void
{
    $db = getDb();
    $driver = 'unknown';
    try { $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME); } catch (Exception $_) {}
    if ($id === null) {
        $stmt = $db->prepare('INSERT INTO products(name, description, price) VALUES(:name, :description, :price)');
        $stmt->execute([
            ':name' => $data['name'],
            ':description' => $data['description'] ?? '',
            ':price' => (float)$data['price']
        ]);
        $newId = (int)$db->lastInsertId();
        error_log('saveProduct: insert id=' . $newId . ' via driver=' . $driver);
    } else {
        $existing = getProductById($id);
        $stmt = $db->prepare('UPDATE products SET name=:name, description=:description, price=:price WHERE id=:id');
        $stmt->execute([
            ':id' => $id,
            ':name' => $data['name'],
            ':description' => $data['description'] ?? '',
            ':price' => (float)$data['price']
        ]);
        $rc = (int)$stmt->rowCount();
        if ($existing && (string)$existing['name'] !== (string)$data['name']) {
            renameProductImagesSku((string)$existing['name'], (string)$data['name'], $db);
        }
        error_log('saveProduct: update id=' . $id . ' affected=' . $rc . ' via driver=' . $driver);
    }
    // Ensure subsequent reads reflect the new data immediately
    invalidateProductsCache();
}

/**
 * Delete a product by ID.
 *
 * @param int $id
 */
function deleteProduct(int $id): void
{
    $db = getDb();
    $product = getProductById($id);
    $stmt = $db->prepare('DELETE FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    if ($product) deleteAllProductImages((string)$product['name'], $db);
    // Invalidate product caches so UIs reflect the deletion
    invalidateProductsCache();
}

/**
 * Retrieve all customers.
 *
 * @return array
 */
/**
 * Retrieve all customers.  By default this returns all customer records
 * sorted by ID.  If $onlyUnverified is true, only customers who have
 * not verified their email (is_verified = 0) are returned.
 *
 * @param bool $onlyUnverified Whether to return only unverified customers
 * @return array
 */
function getAllCustomers(bool $onlyUnverified = false): array
{
    $db = getDb();
    if ($onlyUnverified) {
        $stmt = $db->query('SELECT * FROM customers WHERE is_verified = 0 ORDER BY id ASC');
    } else {
        $stmt = $db->query('SELECT * FROM customers ORDER BY id ASC');
    }
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Retrieve all orders for a given customer.
 *
 * @param int $customerId
 * @return array
 */
function getOrdersByCustomer(int $customerId): array
{
    $db = getDb();
    $stmt = $db->prepare('SELECT * FROM orders WHERE customer_id = :customer_id ORDER BY created_at DESC');
    $stmt->execute([':customer_id' => $customerId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Retrieve orders with optional filtering by archived status.  Orders are
 * returned in reverse chronological order of creation.  Each order row
 * includes the customer name and email for convenience.  To include
 * archived orders, set $includeArchived to true.  To show only archived
 * orders, set $onlyArchived to true.
 *
 * @param bool $includeArchived If true, include both active and archived orders.
 * @param bool $onlyArchived If true, return only archived orders.
 * @return array
 */
function getAllOrders(bool $includeArchived = false, bool $onlyArchived = false): array
{
    $db = getDb();
    $where = '';
    if ($onlyArchived) {
        $where = 'WHERE o.archived = 1';
    } elseif (!$includeArchived) {
        $where = 'WHERE o.archived = 0';
    }
    $sql = 'SELECT o.*, c.name AS customer_name, c.business_name, c.email AS customer_email FROM orders o ' .
           'JOIN customers c ON o.customer_id = c.id ' .
           $where . ' ORDER BY o.created_at DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Retrieve paginated email history metadata without hydrating complete bodies.
 *
 * @return array{rows:array,total:int,page:int,per_page:int,total_pages:int}
 */
function getEmailLogs(array $filters = [], int $page = 1, int $perPage = 25): array
{
    $db = getDb();
    ensureEmailLogsSchema($db);
    $perPage = max(5, min(100, $perPage));
    $page = max(1, $page);
    $where = [];
    $params = [];

    $query = normalizeScalar($filters['q'] ?? '', 254, '');
    if ($query !== '') {
        $where[] = "(to_email LIKE :q ESCAPE '\\' OR subject LIKE :q ESCAPE '\\')";
        $params[':q'] = likeTerm($query);
    }
    $event = normalizeScalar($filters['event_type'] ?? '', 64, '');
    if ($event !== '') {
        $where[] = 'event_type = :event_type';
        $params[':event_type'] = $event;
    }
    $status = normalizeScalar($filters['status'] ?? '', 16, '');
    if (in_array($status, ['sent', 'dev_file', 'failed'], true)) {
        $where[] = 'status = :status';
        $params[':status'] = $status;
    }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    $count = $db->prepare('SELECT COUNT(*) FROM email_logs' . $whereSql);
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $sql = 'SELECT id, created_at, completed_at, to_email, reply_to, from_email,
                   subject, event_type, customer_id, order_id, status, transport,
                   attempt_number, parent_log_id, error_message,
                   SUBSTR(body_text, 1, 180) AS body_preview
            FROM email_logs' . $whereSql . '
            ORDER BY created_at DESC, id DESC
            LIMIT ' . $perPage . ' OFFSET ' . $offset;
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    return [
        'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'total_pages' => $totalPages,
    ];
}

/**
 * Load one complete email record for an authorized on-demand detail view.
 */
function getEmailLogById(int $id): ?array
{
    if ($id <= 0) return null;
    $db = getDb();
    ensureEmailLogsSchema($db);
    $stmt = $db->prepare('SELECT * FROM email_logs WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Retry only a failed, safely replayable email log.
 *
 * @return array{success:bool,message:string,http_status:int,log_id:int|null}
 */
function retryFailedEmailLog(int $id): array
{
    $email = getEmailLogById($id);
    if (!$email) {
        return ['success' => false, 'message' => 'Email log not found.', 'http_status' => 404, 'log_id' => $id ?: null];
    }
    if ((string)$email['status'] !== 'failed') {
        return [
            'success' => false,
            'message' => 'Only failed emails can be retried.',
            'http_status' => 409,
            'log_id' => $id,
        ];
    }
    if (strpos((string)$email['body_text'], '[REDACTED]') !== false) {
        return [
            'success' => false,
            'message' => 'This email contains a redacted security token. Generate a new verification or reset message instead.',
            'http_status' => 409,
            'log_id' => $id,
        ];
    }

    $db = getDb();
    $rootId = (int)($email['parent_log_id'] ?? 0);
    if ($rootId <= 0) $rootId = $id;
    $guard = $db->prepare(
        "SELECT id FROM email_logs
         WHERE parent_log_id = :root_id AND status IN ('pending', 'sent', 'dev_file')
         ORDER BY id DESC LIMIT 1"
    );
    $guard->execute([':root_id' => $rootId]);
    if ($guard->fetchColumn() !== false) {
        return [
            'success' => false,
            'message' => 'A retry for this email was already queued or completed.',
            'http_status' => 409,
            'log_id' => $id,
        ];
    }
    $attempt = $db->prepare(
        'SELECT COALESCE(MAX(attempt_number), 1)
         FROM email_logs
         WHERE id = :root_id OR parent_log_id = :root_id'
    );
    $attempt->execute([':root_id' => $rootId]);
    $attemptNumber = (int)$attempt->fetchColumn() + 1;

    $sent = sendEmail(
        (string)$email['to_email'],
        (string)$email['subject'],
        (string)$email['body_text'],
        !empty($email['reply_to']) ? (string)$email['reply_to'] : null,
        [
            'event_type' => (string)($email['event_type'] ?? 'general'),
            'customer_id' => (int)($email['customer_id'] ?? 0),
            'order_id' => (int)($email['order_id'] ?? 0),
            'attempt_number' => $attemptNumber,
            'parent_log_id' => $rootId,
        ]
    );
    $latestStmt = $db->prepare(
        'SELECT id, status FROM email_logs
         WHERE parent_log_id = :root_id AND attempt_number = :attempt_number
         ORDER BY id DESC LIMIT 1'
    );
    $latestStmt->execute([':root_id' => $rootId, ':attempt_number' => $attemptNumber]);
    $latest = $latestStmt->fetch(PDO::FETCH_ASSOC);
    return [
        'success' => $sent,
        'message' => $sent ? 'Email retry completed.' : 'Email retry failed again.',
        'http_status' => $sent ? 200 : 502,
        'log_id' => $latest ? (int)$latest['id'] : null,
    ];
}

/**
 * Search products by term.  Returns products whose name or description contains the term.
 *
 * @param string $term
 * @return array
 */
// legacy search wrapper preserved below

/**
 * New wrapper to centralize product search behavior. Use this from pages
 * so search logic lives in one place and can be adjusted for different
 * DB drivers or performance optimizations without changing templates.
 *
 * @param string $term
 * @param PDO|null $db Optional PDO instance to use (helps testing)
 * @return array
 */
function getProductsBySearch(string $term, ?PDO $db = null): array
{
    $db = $db ?? getDb();
    $term = normalizeScalar($term, 150, '');
    if ($term === '') return [];
    $stmt = $db->query('SELECT ' . PRODUCT_PUBLIC_COLUMNS . ' FROM products WHERE is_hidden = 0 ORDER BY name ASC');
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $matches = [];
    foreach ($rows as $row) {
        $score = scoreProductSearchMatch($term, $row);
        if ($score > 0) {
            $row['score'] = $score;
            $matches[] = $row;
        }
    }
    usort($matches, function ($a, $b) {
        $scoreDiff = (int)$b['score'] - (int)$a['score'];
        return $scoreDiff !== 0 ? $scoreDiff : strcmp((string)$a['name'], (string)$b['name']);
    });
    return $matches;
}

// Keep the old name for backward compatibility
function searchProducts(string $term): array
{
    return getProductsBySearch($term);
}

/**
 * Return compact suggestions for typeahead dropdown.
 * @param string $term
 * @param int $limit
 * @return array[] {id,name,description,price}
 */
function getProductSuggestions(string $term, int $limit = 8): array
{
    $db = getDb();
    $term = normalizeScalar($term, 150, '');
    if ($term === '') return [];
    $rows = getProductSuggestionsLimited($term, $limit, $db);
    if (!$rows) return [];
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)($r['id'] ?? 0),
            'name' => getProductDisplayName($r),
            'description' => getProductDescription($r),
            'price' => getProductPrice($r)
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * Build a normalized search key removing separators and X when it is
 * dimension punctuation, as in 444 vs 4x4x4.
 */
function normalizeSearchKey(string $s): string
{
    $u = strtoupper(trim($s));
    // Treat the dimensions 4X4 and 444 as equivalent without stripping X
    // from ordinary words such as "BOX".
    $u = preg_replace('/(?<=\d)X(?=\d)/', '', $u);
    return (string)preg_replace('/[^A-Z0-9]/', '', $u);
}

/**
 * Return normalized tokens for order-independent search matching.
 *
 * @return string[]
 */
function getSearchTokens(string $text): array
{
    $normalized = mb_strtolower(trim($text));
    $parts = preg_split('/[^[:alnum:]]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) return [];
    return array_values(array_unique(array_map('strval', $parts)));
}

/**
 * Extract ordered box/dimension sequences without changing ordinary text.
 *
 * @return array<int,array{raw:string,canonical:string,compact:string}>
 */
function extractSearchDimensions(string $text): array
{
    $pattern = '~(?<![[:alnum:]])\d+(?:\.\d+)?(?:\s*[x×]\s*\d+(?:\.\d+)?){1,}(?![[:alnum:]])~iu';
    if (!preg_match_all($pattern, $text, $matches)) return [];

    $dimensions = [];
    foreach ($matches[0] as $raw) {
        $parts = preg_split('/\s*[x×]\s*/iu', trim((string)$raw), -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts || count($parts) < 2) continue;
        $normalizedParts = [];
        foreach ($parts as $part) {
            $number = (string)$part;
            if (strpos($number, '.') !== false) {
                $number = rtrim(rtrim($number, '0'), '.');
            }
            $normalizedParts[] = $number === '' ? '0' : $number;
        }
        $canonical = implode('x', $normalizedParts);
        $compact = strpos($canonical, '.') === false
            ? (string)preg_replace('/[^0-9]/', '', $canonical)
            : '';
        $dimensions[$canonical] = [
            'raw' => trim((string)$raw),
            'canonical' => $canonical,
            'compact' => $compact,
        ];
    }
    return array_values($dimensions);
}

/**
 * Remove dimension sequences so their separators and repeated numbers do not
 * distort ordinary token matching.
 */
function removeSearchDimensions(string $text): string
{
    $pattern = '~(?<![[:alnum:]])\d+(?:\.\d+)?(?:\s*[x×]\s*\d+(?:\.\d+)?){1,}(?![[:alnum:]])~iu';
    return trim((string)preg_replace($pattern, ' ', $text));
}

/**
 * Score a product against all query tokens. A score of zero means no match.
 * Phrase and prefix matches retain extra weight for relevance.
 */
function scoreProductSearchMatch(string $query, array $product): int
{
    $query = trim($query);
    if ($query === '') return 0;
    $name = (string)($product['name'] ?? '');
    $description = (string)($product['description'] ?? '');
    $haystack = trim($name . ' ' . $description);
    $queryDimensions = extractSearchDimensions($query);
    $candidateDimensions = extractSearchDimensions($haystack);
    $candidateCanonical = array_fill_keys(array_map(function (array $dimension): string {
        return $dimension['canonical'];
    }, $candidateDimensions), true);
    $candidateCompact = array_fill_keys(array_values(array_filter(array_map(function (array $dimension): string {
        return $dimension['compact'];
    }, $candidateDimensions))), true);

    $dimensionScore = 0;
    $matchedAliasTokens = [];
    foreach ($queryDimensions as $queryDimension) {
        $matched = false;
        if (isset($candidateCanonical[$queryDimension['canonical']])) {
            $dimensionScore += 1000;
            $matched = true;
        } elseif (isset($candidateCompact[$queryDimension['compact']])) {
            $dimensionScore += 900;
            $matched = true;
        }
        if (!$matched) return 0;
    }

    $allQueryTokens = getSearchTokens($query);
    foreach ($allQueryTokens as $queryToken) {
        if (strlen($queryToken) < 3 || !ctype_digit($queryToken)) continue;
        if (isset($candidateCompact[$queryToken])) {
            $matchedAliasTokens[$queryToken] = true;
            $dimensionScore += 950;
        }
    }

    $tokens = getSearchTokens(removeSearchDimensions($query));
    if ($matchedAliasTokens) {
        $tokens = array_values(array_filter($tokens, function (string $token) use ($matchedAliasTokens): bool {
            return !isset($matchedAliasTokens[$token]);
        }));
    }
    $haystackTokens = getSearchTokens($haystack);
    $score = $dimensionScore;

    foreach ($tokens as $token) {
        $matched = false;
        foreach ($haystackTokens as $candidate) {
            $normalizedToken = normalizeSearchKey($token);
            $normalizedCandidate = normalizeSearchKey($candidate);
            if (mb_stripos($candidate, $token) !== false
                || ($normalizedToken !== '' && strpos($normalizedCandidate, $normalizedToken) !== false)
            ) {
                $matched = true;
                break;
            }
        }
        if (!$matched) return 0;
        $score += 10;
    }

    $lowerQuery = mb_strtolower($query);
    if (mb_stripos($name, $lowerQuery) === 0) $score += 160;
    elseif (mb_stripos($name, $lowerQuery) !== false) $score += 100;
    if (mb_stripos($description, $lowerQuery) === 0) $score += 80;
    elseif (mb_stripos($description, $lowerQuery) !== false) $score += 50;

    $normalizedQuery = normalizeSearchKey($query);
    $normalizedName = normalizeSearchKey($name);
    $normalizedDescription = normalizeSearchKey($description);
    if ($normalizedQuery !== '') {
        if (strpos($normalizedName, $normalizedQuery) === 0) $score += 140;
        elseif (strpos($normalizedName, $normalizedQuery) !== false) $score += 40;
        if (strpos($normalizedDescription, $normalizedQuery) === 0) $score += 60;
        elseif (strpos($normalizedDescription, $normalizedQuery) !== false) $score += 30;
    }
    return $score;
}

/**
 * Return products from cache only (APCu or file) without touching the DB.
 * Useful for fast suggestions when DB connectivity is slow.
 */
function getAllProductsCachedOnly(): array
{
    // APCu cache
    $cacheKey = 'daytona_all_products_v1';
    if (function_exists('apcu_fetch')) {
        $cached = @apcu_fetch($cacheKey, $ok);
        if ($ok && is_array($cached)) return $cached;
    }
    // File cache
    $cacheFile = __DIR__ . '/../data/cache_products.json';
    if (is_readable($cacheFile)) {
        $json = @file_get_contents($cacheFile);
        $arr = json_decode($json, true);
        if (is_array($arr)) return $arr;
    }
    return [];
}

/**
 * Compute suggestions from a provided product list using fuzzy scoring.
 */
function buildSuggestionsFromList(string $term, array $list, int $limit = 8): array
{
    $term = normalizeScalar($term, 150, '');
    if ($term === '') return [];
    $out = [];
    foreach ($list as $p) {
        if (!empty($p['is_hidden'])) continue;
        $score = scoreProductSearchMatch($term, $p);
        if ($score > 0) {
            $out[] = [
                'id' => (int)($p['id'] ?? 0),
                'name' => getProductDisplayName($p),
                'description' => getProductDescription($p),
                'price' => getProductPrice($p),
                'score' => $score
            ];
        }
    }
    if (!$out) return [];
    usort($out, function($a, $b){ $d = ($b['score'] ?? 0) - ($a['score'] ?? 0); if ($d !== 0) return $d; return strcmp((string)$a['name'], (string)$b['name']); });
    // Trim to limit and drop score
    $res = [];
    foreach ($out as $row) {
        $res[] = [ 'id'=>$row['id'], 'name'=>$row['name'], 'description'=>$row['description'], 'price'=>$row['price'] ];
        if (count($res) >= $limit) break;
    }
    return $res;
}

/**
 * Optimized limited suggestions query: select only fields needed and apply a LIMIT.
 * Uses same fuzzy scoring approach but constrains output size for responsiveness.
 */
function getProductSuggestionsLimited(string $term, int $limit = 8, ?PDO $db = null): array
{
    $db = $db ?? getDb();
    $limit = max(1, min(50, (int)$limit));
    $term = normalizeScalar($term, 150, '');
    if ($term === '') return [];

    $stmt = $db->query(
        'SELECT id, name, description, price, deal, deal_price, is_hidden
         FROM products
         WHERE is_hidden = 0
         ORDER BY name ASC'
    );
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $ranked = [];
    foreach ($rows as $row) {
        $score = scoreProductSearchMatch($term, $row);
        if ($score > 0) {
            $row['score'] = $score;
            $ranked[] = $row;
        }
    }
    usort($ranked, function ($a, $b) {
        $scoreDiff = (int)$b['score'] - (int)$a['score'];
        return $scoreDiff !== 0 ? $scoreDiff : strcmp((string)$a['name'], (string)$b['name']);
    });
    return array_slice($ranked, 0, $limit);
}

/**
 * Ensure the order decision metadata required for guarded transitions exists.
 */
function ensureOrderDecisionSchema(PDO $db): void
{
    $driver = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $columns = [];
    if ($driver === 'sqlite') {
        $columns = $db->query('PRAGMA table_info(orders)')->fetchAll(PDO::FETCH_ASSOC);
        $columns = array_map(function (array $column): string {
            return (string)$column['name'];
        }, $columns);
    } else {
        $columns = $db->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_ASSOC);
        $columns = array_map(function (array $column): string {
            return (string)($column['Field'] ?? '');
        }, $columns);
    }

    $definitions = [
        'manager_note' => $driver === 'sqlite' ? 'TEXT NULL' : 'TEXT NULL',
        'decision_request_token' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(64) NULL',
        'decision_email_status' => $driver === 'sqlite'
            ? "TEXT NULL DEFAULT 'pending'"
            : "VARCHAR(16) NOT NULL DEFAULT 'pending'",
    ];
    foreach ($definitions as $name => $definition) {
        if (!in_array($name, $columns, true)) {
            $db->exec('ALTER TABLE orders ADD COLUMN ' . $name . ' ' . $definition);
        }
    }
}

/**
 * Apply a single Pending -> Approved/Rejected transition and its notification.
 * Replays carrying the same request token return the persisted result without
 * sending another email.
 *
 * @return array{success:bool,transitioned:bool,idempotent:bool,message:string,http_status:int}
 */
function updateOrderStatus(
    int $orderId,
    string $status,
    ?string $managerNote = null,
    ?string $requestToken = null
): array
{
    if (!in_array($status, ['Approved', 'Rejected'], true)) {
        return [
            'success' => false,
            'transitioned' => false,
            'idempotent' => false,
            'message' => 'Invalid order decision.',
            'http_status' => 422,
        ];
    }

    $requestToken = trim((string)$requestToken);
    if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $requestToken)) {
        return [
            'success' => false,
            'transitioned' => false,
            'idempotent' => false,
            'message' => 'Invalid request token.',
            'http_status' => 422,
        ];
    }

    $db = getDb();
    ensureOrderDecisionSchema($db);

    $note = $managerNote !== null ? trim($managerNote) : '';
    $stmt = $db->prepare(
        "UPDATE orders
         SET status = :status,
             manager_note = :manager_note,
             decision_request_token = :request_token,
             decision_email_status = 'sending'
         WHERE id = :id AND status = 'Pending'"
    );
    $stmt->execute([
        ':status' => $status,
        ':manager_note' => $note !== '' ? $note : null,
        ':request_token' => $requestToken,
        ':id' => $orderId,
    ]);

    $query = $db->prepare(
        'SELECT o.id, o.customer_id, o.status, o.po_number, o.manager_note, o.decision_request_token,
                o.decision_email_status, c.name AS customer_name, c.business_name,
                c.email AS customer_email
         FROM orders o
         JOIN customers c ON o.customer_id = c.id
         WHERE o.id = :id'
    );
    $query->execute([':id' => $orderId]);
    $order = $query->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return [
            'success' => false,
            'transitioned' => false,
            'idempotent' => false,
            'message' => 'Order not found.',
            'http_status' => 404,
        ];
    }

    $transitioned = (int)$stmt->rowCount() === 1;
    if (!$transitioned) {
        $sameRequest = hash_equals((string)($order['decision_request_token'] ?? ''), $requestToken)
            && (string)$order['status'] === $status;
        if ($sameRequest) {
            $emailState = (string)($order['decision_email_status'] ?? '');
            return [
                'success' => $emailState === 'sent',
                'transitioned' => false,
                'idempotent' => true,
                'message' => $emailState === 'sent'
                    ? 'This order decision and email were already completed.'
                    : 'This request was already applied, but its email result could not be retried safely.',
                'http_status' => $emailState === 'sent' ? 200 : 409,
            ];
        }
        return [
            'success' => false,
            'transitioned' => false,
            'idempotent' => false,
            'message' => 'Only a pending order can be approved or rejected; this order has changed already.',
            'http_status' => 409,
        ];
    }

    $emailState = 'failed';
    $emailSent = false;
    try {
        if (empty($order['customer_email'])) {
            throw new RuntimeException('The customer does not have an email address.');
        }

        $identity = formatCustomerIdentity($order);
        $poText = !empty($order['po_number']) ? ' (PO: ' . $order['po_number'] . ')' : '';
        $subject = 'Your Order #' . $order['id'] . ' has been updated' . $poText;
        $message = 'Hello ' . $identity . ",\n\n"
            . 'Your order #' . $order['id']
            . (!empty($poText) ? ' - PO: ' . $order['po_number'] : '')
            . ' has been ' . strtolower($status) . ".\n";
        if ($note !== '') {
            $message .= "\nMessage from our team:\n" . $note . "\n";
        }
        $message .= "\nYou can log in to your account to view the details.\n\n";
        $message .= 'Thank you for shopping with us.';

        $emailSent = sendEmail((string)$order['customer_email'], $subject, $message, null, [
            'event_type' => strtolower($status) === 'approved' ? 'order_approved' : 'order_rejected',
            'customer_id' => (int)($order['customer_id'] ?? 0),
            'order_id' => $orderId,
        ]);
        if (!$emailSent) {
            throw new RuntimeException('The customer notification could not be delivered.');
        }
        $emailState = 'sent';
    } catch (Throwable $e) {
        error_log('updateOrderStatus email error for order ' . $orderId . ': ' . $e->getMessage());
    }

    $emailUpdate = $db->prepare(
        'UPDATE orders SET decision_email_status = :email_status
         WHERE id = :id AND decision_request_token = :request_token'
    );
    $emailUpdate->execute([
        ':email_status' => $emailState,
        ':request_token' => $requestToken,
        ':id' => $orderId,
    ]);

    return [
        'success' => $emailSent,
        'transitioned' => true,
        'idempotent' => false,
        'message' => $emailSent
            ? 'Order ' . strtolower($status) . ' and customer notified.'
            : 'Order ' . strtolower($status) . ', but the customer notification failed. The order will not be retried automatically.',
        'http_status' => $emailSent ? 200 : 502,
    ];
}

/**
 * Retrieve all items belonging to a specific order.
 *
 * @param int $orderId
 * @return array
 */
function getOrderItems(int $orderId): array
{
    $db = getDb();
    $stmt = $db->prepare('SELECT * FROM order_items WHERE order_id = :order_id');
    $stmt->execute([':order_id' => $orderId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Archive or unarchive an order by setting the archived flag.  When an
 * order is archived it will not appear in the default order list but
 * remains in the database so that its ID stays consistent.  Passing
 * false for $archive will unarchive the order.
 *
 * @param int $orderId
 * @param bool $archive
 */
function archiveOrder(int $orderId, bool $archive = true): void
{
    $db = getDb();
    $stmt = $db->prepare('UPDATE orders SET archived = :archived WHERE id = :id');
    $stmt->execute([
        ':archived' => $archive ? 1 : 0,
        ':id' => $orderId
    ]);
}

/**
 * Delete a customer along with all of their orders and related order items.
 * This action will remove the customer record and any associated orders
 * and order_items.  Order and product ID sequences are not reset so
 * other orders retain their original IDs.  Use cautiously because this
 * operation cannot be undone.
 *
 * @param int $customerId
 */
function deleteCustomer(int $customerId): void
{
    $db = getDb();
    $db->beginTransaction();
    try {
        // Find all orders for this customer
        $stmtOrders = $db->prepare('SELECT id FROM orders WHERE customer_id = :cust');
        $stmtOrders->execute([':cust' => $customerId]);
        $orderIds = $stmtOrders->fetchAll(PDO::FETCH_COLUMN, 0);
        if (!empty($orderIds)) {
            // Prepare placeholders for IN clause
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            // Delete order items referencing these orders
            $delItems = $db->prepare('DELETE FROM order_items WHERE order_id IN (' . $placeholders . ')');
            $delItems->execute($orderIds);
            // Delete the orders themselves
            $delOrders = $db->prepare('DELETE FROM orders WHERE id IN (' . $placeholders . ')');
            $delOrders->execute($orderIds);
        }
        // Delete customer
        $delCust = $db->prepare('DELETE FROM customers WHERE id = :id');
        $delCust->execute([':id' => $customerId]);
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

// Do not close the PHP tag to prevent accidental output from trailing whitespace.
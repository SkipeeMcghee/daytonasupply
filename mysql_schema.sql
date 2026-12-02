-- MySQL schema for Daytona Supply website
--
-- This file defines the MySQL tables used by the Daytona Supply application.
-- It has been updated to match the fields used in the PHP code (customers,
-- products, orders, order_items and admin) and to respect common MySQL
-- limitations.  In particular, the email field is limited to 191
-- characters so a UTF‑8 collation can be used with a UNIQUE index on
-- older MySQL installs where index keys cannot exceed 767 bytes.

CREATE TABLE IF NOT EXISTS customers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    business_name VARCHAR(255),
    phone VARCHAR(50),
    -- limit email to 191 chars so the UNIQUE index fits within 767 bytes
    email VARCHAR(191) NOT NULL,
    -- discrete address columns (line1/line2/city/state/postal)
    billing_line1 TEXT,
    billing_line2 TEXT,
    billing_city TEXT,
    billing_state TEXT,
    billing_postal_code TEXT,
    shipping_line1 TEXT,
    shipping_line2 TEXT,
    shipping_city TEXT,
    shipping_state TEXT,
    shipping_postal_code TEXT,
    password_hash VARCHAR(255) NOT NULL,
    -- email verification status (0 = unverified, 1 = verified)
    is_verified TINYINT(1) DEFAULT 0,
    -- verification token for new registrations
    verification_token VARCHAR(255),
    -- hashed password reset token and expiry
    reset_token VARCHAR(255),
    reset_token_expires DATETIME,
    UNIQUE KEY uq_customers_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_logs (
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
    error_message TEXT NULL,
    KEY idx_email_logs_created (created_at, id),
    KEY idx_email_logs_to_email (to_email(191)),
    KEY idx_email_logs_event_created (event_type, created_at),
    KEY idx_email_logs_status_created (status, created_at),
    KEY idx_email_logs_customer_created (customer_id, created_at),
    KEY idx_email_logs_order_created (order_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    qty INT NULL DEFAULT NULL,
    qty_updated_at DATETIME NULL DEFAULT NULL,
    price DECIMAL(10,2) NOT NULL,
    deal TINYINT(1) DEFAULT 0,
    deal_price DECIMAL(10,2) NULL,
    is_hidden TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ordered marketplace-ready image galleries, associated by stable SKU/name.
CREATE TABLE IF NOT EXISTS product_images (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_sku VARCHAR(180) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    filename VARCHAR(255) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_product_images_filename (filename),
    KEY idx_product_images_gallery (product_sku, sort_order, id),
    KEY idx_product_images_primary (product_sku, is_primary)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    -- order status: Pending, Approved or Rejected
    status ENUM('Pending','Approved','Rejected') DEFAULT 'Pending',
    -- total price of the order at time of creation
    total DECIMAL(10,2) NOT NULL,
    -- date/time when the order was created
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- archived flag: 0 = active, 1 = archived
    archived TINYINT(1) NOT NULL DEFAULT 0,
    manager_note TEXT NULL,
    decision_request_token VARCHAR(64) NULL,
    decision_email_status VARCHAR(16) NOT NULL DEFAULT 'pending',
    -- purchase order number captured from checkout
    po_number VARCHAR(255) NULL,
    -- FK to customers table
    CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    -- index on customer_id to improve lookups
    KEY idx_orders_customer_id (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    product_id INT NOT NULL,
    quantity INT NOT NULL,
    -- foreign key constraints and indexes
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
    KEY idx_order_items_order_id (order_id),
    KEY idx_order_items_product_id (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin (
    id INT AUTO_INCREMENT PRIMARY KEY,
    password_hash VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-customer favorites table
CREATE TABLE IF NOT EXISTS favorites (
    id INT NOT NULL,
    sku VARCHAR(255) NOT NULL,
    PRIMARY KEY (id, sku),
    CONSTRAINT fk_favorites_customer FOREIGN KEY (id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Manager-controlled product taxonomy.
CREATE TABLE IF NOT EXISTS category_groups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(128) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_category_groups_name (name),
    KEY idx_category_groups_order (active, sort_order, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    group_id INT NOT NULL,
    parent_id INT NULL,
    name VARCHAR(128) NOT NULL,
    slug VARCHAR(160) NOT NULL,
    image_path VARCHAR(255) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    featured_homepage TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_categories_slug (slug),
    KEY idx_categories_tree (group_id, parent_id, active, sort_order, id),
    CONSTRAINT fk_categories_group FOREIGN KEY (group_id) REFERENCES category_groups(id),
    CONSTRAINT fk_categories_parent FOREIGN KEY (parent_id) REFERENCES categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS category_product_assignments (
    category_id INT NOT NULL,
    product_sku VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    PRIMARY KEY (category_id, product_sku),
    KEY idx_category_assignments_sku (product_sku),
    CONSTRAINT fk_category_assignments_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
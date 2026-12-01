-- Sense ERP v250: Seller assignment fields
-- Run this file once in phpMyAdmin if the automatic migration was blocked.
-- It is safe to run more than once.

CREATE TABLE IF NOT EXISTS company_sellers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    name VARCHAR(150) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_company_seller_name(company_id,name),
    UNIQUE KEY uq_company_seller_user(company_id,user_id),
    KEY idx_company_sellers_active(company_id,is_active,name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add transactions.seller_id only when it is not already present.
SET @seller_column_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'transactions'
      AND COLUMN_NAME = 'seller_id'
);
SET @seller_ddl = IF(
    @seller_column_exists = 0,
    'ALTER TABLE transactions ADD COLUMN seller_id INT UNSIGNED NULL',
    'SELECT 1'
);
PREPARE seller_stmt FROM @seller_ddl;
EXECUTE seller_stmt;
DEALLOCATE PREPARE seller_stmt;

-- Add product_requests.seller_id only when it is not already present.
SET @seller_column_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'product_requests'
      AND COLUMN_NAME = 'seller_id'
);
SET @seller_ddl = IF(
    @seller_column_exists = 0,
    'ALTER TABLE product_requests ADD COLUMN seller_id INT UNSIGNED NULL',
    'SELECT 1'
);
PREPARE seller_stmt FROM @seller_ddl;
EXECUTE seller_stmt;
DEALLOCATE PREPARE seller_stmt;

-- Supporting indexes. Duplicate-index errors are harmless; these are optional.

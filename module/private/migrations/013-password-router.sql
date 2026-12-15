-- Сохраняет существующие пароли, подписки и заказы. Повторный импорт безопасен.
CREATE TABLE IF NOT EXISTS internet_password_recovery (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 original_fingerprint CHAR(64) NOT NULL,
 pending_hash VARCHAR(255) NOT NULL,
 requested_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 FOREIGN KEY (user_id) REFERENCES internet_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS internet_router_installations (
 order_id CHAR(32) PRIMARY KEY,
 address VARCHAR(500) NOT NULL,
 distance_km INT UNSIGNED NOT NULL,
 travel_fee INT UNSIGNED NOT NULL,
 base_price INT UNSIGNED NOT NULL,
 monthly_fee INT UNSIGNED NULL,
 first_month_included TINYINT UNSIGNED NOT NULL DEFAULT 0,
 FOREIGN KEY (order_id) REFERENCES internet_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

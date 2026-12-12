-- Продление нескольких подписок одним платежом; повторный импорт безопасен.
-- Таблица 010 сохраняется для совместимости и истории старых заявок.
CREATE TABLE IF NOT EXISTS internet_order_renewal_items (
 order_id CHAR(32) NOT NULL,
 subscription_name VARCHAR(100) NOT NULL,
 subscription_id BIGINT UNSIGNED NULL,
 pricing_device_count INT UNSIGNED NOT NULL,
 unit_price INT UNSIGNED NOT NULL,
 applied_at DATETIME NULL,
 previous_expires_at DATETIME NULL,
 new_expires_at DATETIME NULL,
 renewed_by BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (order_id,subscription_name),
 FOREIGN KEY (order_id) REFERENCES internet_orders(id) ON DELETE CASCADE,
 FOREIGN KEY (subscription_id) REFERENCES internet_subscriptions(id) ON DELETE SET NULL,
 FOREIGN KEY (renewed_by) REFERENCES internet_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

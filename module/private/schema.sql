CREATE TABLE IF NOT EXISTS internet_users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 first_name VARCHAR(80) NOT NULL,
 last_name VARCHAR(80) NOT NULL,
 telegram VARCHAR(100) NOT NULL,
 email VARCHAR(254) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_orders (
 id CHAR(32) PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 plan VARCHAR(20) NOT NULL,
 devices INT NOT NULL,
 amount INT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'created',
 payment_reference VARCHAR(500) NOT NULL DEFAULT '',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 submitted_at TIMESTAMP NULL,
 reviewed_at TIMESTAMP NULL,
 reviewed_by BIGINT UNSIGNED NULL,
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 INDEX (user_id,created_at), INDEX (status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_rate_limits (
 bucket CHAR(64) PRIMARY KEY,
 attempts INT NOT NULL,
 expires_at BIGINT NOT NULL,
 INDEX (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Дополнение к установленной версии. Пользователи, оплаты и настройки сохраняются.
CREATE TABLE IF NOT EXISTS internet_subscriptions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(100) NOT NULL UNIQUE,
 url TEXT NOT NULL,
 user_id BIGINT UNSIGNED NULL,
 assigned_at TIMESTAMP NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_order_subscriptions (
 order_id CHAR(32) NOT NULL,
 subscription_id BIGINT UNSIGNED NOT NULL,
 issued_by BIGINT UNSIGNED NOT NULL,
 issued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(order_id,subscription_id),
 FOREIGN KEY (order_id) REFERENCES internet_orders(id),
 FOREIGN KEY (subscription_id) REFERENCES internet_subscriptions(id),
 FOREIGN KEY (issued_by) REFERENCES internet_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_subscription_claims (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(100) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 reviewed_at TIMESTAMP NULL,
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 UNIQUE (user_id,name), INDEX(name,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_tickets (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 subject VARCHAR(160) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'open',
 user_seen_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 admin_seen_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 INDEX (user_id,updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_messages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 ticket_id BIGINT UNSIGNED NOT NULL,
 sender_id BIGINT UNSIGNED NOT NULL,
 is_admin BOOLEAN NOT NULL DEFAULT FALSE,
 body TEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (ticket_id) REFERENCES internet_tickets(id),
 FOREIGN KEY (sender_id) REFERENCES internet_users(id),
 INDEX (ticket_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_admin_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_key VARCHAR(100) NOT NULL UNIQUE,
 type VARCHAR(20) NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 order_id CHAR(32) NULL,
 title VARCHAR(200) NOT NULL,
 body TEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 read_at TIMESTAMP NULL,
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 INDEX (type,read_at,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_mail_outbox (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_id BIGINT UNSIGNED NOT NULL UNIQUE,
 recipient VARCHAR(254) NOT NULL,
 subject VARCHAR(200) NOT NULL,
 body TEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending',
 attempts INT NOT NULL DEFAULT 0,
 next_attempt_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 lease_until TIMESTAMP NULL,
 last_error VARCHAR(200) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 sent_at TIMESTAMP NULL,
 FOREIGN KEY (event_id) REFERENCES internet_admin_events(id),
 INDEX (status,next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Только новые таблицы. Имеющиеся аккаунты, заявки и подписки сохраняются.
CREATE TABLE IF NOT EXISTS internet_subscription_revocations (
 subscription_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 revoked_by BIGINT UNSIGNED NOT NULL,
 revoked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (subscription_id,user_id),
 FOREIGN KEY (subscription_id) REFERENCES internet_subscriptions(id),
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 FOREIGN KEY (revoked_by) REFERENCES internet_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_message_photos (
 id CHAR(32) PRIMARY KEY,
 message_id BIGINT UNSIGNED NOT NULL,
 uploader_id BIGINT UNSIGNED NOT NULL,
 mime VARCHAR(32) NOT NULL,
 file_name VARCHAR(180) NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 width INT UNSIGNED NOT NULL,
 height INT UNSIGNED NOT NULL,
 content MEDIUMBLOB NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (message_id) REFERENCES internet_messages(id),
 FOREIGN KEY (uploader_id) REFERENCES internet_users(id),
 INDEX (message_id), INDEX (uploader_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Отдельные ключи для роутеров, не подписочные ссылки.
CREATE TABLE IF NOT EXISTS internet_router_keys (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 label VARCHAR(100) NOT NULL,
 key_format VARCHAR(20) NOT NULL,
 key_value MEDIUMTEXT NOT NULL,
 key_hash CHAR(64) NOT NULL UNIQUE,
 user_id BIGINT UNSIGNED NULL,
 issued_by BIGINT UNSIGNED NOT NULL,
 assigned_at TIMESTAMP NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 FOREIGN KEY (issued_by) REFERENCES internet_users(id),
 INDEX (user_id), INDEX (label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Независимая таблица: существующие пользователи и подписки не изменяются.
CREATE TABLE IF NOT EXISTS internet_monitor (
 id TINYINT UNSIGNED PRIMARY KEY,
 enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
 subscription_url TEXT NULL,
 token_hash CHAR(64) NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 results MEDIUMTEXT NULL,
 reported_at DATETIME NULL,
 source_status VARCHAR(24) NULL,
 mail_checked_at DATETIME NULL,
 mail_last_sent INT UNSIGNED NOT NULL DEFAULT 0,
 mail_last_failed INT UNSIGNED NOT NULL DEFAULT 0,
 main_host VARCHAR(253) NULL,
 main_port SMALLINT UNSIGNED NOT NULL DEFAULT 443,
 main_state VARCHAR(16) NULL,
 main_latency_ms INT UNSIGNED NULL,
 main_checked_at DATETIME NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Дополнение к установленному кабинету: существующие данные сохраняются.
-- Импортировать в ту же базу, которая указана в private/config.php.
CREATE TABLE IF NOT EXISTS internet_keenetic_access (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
 updated_by BIGINT UNSIGNED NOT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 FOREIGN KEY (updated_by) REFERENCES internet_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_keenetic_files (
 id CHAR(32) PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 file_name VARCHAR(180) NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 content MEDIUMBLOB NOT NULL,
 uploaded_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES internet_users(id),
 FOREIGN KEY (uploaded_by) REFERENCES internet_users(id),
 INDEX (user_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Общее объявление сайта. Повторный импорт сохраняет изменённый текст и видимость.
CREATE TABLE IF NOT EXISTS internet_service_notice (
 id TINYINT UNSIGNED PRIMARY KEY,
 enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
 message TEXT NOT NULL,
 updated_by BIGINT UNSIGNED NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO internet_service_notice(id,enabled,message) VALUES
 (1,1,'Сервис работает исправно только через Wi-Fi. На мобильной связи наблюдается сбой или ограничение доступа.');

-- Цвет общего статуса. Текст и видимость объявления из v14 сохраняются.
CREATE TABLE IF NOT EXISTS internet_service_state (
 id TINYINT UNSIGNED PRIMARY KEY,
 level VARCHAR(12) NOT NULL DEFAULT 'warning',
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO internet_service_state(id,level) VALUES (1,'warning');
-- В истории оплаты сохраняется только название удалённой подписки, без ссылки.
CREATE TABLE IF NOT EXISTS internet_order_deleted_subscriptions (
 order_id CHAR(32) NOT NULL,
 name VARCHAR(100) NOT NULL,
 deleted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 deleted_by BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY (order_id,name),
 FOREIGN KEY (order_id) REFERENCES internet_orders(id),
 FOREIGN KEY (deleted_by) REFERENCES internet_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Сроки ссылок и количество оплаченных месяцев. Старые ссылки остаются без срока до настройки администратором.
CREATE TABLE IF NOT EXISTS internet_subscription_terms (
 subscription_id BIGINT UNSIGNED PRIMARY KEY,
 kind VARCHAR(16) NOT NULL,
 expires_at DATETIME NULL,
 anchor_day TINYINT UNSIGNED NULL,
 updated_by BIGINT UNSIGNED NOT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (subscription_id) REFERENCES internet_subscriptions(id) ON DELETE CASCADE,
 FOREIGN KEY (updated_by) REFERENCES internet_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_order_terms (
 order_id CHAR(32) PRIMARY KEY,
 months TINYINT UNSIGNED NOT NULL DEFAULT 1,
 FOREIGN KEY (order_id) REFERENCES internet_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Даты изменения содержимого, уведомления клиентов, шаблоны и Web Push.
CREATE TABLE IF NOT EXISTS internet_resource_updates (
 resource_type VARCHAR(20) NOT NULL,
 resource_id BIGINT UNSIGNED NOT NULL,
 content_updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 PRIMARY KEY(resource_type,resource_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_client_notifications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 event_key VARCHAR(120) NOT NULL,
 type VARCHAR(32) NOT NULL,
 title VARCHAR(200) NOT NULL,
 body TEXT NOT NULL,
 target VARCHAR(24) NOT NULL,
 target_id BIGINT UNSIGNED NULL,
 target_ref VARCHAR(64) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 read_at TIMESTAMP NULL,
 UNIQUE(user_id,event_key),
 FOREIGN KEY(user_id) REFERENCES internet_users(id),
 INDEX(user_id,read_at,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_reply_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 title VARCHAR(100) NOT NULL,
 body TEXT NOT NULL,
 updated_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(updated_by) REFERENCES internet_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_push_settings (
 id TINYINT UNSIGNED PRIMARY KEY,
 enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
 public_key VARCHAR(100) NULL,
 private_key VARCHAR(100) NULL,
 subject VARCHAR(254) NULL,
 checked_at DATETIME NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO internet_push_settings(id) VALUES (1);
CREATE TABLE IF NOT EXISTS internet_push_devices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 endpoint TEXT NOT NULL,
 endpoint_hash CHAR(64) NOT NULL UNIQUE,
 p256dh VARCHAR(100) NOT NULL,
 auth VARCHAR(32) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(user_id) REFERENCES internet_users(id),
 INDEX(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_push_outbox (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 notification_id BIGINT UNSIGNED NOT NULL,
 device_id BIGINT UNSIGNED NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'pending',
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 lease_until DATETIME NULL,
 last_error VARCHAR(200) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 sent_at DATETIME NULL,
 UNIQUE(notification_id,device_id),
 FOREIGN KEY(notification_id) REFERENCES internet_client_notifications(id) ON DELETE CASCADE,
 FOREIGN KEY(device_id) REFERENCES internet_push_devices(id) ON DELETE CASCADE,
 INDEX(status,next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Отзыв входа при сбросе пароля и удалении аккаунта; длительный вход по защищённому cookie.
CREATE TABLE IF NOT EXISTS internet_auth_state (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 deleted_at DATETIME NULL,
 FOREIGN KEY(user_id) REFERENCES internet_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS internet_remember_tokens (
 selector CHAR(24) PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 validator_hash CHAR(64) NOT NULL,
 previous_hash CHAR(64) NULL,
 previous_until DATETIME NULL,
 password_fingerprint CHAR(64) NOT NULL,
 expires_at DATETIME NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(user_id) REFERENCES internet_users(id),
 INDEX(user_id), INDEX(expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Продление существующей подписки после ручного подтверждения оплаты.
-- Импортировать в действующую базу кабинета после предыдущих миграций.
CREATE TABLE IF NOT EXISTS internet_order_renewals (
 order_id CHAR(32) PRIMARY KEY,
 subscription_id BIGINT UNSIGNED NULL,
 subscription_name VARCHAR(100) NOT NULL,
 applied_at DATETIME NULL,
 previous_expires_at DATETIME NULL,
 new_expires_at DATETIME NULL,
 renewed_by BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (order_id) REFERENCES internet_orders(id) ON DELETE CASCADE,
 FOREIGN KEY (subscription_id) REFERENCES internet_subscriptions(id) ON DELETE SET NULL,
 FOREIGN KEY (renewed_by) REFERENCES internet_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Коды устройств OpenWrt: доступ только к одной ссылке/ключу конкретного клиента.
CREATE TABLE IF NOT EXISTS internet_router_devices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 selector CHAR(24) NOT NULL UNIQUE,
 token_hash CHAR(64) NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 password_fingerprint CHAR(64) NOT NULL,
 resource_type VARCHAR(20) NOT NULL,
 resource_id BIGINT UNSIGNED NOT NULL,
 label VARCHAR(100) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 last_seen_at DATETIME NULL,
 last_state VARCHAR(30) NULL,
 last_revision CHAR(64) NULL,
 client_version VARCHAR(30) NULL,
 FOREIGN KEY(user_id) REFERENCES internet_users(id) ON DELETE CASCADE,
 INDEX(user_id), INDEX(resource_type,resource_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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

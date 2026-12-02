CREATE DATABASE IF NOT EXISTS isitonline CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE isitonline;

CREATE TABLE IF NOT EXISTS users (
  id CHAR(36) NOT NULL PRIMARY KEY,
  email VARCHAR(254) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  email_verified_at DATETIME NULL,
  status ENUM('active','disabled','pending') NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS profiles (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL UNIQUE,
  full_name VARCHAR(100) NOT NULL DEFAULT '',
  email VARCHAR(254) NOT NULL DEFAULT '',
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_roles (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL UNIQUE,
  role ENUM('admin','manager','viewer') NOT NULL DEFAULT 'viewer',
  CONSTRAINT fk_roles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_subscriptions (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL UNIQUE,
  plan VARCHAR(32) NOT NULL DEFAULT 'free',
  max_domains INT NOT NULL DEFAULT 1,
  max_emails INT NOT NULL DEFAULT 1,
  stripe_customer_id VARCHAR(191) NULL,
  stripe_subscription_id VARCHAR(191) NULL,
  paypal_subscription_id VARCHAR(191) NULL,
  payment_provider VARCHAR(32) NULL DEFAULT 'none',
  status VARCHAR(32) NOT NULL DEFAULT 'trialing',
  current_period_start DATETIME NULL,
  current_period_end DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_subscriptions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_subscriptions_status_end (status, current_period_end)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS websites (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NULL,
  name VARCHAR(191) NOT NULL,
  url VARCHAR(2048) NOT NULL,
  owner_email TEXT NOT NULL,
  tracking_enabled TINYINT(1) NOT NULL DEFAULT 1,
  status VARCHAR(32) NOT NULL DEFAULT 'unknown',
  response_time_ms INT NULL,
  http_status_code INT NULL,
  last_error VARCHAR(500) NULL,
  last_checked_at DATETIME NULL,
  last_notified_status VARCHAR(32) NULL DEFAULT 'unknown',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_websites_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_websites_tracking (tracking_enabled),
  INDEX idx_websites_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS activity_logs (
  id CHAR(36) NOT NULL PRIMARY KEY,
  website_id CHAR(36) NULL,
  event_type VARCHAR(64) NOT NULL,
  message TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_activity_website FOREIGN KEY (website_id) REFERENCES websites(id) ON DELETE SET NULL,
  INDEX idx_activity_created (created_at),
  INDEX idx_activity_website (website_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payments (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  payment_method VARCHAR(24) NOT NULL,
  transaction_id VARCHAR(191) NULL UNIQUE,
  order_id VARCHAR(191) NULL UNIQUE,
  status VARCHAR(32) NOT NULL DEFAULT 'pending',
  plan VARCHAR(32) NULL,
  metadata JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_payments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_payments_user_created (user_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS site_settings (
  id CHAR(36) NOT NULL PRIMARY KEY,
  setting_key VARCHAR(128) NOT NULL UNIQUE,
  setting_value LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS smtp_settings (
  id CHAR(36) NOT NULL PRIMARY KEY,
  host VARCHAR(255) NOT NULL DEFAULT 'smtp.gmail.com',
  port INT NOT NULL DEFAULT 587,
  email VARCHAR(254) NOT NULL DEFAULT '',
  password TEXT NOT NULL,
  encryption VARCHAR(8) NOT NULL DEFAULT 'tls',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS paypal_settings (
  id CHAR(36) NOT NULL PRIMARY KEY,
  client_id TEXT NOT NULL,
  client_secret TEXT NOT NULL,
  mode VARCHAR(16) NOT NULL DEFAULT 'sandbox',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS razorpay_settings (
  id CHAR(36) NOT NULL PRIMARY KEY,
  key_id TEXT NOT NULL,
  key_secret TEXT NOT NULL,
  mode VARCHAR(16) NOT NULL DEFAULT 'test',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS auth_tokens (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  token_type ENUM('verify_email','password_reset') NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_auth_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_auth_tokens_expiry (token_type, expires_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS login_rate_limits (
  bucket_hash CHAR(64) NOT NULL PRIMARY KEY,
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  window_started_at DATETIME NOT NULL,
  blocked_until DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS subscription_reminders (
  id CHAR(36) NOT NULL PRIMARY KEY,
  subscription_id CHAR(36) NOT NULL,
  reminder_key VARCHAR(32) NOT NULL,
  sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_reminders_subscription FOREIGN KEY (subscription_id) REFERENCES user_subscriptions(id) ON DELETE CASCADE,
  UNIQUE KEY uq_subscription_reminder (subscription_id, reminder_key)
) ENGINE=InnoDB;

INSERT IGNORE INTO site_settings (id, setting_key, setting_value) VALUES
  (UUID(), 'logo_url', ''),
  (UUID(), 'favicon_url', ''),
  (UUID(), 'logo_alt_text', 'Isitonlineornot'),
  (UUID(), 'seo_title', ''),
  (UUID(), 'seo_description', ''),
  (UUID(), 'seo_keywords', ''),
  (UUID(), 'og_image', ''),
  (UUID(), 'homepage_hero_title', ''),
  (UUID(), 'homepage_hero_subtitle', ''),
  (UUID(), 'homepage_cta_text', ''),
  (UUID(), 'homepage_cta_link', ''),
  (UUID(), 'script_head', ''),
  (UUID(), 'script_body', ''),
  (UUID(), 'script_footer', '');
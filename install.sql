-- Chudhary Accounts — database install
-- Import this file in phpMyAdmin (Import tab) on an empty database.
-- Default login after install:  admin / admin123   (change it in Users)

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS ca_users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  username VARCHAR(50) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_settings (
  k VARCHAR(60) PRIMARY KEY,
  v TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Chart of accounts. Bank/cash accounts are type 'asset' with is_bank = 1.
CREATE TABLE IF NOT EXISTS ca_accounts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) DEFAULT NULL,
  name VARCHAR(120) NOT NULL,
  type ENUM('asset','liability','equity','income','expense') NOT NULL,
  is_bank TINYINT(1) NOT NULL DEFAULT 0,
  system_key VARCHAR(30) DEFAULT NULL UNIQUE,
  bank_name VARCHAR(120) DEFAULT NULL,
  country VARCHAR(60) DEFAULT NULL,
  currency VARCHAR(10) DEFAULT 'PKR',
  account_no VARCHAR(60) DEFAULT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_customers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(30) DEFAULT NULL,
  address VARCHAR(255) DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_suppliers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(30) DEFAULT NULL,
  address VARCHAR(255) DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  sku VARCHAR(60) DEFAULT NULL,
  unit VARCHAR(20) DEFAULT 'pcs',
  cost_price DECIMAL(14,2) NOT NULL DEFAULT 0,
  sale_price DECIMAL(14,2) NOT NULL DEFAULT 0,
  qty DECIMAL(14,2) NOT NULL DEFAULT 0,
  low_stock_at DECIMAL(14,2) NOT NULL DEFAULT 5,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_journal_entries (
  id INT AUTO_INCREMENT PRIMARY KEY,
  entry_date DATE NOT NULL,
  memo VARCHAR(255) NOT NULL,
  ref_type VARCHAR(30) DEFAULT NULL,
  ref_id INT DEFAULT NULL,
  source ENUM('manual','ai') NOT NULL DEFAULT 'manual',
  voided TINYINT(1) NOT NULL DEFAULT 0,
  reverses_id INT DEFAULT NULL,
  created_by INT DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (entry_date), INDEX (ref_type, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_journal_lines (
  id INT AUTO_INCREMENT PRIMARY KEY,
  entry_id INT NOT NULL,
  account_id INT NOT NULL,
  debit DECIMAL(14,2) NOT NULL DEFAULT 0,
  credit DECIMAL(14,2) NOT NULL DEFAULT 0,
  customer_id INT DEFAULT NULL,
  supplier_id INT DEFAULT NULL,
  reconciled TINYINT(1) NOT NULL DEFAULT 0,
  INDEX (entry_id), INDEX (account_id), INDEX (customer_id), INDEX (supplier_id),
  FOREIGN KEY (entry_id) REFERENCES ca_journal_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_invoices (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_no VARCHAR(30) NOT NULL UNIQUE,
  customer_id INT NOT NULL,
  invoice_date DATE NOT NULL,
  due_date DATE DEFAULT NULL,
  total DECIMAL(14,2) NOT NULL DEFAULT 0,
  paid DECIMAL(14,2) NOT NULL DEFAULT 0,
  payment_method ENUM('cash','bank','credit') NOT NULL DEFAULT 'credit',
  status ENUM('unpaid','partial','paid','void') NOT NULL DEFAULT 'unpaid',
  public_token VARCHAR(40) NOT NULL,
  last_reminder DATE DEFAULT NULL,
  notes VARCHAR(255) DEFAULT NULL,
  created_by INT DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (customer_id), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_invoice_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  item_id INT NOT NULL,
  description VARCHAR(160) NOT NULL,
  qty DECIMAL(14,2) NOT NULL,
  price DECIMAL(14,2) NOT NULL,
  cost DECIMAL(14,2) NOT NULL DEFAULT 0,
  FOREIGN KEY (invoice_id) REFERENCES ca_invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_stock_moves (
  id INT AUTO_INCREMENT PRIMARY KEY,
  item_id INT NOT NULL,
  qty_change DECIMAL(14,2) NOT NULL,
  reason VARCHAR(30) NOT NULL,
  ref_type VARCHAR(30) DEFAULT NULL,
  ref_id INT DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_expenses (
  id INT AUTO_INCREMENT PRIMARY KEY,
  expense_date DATE NOT NULL,
  category VARCHAR(80) NOT NULL,
  vendor VARCHAR(120) DEFAULT NULL,
  amount DECIMAL(14,2) NOT NULL,
  account_id INT NOT NULL,
  note VARCHAR(255) DEFAULT NULL,
  receipt_path VARCHAR(255) DEFAULT NULL,
  entry_id INT DEFAULT NULL,
  voided TINYINT(1) NOT NULL DEFAULT 0,
  created_by INT DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_audit_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT DEFAULT NULL,
  actor VARCHAR(100) NOT NULL,
  action VARCHAR(40) NOT NULL,
  details VARCHAR(500) NOT NULL,
  via ENUM('web','ai','cron') NOT NULL DEFAULT 'web',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ca_ai_messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  role ENUM('user','assistant') NOT NULL,
  content TEXT NOT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------- Seed data ----------
INSERT INTO ca_users (name, username, password_hash, role) VALUES
('Admin', 'admin', '$2y$10$vNKK4otqpxwaYlVtfIP4AOkgPVV695jCDwMHGlpL1ESjsBwwqH0hG', 'admin');

INSERT INTO ca_accounts (code, name, type, is_bank, system_key, bank_name, country, currency) VALUES
('1000', 'Cash in hand',          'asset',     1, 'cash',       NULL, 'Pakistan', 'PKR'),
('1100', 'Accounts receivable',   'asset',     0, 'ar',         NULL, NULL, 'PKR'),
('1200', 'Inventory',             'asset',     0, 'inventory',  NULL, NULL, 'PKR'),
('2000', 'Accounts payable',      'liability', 0, 'ap',         NULL, NULL, 'PKR'),
('3000', 'Owner capital',         'equity',    0, 'capital',    NULL, NULL, 'PKR'),
('3100', 'Owner drawings',        'equity',    0, 'drawings',   NULL, NULL, 'PKR'),
('4000', 'Sales',                 'income',    0, 'sales',      NULL, NULL, 'PKR'),
('5000', 'Cost of goods sold',    'expense',   0, 'cogs',       NULL, NULL, 'PKR'),
('6000', 'General expense',       'expense',   0, 'general_exp',NULL, NULL, 'PKR');

INSERT INTO ca_settings (k, v) VALUES
('company_name', 'My Business'),
('company_phone', ''),
('company_address', ''),
('currency', 'Rs'),
('openai_key', ''),
('openai_model', 'gpt-4o-mini'),
('ultramsg_instance', ''),
('ultramsg_token', ''),
('reminder_message', 'Assalam o Alaikum {name}, aap ka invoice {invoice} (Rs {balance}) {due} ko due hai. Invoice: {link}');

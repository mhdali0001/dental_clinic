-- أقسام الإدارة: المصروفات، مستحقات الأطباء، طلبات المخبر، المخزون. التنفيذ مرة واحدة، وتكراره لا يضر.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category VARCHAR(30) NOT NULL,
    description VARCHAR(255) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    expense_date DATE NOT NULL,
    payment_method VARCHAR(20) NOT NULL DEFAULT 'cash',
    vendor VARCHAR(100) NULL,
    doctor_id INT NULL,            -- لصرف مستحقات طبيب
    dues_month CHAR(7) NULL,       -- الشهر المصروف عنه YYYY-MM
    created_by INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP NULL DEFAULT NULL,
    KEY by_date (expense_date),
    KEY by_dues (doctor_id, dues_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS doctor_contracts (
    doctor_id INT PRIMARY KEY,
    type VARCHAR(10) NOT NULL,     -- collected | value | salary
    rate DECIMAL(14,2) NOT NULL,   -- نسبة مئوية أو راتب شهري
    deduct_lab TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lab_orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    doctor_id INT NOT NULL,
    lab_name VARCHAR(100) NOT NULL,
    work_type VARCHAR(100) NOT NULL,
    teeth VARCHAR(100) NULL,
    shade VARCHAR(20) NULL,
    sent_date DATE NOT NULL,
    due_date DATE NULL,
    received_date DATE NULL,
    delivered_date DATE NULL,
    cost DECIMAL(14,2) NOT NULL DEFAULT 0,
    status VARCHAR(10) NOT NULL DEFAULT 'sent',  -- sent | received | delivered | cancelled
    notes VARCHAR(500) NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY by_status (status, due_date),
    KEY by_sent (sent_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inventory_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    category VARCHAR(60) NULL,
    unit VARCHAR(30) NOT NULL DEFAULT 'قطعة',
    quantity DECIMAL(12,2) NOT NULL DEFAULT 0,
    min_quantity DECIMAL(12,2) NOT NULL DEFAULT 0,
    expiry_date DATE NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inventory_moves (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_id INT NOT NULL,
    change_qty DECIMAL(12,2) NOT NULL,   -- موجب: إدخال، سالب: صرف
    balance DECIMAL(12,2) NOT NULL,      -- الرصيد بعد الحركة
    note VARCHAR(255) NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY by_item (item_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

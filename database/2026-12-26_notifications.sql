-- نظام الإشعارات: ما قرأه كل مستخدم، واستدعاءات الطبيب للممرضة
CREATE TABLE IF NOT EXISTS notification_reads (
    user_id INT NOT NULL,
    ref_key VARCHAR(64) NOT NULL,
    read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, ref_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS staff_calls (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    done_at TIMESTAMP NULL DEFAULT NULL,
    KEY open_calls (done_at, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

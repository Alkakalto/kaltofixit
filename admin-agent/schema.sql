CREATE TABLE IF NOT EXISTS settings (
    setting_key VARCHAR(50) PRIMARY KEY,
    setting_value TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
('admin_password_hash', ''),
('openai_api_key', ''),
('google_places_key', ''),
('resend_api_key', ''),
('from_email', 'kontakt@kaltofixit.nu'),
('reply_to_email', 'info@kaltofixit.se'),
('system_prompt', 'Du är säljassistent åt KaltoFixIT i Knivsta. Vi bygger moderna hemsidor och smidiga system för offerter, fakturering och ekonomiadmin anpassade för VVS, hantverk och lokala serviceföretag. Skriv ett kort, rakt och personligt säljmejl (max 110 ord) på svenska baserat på företagets nuvarande hemsida. Undvik klyschor.');

CREATE TABLE IF NOT EXISTS search_jobs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    industry VARCHAR(100) NOT NULL,
    city VARCHAR(100) NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    last_run DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS leads (
    id INT AUTO_INCREMENT PRIMARY KEY,
    company_name VARCHAR(255) NOT NULL,
    industry VARCHAR(100),
    city VARCHAR(100),
    website VARCHAR(255),
    email VARCHAR(255),
    generated_email TEXT,
    followup_email TEXT,
    status ENUM('new', 'no_email', 'email_1_sent', 'followup_sent', 'replied', 'ignored') DEFAULT 'new',
    last_contacted DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_company (company_name, city)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

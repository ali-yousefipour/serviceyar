CREATE TABLE IF NOT EXISTS sms_campaigns (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(180) NOT NULL,
 mode VARCHAR(30) NOT NULL,
 body TEXT NOT NULL,
 recipient_count INT UNSIGNED NOT NULL DEFAULT 0,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_sms_campaigns_agency_created (agency_id,created_at,id),
 CONSTRAINT fk_sms_campaigns_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE CASCADE,
 CONSTRAINT fk_sms_campaigns_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE messages
 ADD COLUMN campaign_id BIGINT UNSIGNED NULL,
 ADD INDEX idx_messages_campaign_status (agency_id,campaign_id,status,id),
 ADD CONSTRAINT fk_messages_sms_campaign FOREIGN KEY (campaign_id) REFERENCES sms_campaigns(id) ON DELETE SET NULL;

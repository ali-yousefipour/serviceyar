-- Additive audit for confirmed changes to financial dates and amounts.
-- An edit never deletes or mutates an issued accounting document indirectly.
CREATE TABLE IF NOT EXISTS financial_dependency_change_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 entity_type VARCHAR(48) NOT NULL,
 entity_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(500) NOT NULL,
 changes_snapshot JSON NOT NULL,
 affected_count INT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_fdca_entity (agency_id,entity_type,entity_id,created_at),
 INDEX idx_fdca_actor (agency_id,actor_id,created_at),
 CONSTRAINT fk_fdca_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bring the original ImportDump queue forward without replacing requests or comments.
-- request_history has its own upstream update and can already be present.
ALTER TABLE /*_*/import_requests
  MODIFY COLUMN request_status ENUM(
    'complete', 'declined', 'failed',
    'inprogress', 'partial', 'pending',
    'starting', 'verifying'
  ) NOT NULL,
  ADD COLUMN request_stage VARCHAR(32) DEFAULT NULL,
  ADD COLUMN request_requirements BLOB DEFAULT NULL,
  ADD COLUMN request_skipped MEDIUMBLOB DEFAULT NULL,
  ADD COLUMN request_file_count INT UNSIGNED DEFAULT NULL,
  ADD COLUMN request_file_size BIGINT UNSIGNED DEFAULT NULL,
  ADD COLUMN request_type ENUM('images', 'xml') DEFAULT 'xml' NOT NULL,
  ADD COLUMN request_linked_id BIGINT UNSIGNED DEFAULT NULL,
  ADD COLUMN request_overwrite TINYINT UNSIGNED DEFAULT 0 NOT NULL,
  ADD COLUMN request_skip_dupes TINYINT UNSIGNED DEFAULT 1 NOT NULL,
  ADD INDEX request_linked_id (request_linked_id);

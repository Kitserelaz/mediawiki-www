ALTER TABLE /*_*/import_requests
  ADD COLUMN request_history ENUM('full', 'partial', 'unknown') DEFAULT NULL;
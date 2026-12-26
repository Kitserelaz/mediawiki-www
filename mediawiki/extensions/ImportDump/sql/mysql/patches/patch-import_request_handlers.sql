CREATE TABLE /*_*/import_request_handlers (
  request_id BIGINT UNSIGNED NOT NULL,
  request_handler_actor BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY(
    request_id, request_handler_actor
  )
) /*$wgDBTableOptions*/;

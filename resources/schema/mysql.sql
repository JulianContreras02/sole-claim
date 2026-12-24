-- Control table for MySQL 8.4 and 9.7. For another table name, replace every "work_units", also in the key names.
CREATE TABLE work_units (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  workload           VARCHAR(64)  CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
  unit_key           VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
  partition_key      VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
  state              VARCHAR(16)  CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL DEFAULT 'pending',
  outcome            VARCHAR(64)  CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NULL,
  times_claimed      INT NOT NULL DEFAULT 0,
  run_token          VARCHAR(64)  CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NULL,
  leased_until       DATETIME(6) NULL,
  last_error         TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NULL,
  registered_at      DATETIME(6) NOT NULL,
  last_transition_at DATETIME(6) NOT NULL,
  first_failed_at    DATETIME(6) NULL,
  completed_at       DATETIME(6) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY work_units_identity_unique (workload, unit_key),
  KEY work_units_queue_index (workload, state, partition_key, times_claimed, id, leased_until, first_failed_at)
) ENGINE=InnoDB;

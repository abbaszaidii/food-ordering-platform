CREATE TABLE IF NOT EXISTS login_attempts (
  id_hash      CHAR(64) NOT NULL PRIMARY KEY,
  attempts     INT NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  updated_at   DATETIME NOT NULL
);

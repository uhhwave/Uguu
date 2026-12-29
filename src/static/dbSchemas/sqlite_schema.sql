-- Uguu reference schema for SQLite (fresh installs).
-- Runtime upgrades are applied by src/bin/migrate.php (Migrations::run()).
PRAGMA journal_mode = WAL;
PRAGMA synchronous = NORMAL;
PRAGMA busy_timeout = 5000;

BEGIN TRANSACTION;

CREATE TABLE IF NOT EXISTS files (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  hash         varchar(64) NOT NULL,
  originalname varchar(255) NOT NULL,
  filename     varchar(64) NOT NULL UNIQUE,
  size         BIGINT NOT NULL,
  date         BIGINT NOT NULL,
  ip           varchar(45),
  expires_at   BIGINT
);

CREATE TABLE IF NOT EXISTS blacklist (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  hash         varchar(64) NOT NULL,
  originalname varchar(255),
  time         BIGINT,
  ip           varchar(45)
);

CREATE TABLE IF NOT EXISTS ratelimit (
  id     INTEGER PRIMARY KEY AUTOINCREMENT,
  iphash varchar(64) NOT NULL UNIQUE,
  files  INTEGER NOT NULL,
  bytes  BIGINT NOT NULL DEFAULT 0,
  time   BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS uguu_deletes (
  token    varchar(128) PRIMARY KEY,
  filename varchar(64) NOT NULL,
  created  BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS uguu_admin_uploads (
  filename      varchar(64) PRIMARY KEY,
  uploaded_at   BIGINT NOT NULL,
  size          BIGINT NOT NULL,
  original_name varchar(255),
  client_mime   varchar(255)
);

CREATE TABLE IF NOT EXISTS uguu_admin_removals (
  filename  varchar(64) PRIMARY KEY,
  reason    varchar(255) NOT NULL,
  removed_at BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS uguu_permanent (
  slug          varchar(64) PRIMARY KEY,
  filename      varchar(255) NOT NULL,
  original_name varchar(255) NOT NULL DEFAULT '',
  mime          varchar(255) NOT NULL DEFAULT '',
  size          BIGINT NOT NULL DEFAULT 0,
  uploaded      BIGINT NOT NULL DEFAULT 0,
  updated       BIGINT NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS files_hash_idx ON files (hash);
CREATE INDEX IF NOT EXISTS files_date_idx ON files (date);
CREATE INDEX IF NOT EXISTS blacklist_hash_idx ON blacklist (hash);
CREATE INDEX IF NOT EXISTS ratelimit_iphash_idx ON ratelimit (iphash);
CREATE INDEX IF NOT EXISTS ratelimit_time_idx ON ratelimit (time);
CREATE INDEX IF NOT EXISTS uguu_deletes_filename_idx ON uguu_deletes (filename);
CREATE INDEX IF NOT EXISTS uguu_deletes_created_idx ON uguu_deletes (created);
CREATE INDEX IF NOT EXISTS uguu_admin_uploads_uploaded_at_idx ON uguu_admin_uploads (uploaded_at);
CREATE INDEX IF NOT EXISTS uguu_admin_removals_removed_at_idx ON uguu_admin_removals (removed_at);
CREATE INDEX IF NOT EXISTS uguu_permanent_uploaded_idx ON uguu_permanent (uploaded);

COMMIT;

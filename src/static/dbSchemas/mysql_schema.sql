-- Uguu reference schema for MySQL / MariaDB (fresh installs).
-- hash holds a 16-hex xxh3 digest; ip is varchar(45) for IPv6.

CREATE TABLE IF NOT EXISTS `files` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `hash`         varchar(64) NOT NULL,
  `originalname` varchar(255) NOT NULL,
  `filename`     varchar(64) NOT NULL,
  `size`         BIGINT NOT NULL,
  `date`         BIGINT NOT NULL,
  `ip`           varchar(45) DEFAULT NULL,
  `expires_at`   BIGINT DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `files_filename_uniq` (`filename`),
  KEY `files_hash_idx` (`hash`),
  KEY `files_date_idx` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `blacklist` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `hash`         varchar(64) NOT NULL,
  `originalname` varchar(255) DEFAULT NULL,
  `time`         BIGINT DEFAULT NULL,
  `ip`           varchar(45) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `blacklist_hash_idx` (`hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ratelimit` (
  `id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `iphash` varchar(64) NOT NULL,
  `files`  INT NOT NULL,
  `bytes`  BIGINT NOT NULL DEFAULT 0,
  `time`   BIGINT NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ratelimit_iphash_uniq` (`iphash`),
  KEY `ratelimit_time_idx` (`time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `uguu_deletes` (
  `token`    varchar(128) NOT NULL,
  `filename` varchar(64) NOT NULL,
  `created`  BIGINT NOT NULL,
  PRIMARY KEY (`token`),
  KEY `uguu_deletes_filename_idx` (`filename`),
  KEY `uguu_deletes_created_idx` (`created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `uguu_admin_uploads` (
  `filename`      varchar(64) NOT NULL,
  `uploaded_at`   BIGINT NOT NULL,
  `size`          BIGINT NOT NULL,
  `original_name` varchar(255) DEFAULT NULL,
  `client_mime`   varchar(255) DEFAULT NULL,
  PRIMARY KEY (`filename`),
  KEY `uguu_admin_uploads_uploaded_at_idx` (`uploaded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `uguu_admin_removals` (
  `filename`  varchar(64) NOT NULL,
  `reason`    varchar(255) NOT NULL,
  `removed_at` BIGINT NOT NULL,
  PRIMARY KEY (`filename`),
  KEY `uguu_admin_removals_removed_at_idx` (`removed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `uguu_permanent` (
  `slug`          varchar(64) NOT NULL,
  `filename`      varchar(255) NOT NULL,
  `original_name` varchar(255) NOT NULL DEFAULT '',
  `mime`          varchar(255) NOT NULL DEFAULT '',
  `size`          BIGINT NOT NULL DEFAULT 0,
  `uploaded`      BIGINT NOT NULL DEFAULT 0,
  `updated`       BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (`slug`),
  KEY `uguu_permanent_uploaded_idx` (`uploaded`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ranking module tables (created automatically on first use; this file is for reference / manual install)

CREATE TABLE IF NOT EXISTS `bs_rank_categories` (
  `cid` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 1,
  `description` varchar(255) NOT NULL DEFAULT '',
  `status` varchar(16) NOT NULL DEFAULT 'enabled',
  PRIMARY KEY (`cid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `bs_rank_players` (
  `uid` int(10) unsigned NOT NULL,
  `cid` int(10) unsigned DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `hand` varchar(16) NOT NULL DEFAULT '',
  `level_note` varchar(64) NOT NULL DEFAULT '',
  `availability` varchar(255) NOT NULL DEFAULT '',
  `about` varchar(500) NOT NULL DEFAULT '',
  `notifications` tinyint(1) NOT NULL DEFAULT 1,
  `share_phone` tinyint(1) NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  `updated` datetime NOT NULL,
  PRIMARY KEY (`uid`),
  KEY `cid` (`cid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `bs_rank_seasons` (
  `seid` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL,
  `date_start` date NOT NULL,
  `date_end` date DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  PRIMARY KEY (`seid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `bs_rank_season_results` (
  `seid` int(10) unsigned NOT NULL,
  `uid` int(10) unsigned NOT NULL,
  `cid` int(10) unsigned DEFAULT NULL,
  `position` int(10) unsigned NOT NULL,
  `points` int(11) NOT NULL DEFAULT 0,
  `played` int(10) unsigned NOT NULL DEFAULT 0,
  `won` int(10) unsigned NOT NULL DEFAULT 0,
  `movement` varchar(8) NOT NULL DEFAULT 'stay',
  `new_cid` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`seid`, `uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `bs_rank_matches` (
  `mid` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `seid` int(10) unsigned NOT NULL,
  `cid` int(10) unsigned DEFAULT NULL,
  `type` varchar(16) NOT NULL DEFAULT 'challenge',
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `challenger_uid` int(10) unsigned NOT NULL,
  `rival_uid` int(10) unsigned NOT NULL,
  `sid` int(10) unsigned DEFAULT NULL,
  `date` date DEFAULT NULL,
  `time_start` time DEFAULT NULL,
  `time_end` time DEFAULT NULL,
  `bid` int(10) unsigned DEFAULT NULL,
  `message` varchar(500) NOT NULL DEFAULT '',
  `score` varchar(64) NOT NULL DEFAULT '',
  `winner_uid` int(10) unsigned DEFAULT NULL,
  `sets_winner` int(10) unsigned NOT NULL DEFAULT 0,
  `sets_loser` int(10) unsigned NOT NULL DEFAULT 0,
  `games_winner` int(10) unsigned NOT NULL DEFAULT 0,
  `games_loser` int(10) unsigned NOT NULL DEFAULT 0,
  `walkover` tinyint(1) NOT NULL DEFAULT 0,
  `reported_by` int(10) unsigned DEFAULT NULL,
  `reported_at` datetime DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `note` varchar(500) NOT NULL DEFAULT '',
  `cancelled_by` int(10) unsigned DEFAULT NULL,
  `cancel_reason` varchar(500) NOT NULL DEFAULT '',
  `cancel_seen` tinyint(1) NOT NULL DEFAULT 0,
  `replaces_mid` int(10) unsigned DEFAULT NULL,
  `created` datetime NOT NULL,
  `updated` datetime NOT NULL,
  PRIMARY KEY (`mid`),
  KEY `seid` (`seid`),
  KEY `challenger_uid` (`challenger_uid`),
  KEY `rival_uid` (`rival_uid`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

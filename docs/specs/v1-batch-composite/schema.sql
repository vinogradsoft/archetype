CREATE DATABASE IF NOT EXISTS archetype_v1
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE archetype_v1;

DROP TABLE IF EXISTS comments;
DROP TABLE IF EXISTS posts;
DROP TABLE IF EXISTS users;

CREATE TABLE users (
  id INT NOT NULL,
  tenant_id INT NOT NULL,
  username VARCHAR(100) NOT NULL,
  PRIMARY KEY (id, tenant_id)
) ENGINE=InnoDB;

CREATE TABLE posts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  title VARCHAR(150) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE comments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  post_id INT NOT NULL,
  user_id INT NOT NULL,
  tenant_id INT NOT NULL,
  body TEXT NOT NULL,
  INDEX idx_comments_post (post_id),
  INDEX idx_comments_user_tenant (user_id, tenant_id)
) ENGINE=InnoDB;

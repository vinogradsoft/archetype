DROP TABLE IF EXISTS users;
CREATE TABLE users (
    id INTEGER PRIMARY KEY,
    email VARCHAR(255) NOT NULL
);

INSERT INTO users (id, email) VALUES
    (1, 'user1@example.com'),
    (2, 'user2@example.com');

USE archetype_v0;

INSERT INTO v0_users (username, email) VALUES
  ('alice', 'alice@example.com'),
  ('bob', 'bob@example.com');

INSERT INTO v0_posts (user_id, title, body) VALUES
  (1, 'Hello', 'First post'),
  (1, 'Another', 'Second post'),
  (2, 'Bob post', 'Second user post');

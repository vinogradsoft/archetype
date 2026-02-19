USE archetype_v1;

INSERT INTO users (id, tenant_id, username) VALUES
  (1, 10, 'alice_t10'),
  (1, 20, 'alice_t20'),
  (2, 10, 'bob_t10');

INSERT INTO posts (user_id, title) VALUES
  (1, 'Post A'),
  (1, 'Post B'),
  (2, 'Post C');

INSERT INTO comments (post_id, user_id, tenant_id, body) VALUES
  (1, 1, 10, 'A-1'),
  (1, 1, 20, 'A-2'),
  (2, 2, 10, 'B-1'),
  (3, 1, 10, 'C-1');

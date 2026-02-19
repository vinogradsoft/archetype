DROP TABLE IF EXISTS invoices;
CREATE TABLE invoices (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    total INTEGER NOT NULL
);

INSERT INTO invoices (id, user_id, total) VALUES
    (1, 1, 100),
    (2, 1, 250),
    (3, 2, 50);

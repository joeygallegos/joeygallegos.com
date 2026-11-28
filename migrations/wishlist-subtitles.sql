-- Pause wishlist writes through the code cutover so every item is copied at its current revision.
CREATE TABLE IF NOT EXISTS wishlist_gifts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    category VARCHAR(100) NOT NULL,
    name VARCHAR(200) NOT NULL,
    price VARCHAR(80) NOT NULL DEFAULT '',
    product_url VARCHAR(2048) NOT NULL DEFAULT '',
    image_url VARCHAR(2048) NOT NULL DEFAULT '',
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    subtitle VARCHAR(240) NOT NULL DEFAULT '',
    note VARCHAR(1000) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A retry preserves rows already copied. Keep the original table for rollback.
INSERT INTO wishlist_gifts (id, category, name, price, product_url, image_url, revision, note)
SELECT original.id, original.category, original.name, original.price,
       original.product_url, original.image_url, original.revision, original.note
FROM wishlist_entries AS original
LEFT JOIN wishlist_gifts AS copied ON copied.id = original.id
WHERE copied.id IS NULL;

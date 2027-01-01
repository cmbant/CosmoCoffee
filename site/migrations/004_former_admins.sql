-- Former administrators become ordinary users (Antony Lewis and CoffeePot stay admin).
UPDATE users SET role = 'user'
WHERE role = 'admin' AND (id, username_clean) IN (VALUES (4, 'olivier dore'), (6, 'mike nolta'), (8, 'sarah bridle'));

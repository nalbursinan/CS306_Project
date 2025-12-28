-- Fix for ticket table schema issue
-- Problem: If ticket table has UNIQUE constraint on train_id, it prevents multiple tickets per train
-- Solution: Remove UNIQUE constraint on train_id (if exists) and ensure proper PRIMARY KEY

-- Step 1: Check current schema
SHOW CREATE TABLE ticket;
SHOW INDEX FROM ticket;

-- Step 2: Check for UNIQUE constraint on train_id
SELECT 
    t.CONSTRAINT_NAME,
    t.CONSTRAINT_TYPE,
    k.COLUMN_NAME
FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS t
JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
    ON t.CONSTRAINT_NAME = k.CONSTRAINT_NAME
    AND t.TABLE_SCHEMA = k.TABLE_SCHEMA
    AND t.TABLE_NAME = k.TABLE_NAME
WHERE t.TABLE_SCHEMA = DATABASE()
    AND t.TABLE_NAME = 'ticket'
    AND t.CONSTRAINT_TYPE = 'UNIQUE'
    AND k.COLUMN_NAME = 'train_id';

-- Step 3: Remove UNIQUE constraint on train_id (if exists)
-- Replace 'unique_train_id' with the actual constraint name from Step 2
-- ALTER TABLE ticket DROP INDEX `unique_train_id`;

-- Step 4: Verify ticket table has proper PRIMARY KEY
-- Option A: ticket_id as PRIMARY KEY (AUTO_INCREMENT) - RECOMMENDED
-- CREATE TABLE ticket (
--     ticket_id INT AUTO_INCREMENT PRIMARY KEY,
--     train_id INT NOT NULL,
--     passenger_id INT NOT NULL,
--     status VARCHAR(20) NOT NULL,
--     -- other columns...
--     FOREIGN KEY (train_id) REFERENCES train(train_id),
--     FOREIGN KEY (passenger_id) REFERENCES passenger(passenger_id)
-- );

-- Option B: Composite PRIMARY KEY (train_id, passenger_id) - if one passenger can have multiple tickets
-- CREATE TABLE ticket (
--     train_id INT NOT NULL,
--     passenger_id INT NOT NULL,
--     status VARCHAR(20) NOT NULL,
--     -- other columns...
--     PRIMARY KEY (train_id, passenger_id),
--     FOREIGN KEY (train_id) REFERENCES train(train_id),
--     FOREIGN KEY (passenger_id) REFERENCES passenger(passenger_id)
-- );

-- Step 5: Verify fix
SHOW INDEX FROM ticket;
-- Should NOT show UNIQUE constraint on train_id alone
-- Should show PRIMARY KEY on ticket_id OR (train_id, passenger_id)


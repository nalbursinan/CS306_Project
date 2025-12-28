-- Quick Fix: Remove UNIQUE constraint on train_id from ticket table
-- Run this in MySQL to fix the "first ticket disappears" bug

USE cs306;

-- Step 1: Find UNIQUE constraint on train_id
SELECT 
    t.CONSTRAINT_NAME,
    t.CONSTRAINT_TYPE,
    GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS columns
FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS t
JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
    ON t.CONSTRAINT_NAME = k.CONSTRAINT_NAME
    AND t.TABLE_SCHEMA = k.TABLE_SCHEMA
    AND t.TABLE_NAME = k.TABLE_NAME
WHERE t.TABLE_SCHEMA = DATABASE()
    AND t.TABLE_NAME = 'ticket'
    AND t.CONSTRAINT_TYPE = 'UNIQUE'
GROUP BY t.CONSTRAINT_NAME, t.CONSTRAINT_TYPE;

-- Step 2: If you see a constraint with only 'train_id' in the columns, drop it
-- Replace 'constraint_name_here' with the actual CONSTRAINT_NAME from Step 1
-- Example:
-- ALTER TABLE ticket DROP INDEX `constraint_name_here`;

-- Step 3: Verify the fix
SHOW INDEX FROM ticket;

-- Expected result:
-- - PRIMARY KEY on ticket_id (or composite PK)
-- - NO UNIQUE constraint on train_id alone
-- - Indexes for foreign keys are OK

